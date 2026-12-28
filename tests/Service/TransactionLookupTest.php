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
use IEXBase\TronAPI\Configuration\NodeConfiguration;
use IEXBase\TronAPI\Enum\ConfirmationLevel;
use IEXBase\TronAPI\Enum\ExecutionStatus;
use IEXBase\TronAPI\Exception\NodeException;
use IEXBase\TronAPI\Exception\ResponseDecodingException;
use IEXBase\TronAPI\Exception\TransactionException;
use IEXBase\TronAPI\Model\TransactionReceipt;
use IEXBase\TronAPI\Service\TransactionService;
use IEXBase\TronAPI\Service\TransferService;
use IEXBase\TronAPI\Tests\Support\HttpResponseFactory;
use IEXBase\TronAPI\Tests\Support\QueueTransport;
use IEXBase\TronAPI\Tests\Support\TransactionFixture;
use IEXBase\TronAPI\Transaction\SignatureWeight;
use IEXBase\TronAPI\Transaction\Transaction;
use IEXBase\TronAPI\Transaction\TransactionFactory;
use IEXBase\TronAPI\Transaction\TransactionIntent;
use IEXBase\TronAPI\Value\Address;
use IEXBase\TronAPI\Value\Amount;
use IEXBase\TronAPI\Value\Memo;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Exercises transaction lookups and receipt interpretation through public services.
 */
#[CoversClass(TransactionService::class)]
#[CoversClass(TransactionReceipt::class)]
#[CoversClass(ExecutionStatus::class)]
#[CoversClass(SignatureWeight::class)]
#[CoversClass(Transaction::class)]
#[CoversClass(TransactionIntent::class)]
#[CoversClass(TransferService::class)]
final class TransactionLookupTest extends TestCase
{
    private const int HEIGHT = 123;
    private const string OWNER = '410000000000000000000000000000000000000000';
    private const string RECIPIENT = '410000000000000000000000000000000000000001';

    /**
     * A confirmed native transfer normally omits both zero status fields.
     */
    public function testNativeTransferOmittedResultIsResolvedWithMatchingTransaction(): void
    {
        $transaction = $this->transfer();
        $id = $transaction->id();
        $transport = new QueueTransport(
            HttpResponseFactory::json($transaction->toArray()),
            HttpResponseFactory::json($this->receipt($id)),
        );
        $service = $this->service($transport);
        $found = $service->find(strtoupper($id));
        $receipt = $service->receipt($id);
        self::assertNotNull($found);
        self::assertNotNull($receipt);
        self::assertSame($id, $found->id());
        self::assertSame(ExecutionStatus::Unknown, $receipt->executionStatus());
        self::assertSame(ExecutionStatus::Succeeded, $receipt->executionStatus($found));
        self::assertTrue($receipt->isSuccessful($found));
        self::assertSame($receipt, $receipt->requireSuccessfulExecution($found));
        self::assertSame('https://node.example/walletsolidity/gettransactionbyid', $transport->request()->uri);
        self::assertSame(['value' => $id, 'visible' => true], $transport->request()->parameters);
        self::assertCount(2, $transport->requests());
    }

    /**
     * A successful envelope alone cannot establish contract execution.
     */
    public function testContractExecutionRequiresTvmSuccessAndNoTopLevelFailure(): void
    {
        $transaction = TransactionFixture::transaction(new TransactionIntent(
            'TriggerSmartContract',
            Address::fromHex(self::OWNER),
            ['contract_address' => Address::fromHex(self::RECIPIENT), 'data' => 'deadbeef'],
        ));
        $data = $this->receipt($transaction->id());
        $incomplete = TransactionReceipt::fromNodeData($data + ['result' => 'SUCESS']);
        self::assertSame(ExecutionStatus::Unknown, $incomplete->executionStatus($transaction));
        self::assertFalse($incomplete->isSuccessful($transaction));
        $failed = TransactionReceipt::fromNodeData($data + ['result' => 'FAILED', 'receipt' => ['result' => 'SUCCESS']]);
        self::assertFalse($failed->isSuccessful());
        self::assertSame(ExecutionStatus::Failed, $failed->executionStatus($transaction));
        $revert = TransactionReceipt::fromNodeData($data + ['receipt' => ['result' => 'REVERT']]);
        self::assertSame(ExecutionStatus::Failed, $revert->executionStatus($transaction));
        $success = TransactionReceipt::fromNodeData($data + ['receipt' => ['result' => 'SUCCESS']]);
        self::assertTrue($success->isSuccessful($transaction));
    }

