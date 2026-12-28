<?php

declare(strict_types=1);

/**
 * TronAPI 6.0
 *
 * Copyright (c) 2018-2026 iEXBase.
 *
 * @author  Shamsudin Serderov <steein.shamsudin@gmail.com>
 * @license https://github.com/iexexchanger/tron-api-php/blob/6.x/LICENSE MIT License
 * @link    https://github.com/iexexchanger/tron-api-php
 */

namespace IEXBase\TronAPI\Tests\Service;

use DateTimeImmutable;
use IEXBase\TronAPI\Api\ApiClient;
use IEXBase\TronAPI\Asset\AssetIssuanceRequest;
use IEXBase\TronAPI\Asset\AssetUpdateRequest;
use IEXBase\TronAPI\Configuration\NodeConfiguration;
use IEXBase\TronAPI\Crypto\LocalPrivateKeySigner;
use IEXBase\TronAPI\Enum\ResourceType;
use IEXBase\TronAPI\Exception\ResponseDecodingException;
use IEXBase\TronAPI\Exception\ValidationException;
use IEXBase\TronAPI\Governance\ProposalParameter;
use IEXBase\TronAPI\Governance\WitnessVote;
use IEXBase\TronAPI\Model\Asset;
use IEXBase\TronAPI\Model\Proposal;
use IEXBase\TronAPI\Service\AssetService;
use IEXBase\TronAPI\Service\GovernanceService;
use IEXBase\TronAPI\Service\StakeDelegationReader;
use IEXBase\TronAPI\Service\StakeService;
use IEXBase\TronAPI\Service\WitnessService;
use IEXBase\TronAPI\Tests\Support\HttpResponseFactory;
use IEXBase\TronAPI\Tests\Support\QueueTransport;
use IEXBase\TronAPI\Tests\Support\TransactionFixture;
use IEXBase\TronAPI\Transaction\TransactionFactory;
use IEXBase\TronAPI\Transaction\TransactionIntent;
use IEXBase\TronAPI\Tron;
use IEXBase\TronAPI\Value\Address;
use IEXBase\TronAPI\Value\Amount;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Verifies TRC-10, Stake 2.0, governance, and witness transaction contracts.
 */
#[CoversClass(AssetService::class)]
#[CoversClass(Asset::class)]
#[CoversClass(StakeService::class)]
#[CoversClass(StakeDelegationReader::class)]
#[CoversClass(Tron::class)]
#[CoversClass(GovernanceService::class)]
#[CoversClass(Proposal::class)]
#[CoversClass(ProposalParameter::class)]
#[CoversClass(WitnessService::class)]
#[CoversClass(WitnessVote::class)]
final class ProtocolWorkflowTest extends TestCase
{
    private const string OWNER_KEY = '0000000000000000000000000000000000000000000000000000000000000001';
    private const string RECIPIENT = 'TPL66VK2gCXNCD7EJg9pgJRfqcRazjhUZY';

    /**
     * Keeps issuer identity and token precision consistent across the three listing routes.
     */
    public function testAssetListingsAndParticipationUseTheSameIssuer(): void
    {
        $response = HttpResponseFactory::json(['assetIssue' => [[
            'id' => '1002000',
            'name' => 'Example',
            'owner_address' => self::RECIPIENT,
            'total_supply' => 123,
            'start_time' => 1_700_000_000_000,
            'end_time' => 1_800_000_000_000,
        ]]]);
        $owner = (new LocalPrivateKeySigner(self::OWNER_KEY))->address();
        $issuer = Address::fromBase58(self::RECIPIENT);
        $intent = new TransactionIntent('ParticipateAssetIssueContract', $owner, [
            'asset_name' => '1002000', 'to_address' => $issuer, 'amount' => 1_000_000,
        ]);
        $transport = new QueueTransport($response, $response, $response, HttpResponseFactory::json(TransactionFixture::data($intent)));
        $service = Tron::create(NodeConfiguration::custom('https://node.example'), $transport)->assets();
        $asset = $service->byName('Example')[0];
        self::assertSame($asset->id, $service->list(0, 1)[0]->id);
        self::assertTrue($service->issuedBy($issuer)[0]->issuerAddress->equals($issuer));
        $payment = Amount::fromDecimal('1');
        $transaction = $service->participate($owner, $issuer, $asset, $payment);
        self::assertSame('ParticipateAssetIssueContract', $transaction->approvedIntent()->contractType);
        self::assertSame(self::RECIPIENT, $transport->request(3)->parameters['to_address']);

        $this->expectException(ValidationException::class);
        $service->participate($owner, $owner, $asset, $payment);
    }

