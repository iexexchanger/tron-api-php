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

namespace IEXBase\TronAPI\Tests\Contract;

use IEXBase\TronAPI\Api\ApiClient;
use IEXBase\TronAPI\Api\ApiResponse;
use IEXBase\TronAPI\Configuration\NodeConfiguration;
use IEXBase\TronAPI\Contract\Abi;
use IEXBase\TronAPI\Contract\AbiCodec;
use IEXBase\TronAPI\Contract\AbiEntry;
use IEXBase\TronAPI\Contract\AbiParameter;
use IEXBase\TronAPI\Contract\ContractCall;
use IEXBase\TronAPI\Contract\ContractCallResult;
use IEXBase\TronAPI\Contract\ContractDefinition;
use IEXBase\TronAPI\Contract\DeploymentRequest;
use IEXBase\TronAPI\Contract\DeploymentTransaction;
use IEXBase\TronAPI\Contract\Token\TokenAbi;
use IEXBase\TronAPI\Contract\Token\Trc20Contract;
use IEXBase\TronAPI\Crypto\ContractAddress;
use IEXBase\TronAPI\Crypto\LocalPrivateKeySigner;
use IEXBase\TronAPI\Exception\ContractException;
use IEXBase\TronAPI\Exception\ContractExecutionException;
use IEXBase\TronAPI\Exception\NodeException;
use IEXBase\TronAPI\Exception\ResponseDecodingException;
use IEXBase\TronAPI\Model\EnergyEstimate;
use IEXBase\TronAPI\Model\TransactionReceipt;
use IEXBase\TronAPI\Service\ContractService;
use IEXBase\TronAPI\Tests\Support\HttpResponseFactory;
use IEXBase\TronAPI\Tests\Support\QueueTransport;
use IEXBase\TronAPI\Tests\Support\TransactionFixture;
use IEXBase\TronAPI\Transaction\Transaction;
use IEXBase\TronAPI\Transaction\TransactionFactory;
use IEXBase\TronAPI\Transaction\TransactionIntent;
use IEXBase\TronAPI\Value\Address;
use IEXBase\TronAPI\Value\Amount;
use IEXBase\TronAPI\Value\ByteString;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Verifies ABI-aware reads, token values, reverts, transactions, and deployment.
 */
#[CoversClass(ContractService::class)]
#[CoversClass(ApiResponse::class)]
#[CoversClass(EnergyEstimate::class)]
#[CoversClass(ContractCall::class)]
#[CoversClass(ContractCallResult::class)]
#[CoversClass(ContractDefinition::class)]
#[CoversClass(DeploymentRequest::class)]
#[CoversClass(DeploymentTransaction::class)]
#[CoversClass(ContractAddress::class)]
#[CoversClass(TokenAbi::class)]
#[CoversClass(Trc20Contract::class)]
final class ContractWorkflowTest extends TestCase
{
    private const string OWNER_KEY = '0000000000000000000000000000000000000000000000000000000000000001';
    private const string CONTRACT = 'TPL66VK2gCXNCD7EJg9pgJRfqcRazjhUZY';

    /**
     * A successful RPC envelope can contain a failed TVM execution with ABI revert data.
     */
    public function testSimulationChecksExecutionBeforeDecodingOutputs(): void
    {
        $address = Address::fromBase58(self::CONTRACT);
        $revert = '08c379a0' . (new AbiCodec())->encodeParameters(
            [new AbiParameter('reason', 'string')],
            ['insufficient balance'],
        );
        $service = $this->service(new QueueTransport(HttpResponseFactory::json([
            'result' => ['result' => true],
            'transaction' => ['ret' => [['ret' => 'FAILED']]],
            'constant_result' => [$revert],
        ])));
        $entry = new AbiEntry('function', 'quote', [], [new AbiParameter('', 'uint256')], 'view');
        $this->expectException(ContractExecutionException::class);
        $this->expectExceptionMessage('insufficient balance');

        $service->read(new ContractCall($address, $address, $entry));
    }