    /**
     * Preserves explicit failures even for transfers that normally omit a status.
     */
    public function testNativeFailuresAndUnrecognizedCodesCannotBeReportedAsSuccess(): void
    {
        $transaction = $this->transfer();
        $data = $this->receipt($transaction->id());
        $success = TransactionReceipt::fromNodeData($data + ['result' => 'SUCESS']);
        self::assertTrue($success->isSuccessful($transaction));
        $failed = TransactionReceipt::fromNodeData($data + ['result' => 'FAILED']);
        self::assertFalse($failed->isSuccessful($transaction));
        $unknown = TransactionReceipt::fromNodeData($data + ['result' => 'FUTURE_CODE']);
        self::assertSame(ExecutionStatus::Unknown, $unknown->executionStatus($transaction));
        $future = TransactionReceipt::fromNodeData($data + ['receipt' => ['result' => 'FUTURE_TVM_CODE']]);
        self::assertSame(ExecutionStatus::Unknown, $future->executionStatus($transaction));
        self::assertSame('FUTURE_TVM_CODE', $future->executionResult);
        $body = $transaction->toArray();
        $body['ret'] = [['contractRet' => 'TRANSFER_FAILED']];
        self::assertSame(ExecutionStatus::Failed, $success->executionStatus(Transaction::fromNodeData($body)));
        $this->expectException(TransactionException::class);
        $this->expectExceptionMessage('TRANSFER_FAILED');
        $success->requireSuccessfulExecution(Transaction::fromNodeData($body));
    }

    /**
     * Failure in a later result takes priority even if the receipt and first row say SUCCESS.
     */
    public function testReceiptDoesNotIgnoreLaterExecutionFailures(): void
    {
        $body = $this->transfer()->toArray();
        $body['ret'] = [['contractRet' => 'SUCCESS'], ['contractRet' => 'OUT_OF_ENERGY']];
        $transaction = Transaction::fromNodeData($body);
        $receipt = TransactionReceipt::fromNodeData($this->receipt($transaction->id()) + [
            'receipt' => ['result' => 'SUCCESS'],
        ]);

        self::assertSame(ExecutionStatus::Failed, $receipt->executionStatus($transaction));
        $this->expectException(TransactionException::class);
        $this->expectExceptionMessage('OUT_OF_ENERGY');
        $receipt->requireSuccessfulExecution($transaction);
    }

    /**
     * An explicit null code or an extra row cannot prove a native transfer succeeded.
     */
    public function testAmbiguousExecutionResultsAreInconclusive(): void
    {
        $transaction = $this->transfer();
        $body = $transaction->toArray();
        $receipt = TransactionReceipt::fromNodeData($this->receipt($transaction->id()));
        foreach ([[['ret' => null]], [['contractRet' => null]], [[], []]] as $results) {
            $body['ret'] = $results;
            self::assertSame(ExecutionStatus::Unknown, $receipt->executionStatus(Transaction::fromNodeData($body)));
        }

        $body['ret'] = null;
        $this->expectException(ResponseDecodingException::class);
        $receipt->executionStatus(Transaction::fromNodeData($body));
    }

    /**
     * The protocol assigns different meanings to numeric 1 in ret and contractRet.
     */
    public function testNumericTransactionResultFieldsUseTheirOwnEnums(): void
    {
        $transaction = $this->transfer();
        $receipt = TransactionReceipt::fromNodeData($this->receipt($transaction->id()));
        $body = $transaction->toArray();
        $body['ret'] = [['ret' => 0, 'contractRet' => 1]];
        self::assertSame(ExecutionStatus::Succeeded, $receipt->executionStatus(Transaction::fromNodeData($body)));
        $body['ret'] = [['ret' => 1, 'contractRet' => 1]];
        self::assertSame(ExecutionStatus::Failed, $receipt->executionStatus(Transaction::fromNodeData($body)));
    }

    /**
     * A signer computation error must not become an empty approved list.
     */
    public function testApprovedSignersPreserveNodeRejectionAndPlainTextMessage(): void
    {
        $service = $this->service(new QueueTransport(HttpResponseFactory::json([
            'result' => ['code' => 'SIGNATURE_FORMAT_ERROR', 'message' => 'invalid signature'],
        ])));

        try {
            $service->approvedSigners($this->transfer());
            self::fail('A signer error must be reported to the caller.');
        } catch (NodeException $exception) {
            self::assertSame('SIGNATURE_FORMAT_ERROR', $exception->nodeCode);
            self::assertSame('invalid signature', $exception->getMessage());
        }
    }