    /**
     * Verifies issue, update and unfreeze workflows including explicit zero quotas.
     */
    public function testAssetManagementUsesRequestValuesWithoutCoercion(): void
    {
        $owner = Address::fromBase58(self::RECIPIENT);
        $issuance = new AssetIssuanceRequest(
            'Example',
            'EXT',
            Amount::fromAtomic(1_234_567, 0),
            1,
            10,
            new DateTimeImmutable('2030-01-01T00:00:00Z'),
            new DateTimeImmutable('2030-02-01T00:00:00Z'),
            'First version',
            'https://example.com/token',
        );
        $update = new AssetUpdateRequest('Next version', 'https://example.com/token', 0, 50);
        $transport = TransactionFixture::transport($owner, [
            'AssetIssueContract' => $issuance->fields(),
            'UpdateAssetContract' => $update->fields(),
            'UnfreezeAssetContract' => [],
        ]);
        $service = Tron::create(NodeConfiguration::custom('https://node.example'), $transport)->assets();
        self::assertSame($issuance->fields(), $service->createIssuance($owner, $issuance)->approvedIntent()->contractFields());
        self::assertSame($update->fields(), $service->update($owner, $update)->approvedIntent()->contractFields());
        self::assertSame('UnfreezeAssetContract', $service->unfreeze($owner)->approvedIntent()->contractType);
        self::assertSame(1_234_567, $transport->request()->parameters['total_supply']);
    }

    /**
     * Rejects token precision and metadata belonging to a different TRC-10 asset.
     */
    public function testAssetLookupChecksTheRequestedId(): void
    {
        $response = HttpResponseFactory::json([
            'id' => '1002000',
            'owner_address' => self::RECIPIENT,
            'total_supply' => 123,
            'start_time' => 1_700_000_000_000,
            'end_time' => 1_800_000_000_000,
        ]);
        $api = $this->api(new QueueTransport($response, $response));
        $assets = new AssetService($api, new TransactionFactory($api));
        self::assertSame('1002000', $assets->byId('1002000')?->id);
        $this->expectException(ResponseDecodingException::class);
        $assets->byId('1002001');
    }

    /**
     * Parses token-specific precision and uses it for a verified TRC-10 transfer.
     */
    public function testTrc10TransferUsesAssetPrecisionAndNumericId(): void
    {
        $owner = (new LocalPrivateKeySigner(self::OWNER_KEY))->address();
        $asset = Asset::fromNodeData([
            'id' => '1002000',
            'name' => 'Example Token',
            'abbr' => 'EXT',
            'owner_address' => $owner->toBase58(),
            'precision' => 3,
            'total_supply' => '9007199254740993',
            'start_time' => 1_700_000_000_000,
            'end_time' => 1_800_000_000_000,
        ]);
        $recipient = Address::fromBase58(self::RECIPIENT);
        $intent = new TransactionIntent('TransferAssetContract', $owner, [
            'to_address' => $recipient,
            'asset_name' => $asset->id,
            'amount' => 1_250,
        ]);
        $transport = new QueueTransport(HttpResponseFactory::json(TransactionFixture::data($intent)));
        $api = $this->api($transport);
        $service = new AssetService($api, new TransactionFactory($api));

        $transaction = $service->createTransfer($owner, $recipient, $asset, $asset->amountFromDecimal('1.25'));

        self::assertSame('9007199254740.993', $asset->totalSupply->decimalValue(false));
        self::assertSame('1002000', $transport->request()->parameters['asset_name']);
        self::assertSame(1_250, $transport->request()->parameters['amount']);
        self::assertSame('TransferAssetContract', $transaction->singleContract()['type']);
    }

    /**
     * Builds a locked Stake 2.0 delegation with explicit block duration.
     */
    public function testLockedStakeDelegationPreservesEveryField(): void
    {
        $owner = (new LocalPrivateKeySigner(self::OWNER_KEY))->address();
        $recipient = Address::fromBase58(self::RECIPIENT);
        $fields = [
            'receiver_address' => $recipient,
            'balance' => 2_500_000,
            'resource' => ResourceType::Energy->value,
            'lock' => true,
            'lock_period' => 28_800,
        ];
        $intent = new TransactionIntent('DelegateResourceContract', $owner, $fields);
        $transport = new QueueTransport(HttpResponseFactory::json(TransactionFixture::data($intent)));
        $api = $this->api($transport);
        $service = new StakeService($api, new TransactionFactory($api), new StakeDelegationReader($api));

        $transaction = $service->delegate(
            $owner,
            $recipient,
            Amount::fromDecimal('2.5'),
            ResourceType::Energy,
            true,
            28_800,
        );

        self::assertSame(2_500_000, $transport->request()->parameters['balance']);
        self::assertSame('ENERGY', $transport->request()->parameters['resource']);
        self::assertTrue($transport->request()->parameters['lock'] === true);
        self::assertSame(28_800, $transport->request()->parameters['lock_period']);
        self::assertSame('DelegateResourceContract', $transaction->singleContract()['type']);
    }