    /**
     * Keeps the node error when a failed simulation provides no decodable revert data.
     */
    public function testFailedVoidSimulationRetainsTheNodeMessage(): void
    {
        $address = Address::fromBase58(self::CONTRACT);
        $service = $this->service(new QueueTransport(HttpResponseFactory::json([
            'result' => ['result' => true, 'message' => bin2hex('execution failed')],
            'transaction' => ['ret' => [['ret' => 'FAILED']]],
            'constant_result' => ['ff'],
        ])));
        $this->expectException(NodeException::class);
        $this->expectExceptionMessage('execution failed');

        $service->simulate(new ContractCall(
            $address,
            $address,
            new AbiEntry('function', 'execute', [], [], 'nonpayable'),
        ));
    }

    /**
     * Rejects TVM failures reported by contractRet when the request itself succeeded.
     */
    public function testSimulationRejectsOutOfEnergyBeforeDecoding(): void
    {
        $address = Address::fromBase58(self::CONTRACT);
        $service = $this->service(new QueueTransport(HttpResponseFactory::json([
            'result' => ['result' => true],
            'transaction' => ['ret' => [['contractRet' => 'OUT_OF_ENERGY']]],
        ])));
        $this->expectException(NodeException::class);
        $this->expectExceptionMessage('OUT_OF_ENERGY');
        $service->simulate(new ContractCall($address, $address, new AbiEntry('function', 'run', [], [], 'nonpayable')));
    }

    /**
     * A later failed result invalidates the entire simulation before outputs are read.
     */
    public function testSimulationChecksEveryReportedResult(): void
    {
        $address = Address::fromBase58(self::CONTRACT);
        $service = $this->service(new QueueTransport(HttpResponseFactory::json([
            'result' => ['result' => true],
            'transaction' => ['ret' => [['contractRet' => 'SUCCESS'], ['contractRet' => 'REVERT']]],
        ])));
        $this->expectException(NodeException::class);
        $this->expectExceptionMessage('REVERT');
        $service->simulate(new ContractCall($address, $address, new AbiEntry('function', 'run', [], [], 'nonpayable')));
    }