    /**
     * The same numeric code has different meanings in the two signature RPCs.
     */
    public function testInsufficientWeightIsAValidPartialResultOnlyForSignWeight(): void
    {
        $partial = [
            'permission' => ['threshold' => 2, 'keys' => [['address' => self::OWNER, 'weight' => 2]]],
            'result' => ['code' => 1],
        ];
        $service = $this->service(new QueueTransport(
            HttpResponseFactory::json($partial),
            HttpResponseFactory::json(['result' => ['code' => 'NOT_ENOUGH_PERMISSION']] + $partial),
            HttpResponseFactory::json(['result' => ['code' => 1]]),
        ));
        $transaction = $this->transfer();

        self::assertFalse($service->signatureWeight($transaction)->hasRequiredWeight());
        self::assertSame(0, $service->signatureWeight($transaction)->currentWeight);
        $this->expectException(NodeException::class);
        $service->approvedSigners($transaction);
    }

    /**
     * Successful zero-valued results can be omitted from both protobuf envelopes.
     */
    public function testSuccessfulSignatureResultsAllowOmittedCodes(): void
    {
        $data = [
            'permission' => ['threshold' => 1, 'keys' => [['address' => self::OWNER, 'weight' => 1]]],
            'current_weight' => 1,
            'approved_list' => [self::OWNER],
        ];
        $service = $this->service(new QueueTransport(
            HttpResponseFactory::json(['result' => ['code' => 'ENOUGH_PERMISSION']] + $data),
            HttpResponseFactory::json(['result' => new \stdClass()] + $data),
            HttpResponseFactory::json(['result' => ['code' => 0]]),
            HttpResponseFactory::json(['result' => ['code' => false]]),
        ));
        $transaction = $this->transfer();

        self::assertTrue($service->signatureWeight($transaction)->hasRequiredWeight());
        self::assertSame(self::OWNER, $service->approvedSigners($transaction)[0]->toHex());
        self::assertSame([], $service->approvedSigners($transaction));
        $this->expectException(ResponseDecodingException::class);
        $service->approvedSigners($transaction);
    }

    /**
     * A contradictory summary must not let an insufficient signature set appear complete.
     */
    public function testSignatureWeightRequiresConsistentResultCodeAndThreshold(): void
    {
        $service = $this->service(new QueueTransport(HttpResponseFactory::json([
            'permission' => ['threshold' => 1, 'keys' => [['address' => self::OWNER, 'weight' => 1]]],
            'result' => ['code' => 'NOT_ENOUGH_PERMISSION'],
            'current_weight' => 1,
            'approved_list' => [self::OWNER],
        ])));
        $this->expectException(ResponseDecodingException::class);
        $service->signatureWeight($this->transfer());
    }

    /**
     * Preserve a node rejection when the failed calculation omits permission details.
     */
    public function testWeightErrorsAreReportedBeforeDecodingPermissionFields(): void
    {
        $service = $this->service(new QueueTransport(HttpResponseFactory::json([
            'result' => ['code' => 'PERMISSION_ERROR', 'message' => 'missing permission'],
        ])));
        $this->expectException(NodeException::class);
        $this->expectExceptionMessage('missing permission');
        $service->signatureWeight($this->transfer());
    }

    /**
     * Existing callers handle a malformed list container as a transaction error.
     */
    public function testMalformedSignerListRetainsTransactionException(): void
    {
        $service = $this->service(new QueueTransport(HttpResponseFactory::json([
            'result' => ['code' => 'SUCCESS'],
            'approved_list' => 'invalid',
        ])));
        $this->expectException(TransactionException::class);
        $service->approvedSigners($this->transfer());
    }

    /**
     * Rejects a receipt and transaction from different lookups before interpreting either.
     */
    public function testReceiptRejectsUnrelatedTransaction(): void
    {
        $receipt = TransactionReceipt::fromNodeData($this->receipt(str_repeat('aa', 32)));
        $this->expectException(TransactionException::class);

        $receipt->isSuccessful($this->transfer());
    }