    /**
     * Allows migrated TRON Power only for unstaking, not for new positions.
     */
    public function testNewTronPowerStakeIsRejected(): void
    {
        $api = $this->api(new QueueTransport());
        $service = new StakeService($api, new TransactionFactory($api), new StakeDelegationReader($api));
        $this->expectException(ValidationException::class);

        $service->stake(
            (new LocalPrivateKeySigner(self::OWNER_KEY))->address(),
            Amount::fromDecimal('1'),
            ResourceType::TronPower,
        );
    }

    /**
     * Reads counters, exact balances, delegation records and witness state through the facade.
     */
    public function testStakeAndWitnessReadsKeepExactValuesAndSharedRouting(): void
    {
        $owner = (new LocalPrivateKeySigner(self::OWNER_KEY))->address();
        $recipient = Address::fromBase58(self::RECIPIENT);
        $record = ['from' => $owner->toBase58(), 'to' => self::RECIPIENT, 'frozen_balance_for_energy' => 1_000_000];
        $transport = new QueueTransport(
            HttpResponseFactory::json(['count' => '7']),
            HttpResponseFactory::json(['amount' => '9007199254740993']),
            HttpResponseFactory::json(['max_size' => 2_000_000]),
            HttpResponseFactory::json(['delegatedResource' => [$record]]),
            HttpResponseFactory::json(['toAccounts' => [self::RECIPIENT]]),
            HttpResponseFactory::json(['brokerage' => 20]),
            HttpResponseFactory::json(['reward' => '3500000']),
            HttpResponseFactory::json(['num' => '1700001000123']),
        );
        $tron = Tron::create(NodeConfiguration::custom('https://node.example'), $transport);
        $stake = $tron->stake();
        $at = new DateTimeImmutable('2026-01-01T00:00:00.123Z');
        self::assertSame(7, $stake->availableUnstakeCount($owner));
        self::assertSame('9007199254740993', $stake->withdrawableAmount($owner, $at)->atomicValue());
        self::assertSame('2', $stake->delegatableAmount($owner, ResourceType::Energy)->decimalValue());
        self::assertSame([$record], $stake->delegations($owner, $recipient));
        self::assertSame(['toAccounts' => [self::RECIPIENT]], $stake->delegationIndex($owner));
        self::assertSame(20, $tron->witnesses()->brokerage($owner));
        self::assertSame('3.5', $tron->witnesses()->unclaimedReward($owner)->decimalValue());
        self::assertSame(1_700_001_000_123, $tron->governance()->nextMaintenanceAtMilliseconds());
        self::assertSame(1_767_225_600_123, $transport->request(1)->parameters['timestamp']);
        self::assertSame(1, $transport->request(2)->parameters['type']);
        self::assertSame(self::RECIPIENT, $transport->request(3)->parameters['toAddress']);
        self::assertStringContainsString('/walletsolidity/', $transport->request(5)->uri);
    }

    /**
     * Checks each stake mutation against exact contract fields without signing or broadcasting.
     */
    public function testStakeMutationContractsMatchTheExpectedWireFields(): void
    {
        $owner = (new LocalPrivateKeySigner(self::OWNER_KEY))->address();
        $recipient = Address::fromBase58(self::RECIPIENT);
        $amount = Amount::fromDecimal('2');
        $contracts = [
            'FreezeBalanceV2Contract' => ['frozen_balance' => 2_000_000, 'resource' => 'ENERGY'],
            'UnfreezeBalanceV2Contract' => ['unfreeze_balance' => 2_000_000, 'resource' => 'BANDWIDTH'],
            'CancelAllUnfreezeV2Contract' => [],
            'UnDelegateResourceContract' => ['balance' => 2_000_000, 'resource' => 'ENERGY', 'receiver_address' => $recipient],
            'WithdrawExpireUnfreezeContract' => [],
        ];
        $transport = TransactionFixture::transport($owner, $contracts);
        $stake = Tron::create(NodeConfiguration::custom('https://node.example'), $transport)->stake();
        $transactions = [
            $stake->stake($owner, $amount, ResourceType::Energy),
            $stake->unstake($owner, $amount, ResourceType::Bandwidth),
            $stake->cancelPendingUnstakes($owner),
            $stake->undelegate($owner, $recipient, $amount, ResourceType::Energy),
            $stake->withdrawExpired($owner),
        ];
        foreach ($transactions as $index => $transaction) {
            self::assertSame(array_keys($contracts)[$index], $transaction->approvedIntent()->contractType);
            self::assertFalse($transaction->isSigned());
        }
        self::assertCount(5, $transport->requests());
    }