    /**
     * An explicitly malformed transaction cannot be treated as omitted execution metadata.
     */
    public function testSimulationRejectsMalformedExecutionMetadata(): void
    {
        $address = Address::fromBase58(self::CONTRACT);
        $call = new ContractCall($address, $address, new AbiEntry('function', 'run', [], [], 'nonpayable'));
        foreach (['invalid', ['ret' => null], ['ret' => [[], []]]] as $transaction) {
            $service = $this->service(new QueueTransport(HttpResponseFactory::json([
                'result' => ['result' => true],
                'transaction' => $transaction,
            ])));
            try {
                $service->simulate($call);
                self::fail('The malformed simulation was accepted.');
            } catch (ResponseDecodingException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    /**
     * java-tron omits the default successful result in an otherwise populated ret list.
     */
    public function testSimulationAcceptsDefaultSuccessfulReturnEntry(): void
    {
        $address = Address::fromBase58(self::CONTRACT);
        $service = $this->service(new QueueTransport(HttpResponseFactory::json([
            'result' => ['result' => true],
            'transaction' => ['ret' => [[]]],
            'constant_result' => [str_pad('7', 64, '0', STR_PAD_LEFT)],
        ])));
        $entry = new AbiEntry('function', 'quote', [], [new AbiParameter('', 'uint256')], 'view');

        self::assertSame('7', $service->read(new ContractCall($address, $address, $entry))->outputs->value(0));
    }

    /**
     * Verifies the TRC-10 ID as the numeric int64 field returned by java-tron.
     */
    public function testPayableCallMatchesNumericTokenId(): void
    {
        $owner = (new LocalPrivateKeySigner(self::OWNER_KEY))->address();
        $call = new ContractCall(
            $owner,
            Address::fromBase58(self::CONTRACT),
            new AbiEntry('function', 'deposit', [], [], 'payable'),
            tokenId: '1002000',
            tokenValue: Amount::fromAtomic(25, 0),
        );
        $fee = Amount::fromDecimal('10');
        $intent = new TransactionIntent('TriggerSmartContract', $owner, [
            ...$call->contractFields(),
            'token_id' => 1_002_000,
        ], feeLimit: $fee);
        $transport = new QueueTransport(HttpResponseFactory::json(TransactionFixture::data($intent)));
        $transaction = $this->service($transport)->createTransaction($call, $fee);

        self::assertSame(1_002_000, $transport->request()->parameters['token_id']);
        self::assertSame(1_002_000, $transaction->approvedIntent()->contractFields()['token_id']);
    }

    /**
     * New deployments need a positive origin Energy limit, including the default request.
     */
    public function testDeploymentUsesPositiveOriginEnergyLimit(): void
    {
        $owner = Address::fromBase58(self::CONTRACT);
        $abi = new Abi([]);
        $code = ByteString::fromHex('6000');
        $fee = Amount::fromDecimal('10');
        $request = new DeploymentRequest($owner, 'Counter', $abi, $code, [], $fee);
        self::assertSame(10_000_000, $request->nodeFields()['origin_energy_limit']);

        $this->expectException(ContractException::class);
        new DeploymentRequest($owner, 'Counter', $abi, $code, [], $fee, originEnergyLimit: 0);
    }

    /**
     * Uses one ABI across metadata, estimation, calldata and receipt decoding.
     */
    public function testLoadedContractAndReceiptUseTheSameAbi(): void
    {
        $address = Address::fromBase58(self::CONTRACT);
        $entries = [
            ['type' => 'function', 'name' => 'read', 'stateMutability' => 'view', 'inputs' => [], 'outputs' => []],
            ['type' => 'event', 'name' => 'Changed', 'inputs' => []],
        ];
        $metadata = ['contract_address' => self::CONTRACT, 'abi' => $entries, 'custom' => 42];
        $transport = new QueueTransport(
            HttpResponseFactory::json($metadata),
            HttpResponseFactory::json(['runtimecode' => '6000']),
            HttpResponseFactory::json(['result' => ['result' => true], 'energy_required' => '9007199254740993']),
        );
        $service = $this->service($transport);
        $contract = $service->get($address);
        self::assertNotNull($contract);
        self::assertSame($metadata, $contract->rawData());
        self::assertSame($metadata, $contract->jsonSerialize());
        self::assertSame('6000', $service->information($address)['runtimecode']);
        $call = ContractCall::forContract($contract, $address, 'read');
        self::assertTrue($call->callValue()->isZero());
        self::assertNull($call->tokenValue());
        self::assertSame('9007199254740993', $service->estimateEnergy($call)->energyRequired);
        self::assertSame('read()', $service->decodeFunctionCall($contract->abi, $call->dataHex())->signature());

        $abi = Abi::fromJson(json_encode($entries, JSON_THROW_ON_ERROR));
        $topic = $abi->event('Changed()')->eventTopic();
        $log = ['address' => $address->toEvmHex(false), 'topics' => [$topic], 'data' => ''];
        $receipt = TransactionReceipt::fromNodeData([
            'id' => str_repeat('ab', 32), 'blockNumber' => 10, 'blockTimeStamp' => 100, 'log' => [$log],
        ]);
        $decoded = $service->decodeReceiptEvents($receipt, $abi);
        self::assertSame('Changed', $decoded[0]->event?->name);
        self::assertSame([$topic], $decoded[0]->topics());
        self::assertSame($log, $service->decodeEvent($log, $abi, 'Changed()')->rawData());
        self::assertCount(3, $transport->requests());
    }

    /**
     * Preserves an explicit zero percent and verifies every contract administration request locally.
     */
    public function testContractAdministrationBuildsVerifiedUnsignedTransactions(): void
    {
        $owner = (new LocalPrivateKeySigner(self::OWNER_KEY))->address();
        $contract = Address::fromBase58(self::CONTRACT);
        $fields = ['contract_address' => $contract];
        $transport = TransactionFixture::transport($owner, [
            'UpdateSettingContract' => $fields + ['consume_user_resource_percent' => 0],
            'UpdateEnergyLimitContract' => $fields + ['origin_energy_limit' => 123],
            'ClearABIContract' => $fields,
        ]);
        $service = $this->service($transport);
        self::assertFalse($service->updateCallerEnergyPercent($owner, $contract, 0)->isSigned());
        self::assertFalse($service->updateOriginEnergyLimit($owner, $contract, 123)->isSigned());
        self::assertFalse($service->clearAbi($owner, $contract)->isSigned());
        self::assertSame(0, $transport->request()->parameters['consume_user_resource_percent']);
        self::assertSame(123, $transport->request(1)->parameters['origin_energy_limit']);
        self::assertSame(self::CONTRACT, $transport->request(2)->parameters['contract_address']);
    }

    /**
     * Sends a confirmed constant call and decodes its arbitrary-precision result.
     */
    public function testConfirmedContractReadDecodesOutput(): void
    {
        $codec = new AbiCodec();
        $function = new AbiEntry('function', 'balanceOf', [
            new AbiParameter('owner', 'address'),
        ], [new AbiParameter('balance', 'uint256')], 'view');
        $output = $codec->encodeParameters($function->outputs(), ['9007199254740993']);
        $transport = new QueueTransport(HttpResponseFactory::json([
            'result' => ['result' => true],
            'constant_result' => [$output],
            'energy_used' => '1234',
            'energy_penalty' => 5,
        ]));
        $service = $this->service($transport);
        $owner = (new LocalPrivateKeySigner(self::OWNER_KEY))->address();
        $call = new ContractCall(
            $owner,
            Address::fromBase58(self::CONTRACT),
            $function,
            [$owner],
        );
        $result = $service->read($call);

        self::assertSame('9007199254740993', $result->outputs->value('balance'));
        self::assertSame('1234', $result->energyUsed);
        self::assertSame('5', $result->energyPenalty);
        self::assertSame('/walletsolidity/triggerconstantcontract', parse_url($transport->request()->uri, PHP_URL_PATH));
        self::assertSame('balanceOf(address)', $transport->request()->parameters['function_selector']);
    }

    /**
     * Converts a node-rejected simulation into a decoded Solidity failure exception.
     */
    public function testRevertedSimulationExposesDecodedFailure(): void
    {
        $codec = new AbiCodec();
        $function = new AbiEntry('function', 'willFail', [], [], 'view');
        $failure = '08c379a0' . $codec->encodeParameters(
            [new AbiParameter('reason', 'string')],
            ['permission denied'],
        );
        $service = $this->service(new QueueTransport(HttpResponseFactory::json([
            'result' => ['result' => false, 'message' => bin2hex('REVERT')],
            'constant_result' => [$failure],
        ])));
        $this->expectException(ContractExecutionException::class);
        $this->expectExceptionMessage('permission denied');

        $service->read(new ContractCall(
            (new LocalPrivateKeySigner(self::OWNER_KEY))->address(),
            Address::fromBase58(self::CONTRACT),
            $function,
        ));
    }

    /**
     * Loads and validates a deployed contract definition including java-tron ABI shape.
     */
    public function testContractDefinitionRetainsTypedMetadata(): void
    {
        $contractAddress = Address::fromBase58(self::CONTRACT);
        $owner = (new LocalPrivateKeySigner(self::OWNER_KEY))->address();
        $transport = new QueueTransport(HttpResponseFactory::json([
            'contract_address' => $contractAddress->toBase58(),
            'origin_address' => $owner->toBase58(),
            'name' => 'Treasury',
            'abi' => ['entrys' => [[
                'type' => 'function',
                'name' => 'version',
                'inputs' => [],
                'outputs' => [['name' => '', 'type' => 'uint256']],
                'stateMutability' => 'view',
            ]]],
            'bytecode' => '60006000',
            'consume_user_resource_percent' => 40,
            'origin_energy_limit' => '1000000',
        ]));
        $definition = $this->service($transport)->get($contractAddress);

        self::assertInstanceOf(ContractDefinition::class, $definition);
        self::assertSame('Treasury', $definition->name);
        self::assertSame('version()', $definition->function('version')->signature());
        self::assertSame(40, $definition->callerEnergyPercent);
        self::assertSame('1000000', $definition->originEnergyLimit);
    }

    /**
     * Caches TRC-20 decimals and applies them to exact token supply values.
     */
    public function testTrc20MetadataUsesTokenSpecificDecimals(): void
    {
        $codec = new AbiCodec();
        $abi = TokenAbi::trc20();
        $transport = new QueueTransport(
            HttpResponseFactory::json([
                'result' => ['result' => true],
                'constant_result' => [$codec->encodeParameters(
                    $abi->function('decimals()')->outputs(),
                    ['6'],
                )],
            ]),
            HttpResponseFactory::json([
                'result' => ['result' => true],
                'constant_result' => [$codec->encodeParameters(
                    $abi->function('totalSupply()')->outputs(),
                    ['1000000000000000'],
                )],
            ]),
        );
        $owner = (new LocalPrivateKeySigner(self::OWNER_KEY))->address();
        $token = $this->service($transport)->trc20(Address::fromBase58(self::CONTRACT), $owner);

        self::assertSame([6, 6], [$token->decimals(), $token->decimals()]);
        self::assertCount(1, $transport->requests());
        self::assertSame('1000000000', $token->totalSupply()->decimalValue());
        self::assertCount(2, $transport->requests());
    }

    /**
     * Builds and verifies a state-changing ABI call with a strict fee ceiling.
     */
    public function testContractTransactionUsesEncodedIntent(): void
    {
        $owner = (new LocalPrivateKeySigner(self::OWNER_KEY))->address();
        $contract = Address::fromBase58(self::CONTRACT);
        $abi = TokenAbi::trc20();
        $call = new ContractCall(
            $owner,
            $contract,
            $abi->function('transfer(address,uint256)'),
            [$owner, '123456'],
            abi: $abi,
        );
        $feeLimit = Amount::fromDecimal('20');
        $intent = new TransactionIntent(
            'TriggerSmartContract',
            $owner,
            $call->contractFields(),
            feeLimit: $feeLimit,
        );
        $transport = new QueueTransport(HttpResponseFactory::json(TransactionFixture::data($intent)));
        $transaction = $this->service($transport)->createTransaction($call, $feeLimit);

        self::assertSame($intent->contractType, $transaction->singleContract()['type']);
        self::assertSame(20_000_000, $transport->request()->parameters['fee_limit']);
        self::assertSame('transfer(address,uint256)', $transport->request()->parameters['function_selector']);
        self::assertSame($call->parameterHex(), $transport->request()->parameters['parameter']);
    }

    /**
     * Verifies a node-predicted deployment address against local TRON derivation.
     */
    public function testDeploymentAddressIsVerifiedLocally(): void
    {
        $owner = (new LocalPrivateKeySigner(self::OWNER_KEY))->address();
        $abi = new Abi([new AbiEntry('constructor', '', [
            new AbiParameter('settings', 'tuple', [
                new AbiParameter('initialValue', 'uint256'),
                new AbiParameter('administrator', 'address'),
            ]),
        ], [], 'nonpayable')]);
        $request = new DeploymentRequest(
            $owner,
            'Counter',
            $abi,
            ByteString::fromHex('60006000'),
            [['initialValue' => '7', 'administrator' => $owner]],
            Amount::fromDecimal('100'),
            originEnergyLimit: 10_000,
        );
        $intent = new TransactionIntent(
            'CreateSmartContract',
            $owner,
            $request->contractFields(),
            feeLimit: $request->feeLimit,
        );
        $data = TransactionFixture::data($intent);
        $fixtureTransaction = Transaction::fromNodeData($data);
        $predicted = ContractAddress::fromTransaction($owner, $fixtureTransaction->id());
        $data['contract_address'] = $predicted->toBase58();
        $transport = new QueueTransport(HttpResponseFactory::json($data));
        $deployment = $this->service($transport)->deploy($request);

        self::assertTrue($predicted->equals($deployment->contractAddress));
        self::assertSame(
            $request->deploymentBytecode()->toHex(false),
            $transport->request()->parameters['bytecode'],
        );
        $rawData = $data['raw_data'] ?? null;
        self::assertIsArray($rawData);
        $contracts = $rawData['contract'] ?? null;
        self::assertIsArray($contracts);
        $contract = $contracts[0] ?? null;
        self::assertIsArray($contract);
        $parameter = $contract['parameter'] ?? null;
        self::assertIsArray($parameter);
        $value = $parameter['value'] ?? null;
        self::assertIsArray($value);
        $newContract = $value['new_contract'] ?? null;
        self::assertIsArray($newContract);
        $protocolAbi = $newContract['abi'] ?? null;
        self::assertIsArray($protocolAbi);
        $entries = $protocolAbi['entrys'] ?? null;
        self::assertIsArray($entries);
        $constructor = $entries[0] ?? null;
        self::assertIsArray($constructor);
        $inputs = $constructor['inputs'] ?? null;
        self::assertIsArray($inputs);
        $settings = $inputs[0] ?? null;
        self::assertIsArray($settings);
        self::assertArrayNotHasKey('components', $settings);
        self::assertSame(100_000_000, $transport->request()->parameters['fee_limit']);
    }

    /**
     * Creates a contract service over an isolated custom FullNode topology.
     */
    private function service(QueueTransport $transport): ContractService
    {
        $api = new ApiClient(NodeConfiguration::custom('https://node.example'), $transport);

        return new ContractService($api, new TransactionFactory($api));
    }
}