    /**
     * A valid transaction for a different identifier must never satisfy a lookup.
     */
    public function testLookupRejectsMismatchedTransactionIdsAndHeights(): void
    {
        $transaction = $this->transfer();
        $id = str_repeat('ab', 32);
        $other = $this->receipt($transaction->id());
        $service = $this->service(new QueueTransport(
            HttpResponseFactory::json($transaction->toArray()),
            HttpResponseFactory::json($transaction->toArray()),
            HttpResponseFactory::json($other),
            HttpResponseFactory::json([$other]),
        ));
        foreach ([
            static fn () => $service->find($id),
            static fn () => $service->pending($id),
            static fn () => $service->receipt($id),
            static fn () => $service->blockReceipts(self::HEIGHT + 1),
        ] as $lookup) {
            try {
                $lookup();
                self::fail('The node returned data for a different lookup.');
            } catch (ResponseDecodingException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    /**
     * Checks pending, latest and solidified routes with absent data and decimal counters.
     */
    public function testLookupRoutesPreserveMissingResultsAndExactIds(): void
    {
        $transaction = $this->transfer();
        $id = $transaction->id();
        $transport = new QueueTransport(
            HttpResponseFactory::json([]),
            HttpResponseFactory::json([]),
            HttpResponseFactory::json([]),
            HttpResponseFactory::json(['txId' => [strtoupper($id)]]),
            HttpResponseFactory::json(['pendingSize' => '1']),
            HttpResponseFactory::json($transaction->toArray()),
            HttpResponseFactory::json([$this->receipt($id)]),
            HttpResponseFactory::json(['count' => '1']),
        );
        $service = $this->service($transport);
        self::assertNull($service->find($id, ConfirmationLevel::Latest));
        self::assertNull($service->receipt($id));
        self::assertNull($service->pending($id));
        self::assertSame([$id], $service->pendingIds());
        self::assertSame(1, $service->pendingCount());
        $pending = $service->pending($id);
        self::assertNotNull($pending);
        self::assertSame($id, $pending->id());
        self::assertSame($id, $service->blockReceipts(self::HEIGHT)[0]->transactionId);
        self::assertSame(1, $service->confirmedBlockTransactionCount(self::HEIGHT));
        self::assertSame('https://node.example/wallet/gettransactionbyid', $transport->request()->uri);
        self::assertSame(['value' => $id], $transport->request(2)->parameters);
    }

    /**
     * Accepts the same canonical integer representation as the transaction encoder.
     */
    public function testDecimalExpirationIsComparedAtMillisecondPrecision(): void
    {
        $source = $this->transfer();
        $data = $source->toArray();
        $data['raw_data'] = array_replace($source->rawData(), ['expiration' => '4102444800000']);
        $transaction = Transaction::fromNodeData($data);
        self::assertFalse($transaction->isExpired(new DateTimeImmutable('2099-12-31T23:59:59.999Z')));
        self::assertTrue($transaction->isExpired(new DateTimeImmutable('2100-01-01T00:00:00Z')));
    }

    /**
     * An empty memo has the same wire representation as an omitted memo.
     */
    public function testEmptyMemoDoesNotProduceAnExtraField(): void
    {
        $transport = new QueueTransport(HttpResponseFactory::json(TransactionFixture::data($this->intent())));
        $api = new ApiClient(NodeConfiguration::custom('https://node.example'), $transport);
        $transaction = (new TransferService(new TransactionFactory($api)))->createTrxTransfer(
            Address::fromHex(self::OWNER),
            Address::fromHex(self::RECIPIENT),
            Amount::fromAtomic(1),
            Memo::fromText(''),
        );
        self::assertNull($transaction->approvedIntent()->memoHex());
        self::assertArrayNotHasKey('extra_data', $transport->request()->parameters);
    }

    /**
     * Uses a single ordinary transfer with no key material or real network requests.
     */
    private function intent(): TransactionIntent
    {
        return new TransactionIntent('TransferContract', Address::fromHex(self::OWNER), [
            'to_address' => Address::fromHex(self::RECIPIENT),
            'amount' => 1,
        ]);
    }

    /**
     * Models the native contract result in a solidified transaction body.
     */
    private function transfer(): Transaction
    {
        return Transaction::fromNodeData(TransactionFixture::data($this->intent()) + [
            'ret' => [['contractRet' => 'SUCCESS']],
        ]);
    }

    /**
     * Supplies the minimum valid native receipt without a TVM-specific result.
     *
     * @return array{id: string, blockNumber: int, blockTimeStamp: int}
     */
    private function receipt(string $id): array
    {
        return ['id' => $id, 'blockNumber' => self::HEIGHT, 'blockTimeStamp' => 1_700_000_000_000];
    }

    /**
     * Routes all service requests to the per-test queue.
     */
    private function service(QueueTransport $transport): TransactionService
    {
        return new TransactionService(new ApiClient(NodeConfiguration::custom('https://node.example'), $transport));
    }
}