    /**
     * Sends zeros in proposal map entries exactly as approved and checks SR operations.
     */
    public function testWitnessAndProposalMutationsUseExactIntent(): void
    {
        $owner = (new LocalPrivateKeySigner(self::OWNER_KEY))->address();
        $recipient = Address::fromBase58(self::RECIPIENT);
        $url = 'https://example.com/sr';
        $contracts = [
            'WitnessCreateContract' => ['url' => $url],
            'WitnessUpdateContract' => ['update_url' => $url],
            'VoteWitnessContract' => ['votes' => [['vote_address' => $recipient, 'vote_count' => 15]]],
            'UpdateBrokerageContract' => ['brokerage' => 0],
            'WithdrawBalanceContract' => [],
            'ProposalCreateContract' => ['parameters' => [['key' => 0, 'value' => 2], ['key' => 3, 'value' => 0]]],
            'ProposalApproveContract' => ['proposal_id' => 7, 'is_add_approval' => false],
            'ProposalDeleteContract' => ['proposal_id' => 7],
        ];
        $transport = TransactionFixture::transport($owner, $contracts);
        $tron = Tron::create(NodeConfiguration::custom('https://node.example'), $transport);
        $witnesses = $tron->witnesses();
        $governance = $tron->governance();
        $transactions = [
            $witnesses->createCandidate($owner, $url),
            $witnesses->updateCandidateUrl($owner, $url),
            $witnesses->vote($owner, [new WitnessVote($recipient, 15)]),
            $witnesses->updateBrokerage($owner, 0),
            $witnesses->withdrawReward($owner),
            $governance->create($owner, [new ProposalParameter(0, 2), new ProposalParameter(3, 0)]),
            $governance->approve($owner, 7, false),
            $governance->delete($owner, 7),
        ];
        foreach ($transactions as $index => $transaction) {
            self::assertSame(array_keys($contracts)[$index], $transaction->approvedIntent()->contractType);
        }
        self::assertSame($contracts['ProposalCreateContract']['parameters'], $transport->request(5)->parameters['parameters']);
        self::assertFalse($transport->request(6)->parameters['is_add_approval']);
    }

    /**
     * A different valid proposal must never satisfy the requested lookup.
     */
    public function testProposalLookupVerifiesTheRequestedId(): void
    {
        $api = $this->api(new QueueTransport(HttpResponseFactory::json([
            'proposal_id' => 7,
            'proposer_address' => self::RECIPIENT,
            'create_time' => 1_700_000_000_000,
            'expiration_time' => 1_700_100_000_000,
        ])));
        $this->expectException(ResponseDecodingException::class);

        (new GovernanceService($api, new TransactionFactory($api)))->find(8);
    }

    /**
     * Parses a bounded proposal page with signed chain parameter values.
     */
    public function testGovernancePageParsesSignedParameters(): void
    {
        $owner = (new LocalPrivateKeySigner(self::OWNER_KEY))->address();
        $transport = new QueueTransport(HttpResponseFactory::json(['proposals' => [[
            'proposal_id' => 7,
            'proposer_address' => $owner->toBase58(),
            'parameters' => [['key' => 1, 'value' => -5]],
            'create_time' => 1_700_000_000_000,
            'expiration_time' => 1_700_100_000_000,
            'approvals' => [$owner->toBase58()],
            'state' => 'APPROVED',
        ]]]));
        $api = $this->api($transport);
        $proposals = (new GovernanceService($api, new TransactionFactory($api)))->page(10, 5);

        self::assertCount(1, $proposals);
        self::assertSame('-5', $proposals[0]->parameters()[1]);
        self::assertSame(['offset' => 10, 'limit' => 5], $transport->request()->parameters);
    }

    /**
     * Rejects duplicate SR candidates in a complete vote replacement.
     */
    public function testDuplicateWitnessVoteIsRejected(): void
    {
        $api = $this->api(new QueueTransport());
        $service = new WitnessService($api, new TransactionFactory($api));
        $owner = (new LocalPrivateKeySigner(self::OWNER_KEY))->address();
        $candidate = Address::fromBase58(self::RECIPIENT);
        $this->expectException(ValidationException::class);

        $service->vote($owner, [
            new WitnessVote($candidate, 1),
            new WitnessVote($candidate, 2),
        ]);
    }

    /**
     * Creates one API client over the supplied deterministic transport.
     */
    private function api(QueueTransport $transport): ApiClient
    {
        return new ApiClient(NodeConfiguration::custom('https://node.example'), $transport);
    }
}
