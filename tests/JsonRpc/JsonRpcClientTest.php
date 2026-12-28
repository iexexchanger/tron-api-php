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

namespace IEXBase\TronAPI\Tests\JsonRpc;

use Fiber;
use IEXBase\TronAPI\Api\ApiClient;
use IEXBase\TronAPI\Configuration\NodeConfiguration;
use IEXBase\TronAPI\Exception\HttpException;
use IEXBase\TronAPI\Exception\JsonRpcException;
use IEXBase\TronAPI\Exception\ResponseDecodingException;
use IEXBase\TronAPI\Exception\ValidationException;
use IEXBase\TronAPI\Http\HttpRequest;
use IEXBase\TronAPI\Http\HttpResponse;
use IEXBase\TronAPI\Http\TransportInterface;
use IEXBase\TronAPI\JsonRpc\BlockTag;
use IEXBase\TronAPI\JsonRpc\CallBlockReference;
use IEXBase\TronAPI\JsonRpc\JsonRpcClient;
use IEXBase\TronAPI\JsonRpc\JsonRpcParameter;
use IEXBase\TronAPI\JsonRpc\JsonRpcResult;
use IEXBase\TronAPI\JsonRpc\LogFilter;
use IEXBase\TronAPI\JsonRpc\Quantity;
use IEXBase\TronAPI\Tests\Support\HttpResponseFactory;
use IEXBase\TronAPI\Tests\Support\QueueTransport;
use IEXBase\TronAPI\Value\Address;
use IEXBase\TronAPI\Value\ByteString;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Verifies JSON-RPC quantities, envelopes, IDs, filters, and exact balances.
 */
#[CoversClass(JsonRpcClient::class)]
#[CoversClass(ApiClient::class)]
#[CoversClass(JsonRpcResult::class)]
#[CoversClass(JsonRpcException::class)]
#[CoversClass(CallBlockReference::class)]
#[CoversClass(JsonRpcParameter::class)]
#[CoversClass(Quantity::class)]
#[CoversClass(LogFilter::class)]
final class JsonRpcClientTest extends TestCase
{
    private const string ACCOUNT = 'TMVQGm1qAQYVdetCeGRRkTWYYrLXuHK2HC';

    /**
     * Checks request order and the distinct byte, quantity, address and boolean codecs.
     */
    public function testTypedStateAndNodeMethodsUseTheirDeclaredCodecs(): void
    {
        $address = Address::fromBase58(self::ACCOUNT);
        $hash = '0x' . str_repeat('ab', 32);
        $methods = [
            'eth_getBlockTransactionCountByHash' => '0x10',
            'eth_getBlockTransactionCountByNumber' => '0x11',
            'eth_getCode' => '0x6001',
            'eth_getStorageAt' => $hash,
            'eth_gasPrice' => '0x2a',
            'eth_newBlockFilter' => '0x12',
            'eth_uninstallFilter' => true,
            'eth_chainId' => '0x2b',
            'eth_coinbase' => $address->toEvmHex(),
            'eth_protocolVersion' => '0x3',
            'net_listening' => false,
            'net_peerCount' => '0x9',
            'net_version' => '42',
            'web3_clientVersion' => 'node-test',
            'web3_sha3' => $hash,
        ];
        $responses = [];
        foreach (array_values($methods) as $index => $result) {
            $responses[] = HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => $index + 1, 'result' => $result]);
        }
        $transport = new QueueTransport(...$responses);
        $client = $this->client($transport);
        self::assertSame('16', $client->blockTransactionCountByHash($hash)->decimal());
        self::assertSame('17', $client->blockTransactionCountByNumber(BlockTag::Latest)->decimal());
        self::assertSame('6001', $client->code($address)->toHex(false));
        self::assertSame($hash, $client->storageAt($address, Quantity::fromDecimal(1))->toHex());
        self::assertSame('42', $client->energyPrice()->decimal());
        $filter = $client->createBlockFilter();
        self::assertSame('"0x12"', json_encode($filter, JSON_THROW_ON_ERROR));
        self::assertTrue($client->uninstallFilter($filter));
        self::assertSame('43', $client->chainId()->decimal());
        self::assertTrue($address->equals($client->coinbase()));
        self::assertSame('3', $client->protocolVersion()->decimal());
        self::assertFalse($client->isListening());
        self::assertSame('9', $client->peerCount()->decimal());
        self::assertSame('42', $client->networkVersion());
        self::assertSame('node-test', $client->clientVersion());
        self::assertSame($hash, $client->sha3(ByteString::fromHex('1234'))->toHex());
        foreach (array_keys($methods) as $index => $method) {
            self::assertSame($method, $transport->request($index)->parameters['method']);
        }
        self::assertSame([$address->toEvmHex(), '0x1', 'latest'], $transport->request(3)->parameters['params']);
        self::assertSame(['0x12'], $transport->request(6)->parameters['params']);
        self::assertSame(['0x1234'], $transport->request(14)->parameters['params']);
    }

    /**
     * Checks the distinct object, tuple, list and false response forms used by java-tron.
     */
    public function testStructuredMethodResultsPreserveTheirNativeShapes(): void
    {
        $hash = '0x' . str_repeat('ab', 32);
        $object = ['blockHash' => $hash, 'extension' => 'custom'];
        $results = [[$hash, null, null], false, $object, [$hash], [$object], null, [$object], $object, $object, $object];
        $responses = [];
        foreach ($results as $index => $result) {
            $responses[] = HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => $index + 1, 'result' => $result]);
        }
        $client = $this->client(new QueueTransport(...$responses));
        $index = Quantity::fromDecimal(1);

        self::assertSame([$hash, null, null], $client->work());
        self::assertFalse($client->syncing());
        self::assertSame($object, $client->syncing());
        self::assertSame([$hash], $client->filterChanges($index));
        self::assertSame([$object], $client->filterChanges($index));
        self::assertNull($client->blockReceipts(BlockTag::Earliest));
        self::assertSame([$object], $client->blockReceiptsByHash($hash));
        self::assertSame($object, $client->blockByHash($hash));
        self::assertSame($object, $client->transactionByBlockHashAndIndex($hash, $index));
        self::assertSame($object, $client->transactionByBlockNumberAndIndex(BlockTag::Latest, $index));
    }

    /**
     * Remote byte and filter payloads must not escape as invalid values or caller errors.
     */
    public function testMalformedTypedResultsAreRejected(): void
    {
        $responses = [];
        foreach (['0xz', true, 'unexpected', [42], [false], [false], 123] as $index => $result) {
            $responses[] = HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => $index + 1, 'result' => $result]);
        }
        $client = $this->client(new QueueTransport(...$responses));
        $operations = [
            static fn () => $client->call([]),
            static fn () => $client->syncing(),
            static fn () => $client->work(),
            static fn () => $client->filterChanges(Quantity::fromDecimal(1)),
            static fn () => $client->blockReceipts(BlockTag::Latest),
            static fn () => $client->buildTransaction([]),
            static fn () => $client->filterChanges(Quantity::fromDecimal(1)),
        ];
        foreach ($operations as $operation) {
            try {
                $operation();
                self::fail('A typed method must reject malformed remote data.');
            } catch (ResponseDecodingException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    /**
     * Preserves integers beyond JavaScript precision and increments request IDs.
     */
    public function testQuantitiesAndSequentialRequestIds(): void
    {
        $transport = new QueueTransport(
            HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x10']),
            HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => 2, 'result' => '0x20000000000001']),
        );
        $client = $this->client($transport);

        self::assertSame('16', $client->blockNumber()->decimal());
        self::assertSame(
            '9007199254740993',
            $client->balance(Address::fromBase58(self::ACCOUNT))->atomicValue(),
        );
        self::assertSame([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'eth_blockNumber',
            'params' => [],
        ], $transport->request(0)->parameters);
        self::assertSame([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'eth_getBalance',
            'params' => [Address::fromBase58(self::ACCOUNT)->toEvmHex(), 'latest'],
        ], $transport->request(1)->parameters);
        self::assertSame('https://rpc.example', $transport->request()->uri);
    }

    /**
     * Parses every node-owned account into the canonical TRON address value.
     */
    public function testNodeOwnedAccountsAreTypedAddresses(): void
    {
        $address = Address::fromBase58(self::ACCOUNT);
        $client = $this->client(new QueueTransport(HttpResponseFactory::json([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [$address->toEvmHex()],
        ])));

        $accounts = $client->accounts();

        self::assertCount(1, $accounts);
        self::assertTrue($address->equals($accounts[0]));
    }

    /**
     * Rejects a response that belongs to another JSON-RPC request.
     */
    public function testMismatchedResponseIdIsRejected(): void
    {
        $client = $this->client(new QueueTransport(HttpResponseFactory::json([
            'jsonrpc' => '2.0',
            'id' => 99,
            'result' => '0x1',
        ])));
        $this->expectException(ResponseDecodingException::class);

        $client->blockNumber();
    }

    /**
     * Preserves the code, message, and data from a valid JSON-RPC error response.
     */
    public function testStructuredJsonRpcErrorIsExposed(): void
    {
        $client = $this->client(new QueueTransport(HttpResponseFactory::json([
            'jsonrpc' => '2.0',
            'id' => 1,
            'error' => [
                'code' => -32602,
                'message' => 'invalid block tag',
                'data' => ['field' => 'block'],
            ],
        ])));

        try {
            $client->blockNumber();
            self::fail('A JSON-RPC error response was returned as a result.');
        } catch (JsonRpcException $exception) {
            self::assertSame(-32602, $exception->rpcCode);
            self::assertSame('invalid block tag', $exception->getMessage());
            self::assertSame(['field' => 'block'], $exception->rpcData);
        }
    }

    /**
     * Sends the current finalized tag for block queries that support it.
     */
    public function testFinalizedBlockTagIsAvailableForBlockQueries(): void
    {
        $transport = new QueueTransport(HttpResponseFactory::json([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => null,
        ]));
        $client = $this->client($transport);

        self::assertNull($client->blockByNumber(BlockTag::Finalized));
        self::assertSame(
            ['finalized', false],
            $transport->request()->parameters['params'],
        );
    }

    /**
     * Keeps the legacy enum case source-compatible without sending an invalid tag.
     */
    public function testPendingBlockTagIsRejectedLocally(): void
    {
        $client = $this->client(new QueueTransport());
        $this->expectException(ValidationException::class);

        $client->blockByNumber(BlockTag::Pending);
    }

    /**
     * Uses eth_call's documented object form without claiming historical execution.
     */
    public function testCallAcceptsNumberAndHashReferenceObjects(): void
    {
        $transport = new QueueTransport(
            HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x']),
            HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => 2, 'result' => '0x']),
        );
        $client = $this->client($transport);
        $hash = str_repeat('ab', 32);

        $client->call([], Quantity::fromDecimal(16));
        $client->call([], CallBlockReference::forHash($hash));

        self::assertSame('[{},{"blockNumber":"0x10"}]', json_encode($transport->request(0)->parameters['params'], JSON_THROW_ON_ERROR));
        self::assertSame('[{},{"blockHash":"0x' . $hash . '"}]', json_encode($transport->request(1)->parameters['params'], JSON_THROW_ON_ERROR));
    }

    /**
     * Filter polling may advance server state before an HTTP failure becomes visible.
     */
    public function testStatefulRpcHttpFailureDoesNotRetry(): void
    {
        $transport = new QueueTransport(
            new HttpResponse(503, ['Retry-After' => ['0']], 'temporary error'),
            HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => 1, 'result' => []]),
        );
        $client = $this->client($transport);
        try {
            $client->filterChanges(Quantity::fromDecimal(1));
            self::fail('Filter changes were requested twice.');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->statusCode);
            self::assertSame(0, $exception->retryAfterSeconds);
            self::assertCount(1, $transport->requests());
        }
    }

    /**
     * A single request must receive an object containing exactly one valid outcome.
     */
    public function testMalformedRpcEnvelopesAreRejected(): void
    {
        $envelopes = [
            [],
            ['jsonrpc' => '2.0', 'id' => 1],
            ['jsonrpc' => '2.0', 'id' => 1, 'result' => null, 'error' => ['code' => -1, 'message' => 'fail']],
            ['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => '1', 'message' => 'fail']],
        ];
        foreach ($envelopes as $envelope) {
            $client = $this->client(new QueueTransport(HttpResponseFactory::json($envelope)));
            try {
                $client->request('provider.lookup');
                self::fail('An invalid RPC envelope was accepted.');
            } catch (ResponseDecodingException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    /**
     * Block filters cannot return arbitrary strings in place of 32-byte block hashes.
     */
    public function testFilterChangesRejectsShortBlockHashes(): void
    {
        $client = $this->client(new QueueTransport(HttpResponseFactory::json([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => ['0x1234'],
        ])));
        $this->expectException(ResponseDecodingException::class);
        $client->filterChanges(Quantity::fromDecimal(1));
    }

    /**
     * An empty object and an empty list collapse to the same PHP array in associative mode.
     */
    public function testWireObjectsAndListsAreValidatedBeforeConversionToArrays(): void
    {
        $responses = [];
        foreach ([new stdClass(), [], [[]], new stdClass(), [], new stdClass()] as $index => $value) {
            $responses[] = HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => $index + 1, 'result' => $value]);
        }
        $client = $this->client(new QueueTransport(...$responses));
        $operations = [
            static fn () => $client->logs(new LogFilter()),
            static fn () => $client->transactionReceipt(str_repeat('aa', 32)),
            static fn () => $client->blockReceipts(BlockTag::Latest),
            static fn () => $client->accounts(),
            static fn () => $client->syncing(),
            static fn () => $client->filterChanges(Quantity::fromDecimal(1)),
        ];
        foreach ($operations as $operation) {
            try {
                $operation();
                self::fail('The JSON result has the wrong container type.');
            } catch (ResponseDecodingException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    /**
     * Keep provider extensions and large integers in both the typed and generic APIs.
     */
    public function testNestedRpcObjectsStillReturnAssociativeArrays(): void
    {
        $body = '{"jsonrpc":"2.0","id":%d,"result":{"events":[{"id":18446744073709551615}],"meta":{}}}';
        $client = $this->client(new QueueTransport(
            new HttpResponse(200, [], sprintf($body, 1)),
            new HttpResponse(200, [], sprintf($body, 2)),
        ));
        $expected = ['events' => [['id' => '18446744073709551615']], 'meta' => []];

        self::assertSame($expected, $client->blockByNumber(BlockTag::Latest));
        self::assertSame($expected, $client->request('provider.history'));
    }

    /**
     * Two suspended requests on one client can finish in reverse order without sharing a response ID.
     */
    public function testInterleavedRequestsMatchTheirOwnResponseIds(): void
    {
        $transport = new class () implements TransportInterface {
            /**
             * Return the pending request to the test until a matching response is ready.
             */
            public function send(HttpRequest $request): HttpResponse
            {
                $response = Fiber::suspend($request);
                if (!$response instanceof HttpResponse) {
                    throw new \LogicException('A suspended test request needs an HTTP response.');
                }

                return $response;
            }
        };
        $client = $this->client($transport);
        $first = new Fiber(static fn (): string => $client->blockNumber()->decimal());
        $second = new Fiber(static fn (): string => $client->networkVersion());
        $request = $first->start();
        $other = $second->start();
        self::assertInstanceOf(HttpRequest::class, $request);
        self::assertInstanceOf(HttpRequest::class, $other);
        self::assertSame(1, $request->parameters['id']);
        self::assertSame(2, $other->parameters['id']);
        $second->resume(HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => 2, 'result' => 'mainnet']));
        $first->resume(HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => 1, 'result' => '0x10']));
        self::assertSame('16', $first->getReturn());
        self::assertSame('mainnet', $second->getReturn());
    }

    /**
     * Empty named parameter sets must remain JSON objects inside a positional list.
     */
    public function testEmptyObjectParametersHaveTheCorrectJsonShape(): void
    {
        $transport = new QueueTransport(
            HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => 1, 'result' => []]),
            HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => 2, 'result' => '0x1']),
            HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => 3, 'result' => '0x2']),
            HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => 4, 'result' => ['txID' => 'test']]),
        );
        $client = $this->client($transport);
        self::assertSame([], $client->logs(new LogFilter()));
        self::assertSame('1', $client->createLogFilter(new LogFilter())->decimal());
        self::assertSame('2', $client->estimateEnergy([])->decimal());
        self::assertSame(['txID' => 'test'], $client->buildTransaction([]));
        foreach ($transport->requests() as $request) {
            self::assertSame('[{}]', json_encode($request->parameters['params'], JSON_THROW_ON_ERROR));
        }
    }

    /**
     * A node sending invalid quantities must surface as a response failure.
     */
    public function testMalformedNodeQuantityIsADecodingError(): void
    {
        $client = $this->client(new QueueTransport(HttpResponseFactory::json([
            'jsonrpc' => '2.0', 'id' => 1, 'result' => '0x01',
        ])));
        $this->expectException(ResponseDecodingException::class);

        $client->blockNumber();
    }

    /**
     * Validates returned object lists while retaining every provider extension.
     */
    public function testLogResultsAreListsOfObjects(): void
    {
        $log = ['address' => '0x01', 'providerField' => ['custom' => 1]];
        $client = $this->client(new QueueTransport(
            HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => 1, 'result' => [$log]]),
            HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => 2, 'result' => ['bad']]),
        ));
        self::assertSame([$log], $client->logs(new LogFilter()));
        $this->expectException(ResponseDecodingException::class);

        $client->filterLogs(Quantity::fromDecimal(1));
    }

    /**
     * Preserves the distinction between a missing transaction and a malformed one.
     */
    public function testNullableResultsRejectScalarTransactions(): void
    {
        $client = $this->client(new QueueTransport(
            HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => 1, 'result' => null]),
            HttpResponseFactory::json(['jsonrpc' => '2.0', 'id' => 2, 'result' => false]),
        ));
        $hash = str_repeat('cd', 32);
        self::assertNull($client->transactionByHash($hash));
        $this->expectException(ResponseDecodingException::class);

        $client->transactionReceipt($hash);
    }

    /**
     * Rejects unsupported historical selectors for state-query methods locally.
     */
    public function testStateReadsAcceptOnlyLatest(): void
    {
        $client = $this->client(new QueueTransport());
        $this->expectException(ValidationException::class);

        $client->balance(Address::fromBase58(self::ACCOUNT), BlockTag::Finalized);
    }

    /**
     * Rejects stateless-only block selectors when creating a stateful filter.
     */
    public function testStatefulFilterRejectsUnsupportedBlockSelectors(): void
    {
        $client = $this->client(new QueueTransport());

        foreach ([
            new LogFilter(BlockTag::Earliest),
            new LogFilter(BlockTag::Finalized),
            new LogFilter(blockHash: str_repeat('ab', 32)),
        ] as $filter) {
            try {
                $client->createLogFilter($filter);
                self::fail('An unsupported eth_newFilter block selector was accepted.');
            } catch (ValidationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * Allows future namespace-style method names while retaining positional parameters.
     */
    public function testGenericRequestAcceptsDottedMethodNames(): void
    {
        $transport = new QueueTransport(HttpResponseFactory::json([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => true,
        ]));
        $client = $this->client($transport);

        self::assertTrue($client->request('vendor.health'));
        self::assertSame('vendor.health', $transport->request()->parameters['method']);
    }

    /**
     * Selects block receipts by a validated 32-byte hash when requested.
     */
    public function testBlockReceiptsCanBeSelectedByHash(): void
    {
        $transport = new QueueTransport(HttpResponseFactory::json([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [],
        ]));
        $hash = str_repeat('ab', 32);
        $client = $this->client($transport);

        self::assertSame([], $client->blockReceiptsByHash($hash));
        self::assertSame(['0x' . $hash], $transport->request()->parameters['params']);
    }

    /**
     * Converts exact decimal quantities to canonical lower-case hexadecimal.
     */
    public function testQuantityEncodingIsCanonical(): void
    {
        $quantity = Quantity::fromDecimal('340282366920938463463374607431768211455');

        self::assertSame('0xffffffffffffffffffffffffffffffff', $quantity->hex());
        self::assertSame('340282366920938463463374607431768211455', $quantity->decimal());
    }

    /**
     * Rejects JSON-RPC quantities that contain redundant leading zeroes.
     */
    public function testNonCanonicalQuantityIsRejected(): void
    {
        $this->expectException(ValidationException::class);

        Quantity::fromHex('0x01');
    }

    /**
     * Builds an address and topic filter with canonical EVM-compatible values.
     */
    public function testLogFilterSerializesStrictFields(): void
    {
        $account = Address::fromBase58(self::ACCOUNT);
        $topic = str_repeat('ab', 32);
        $filter = new LogFilter(
            Quantity::fromDecimal(16),
            BlockTag::Latest,
            [$account],
            [$topic, null],
        );

        self::assertSame([
            'fromBlock' => '0x10',
            'toBlock' => 'latest',
            'address' => $account->toEvmHex(),
            'topics' => ['0x' . $topic, null],
        ], $filter->toArray());
    }

    /**
     * Rejects more topic positions than the JSON-RPC log protocol permits.
     */
    public function testLogFilterEnforcesTopicPositionLimit(): void
    {
        $topic = str_repeat('ab', 32);
        $this->expectException(ValidationException::class);

        new LogFilter(topics: [$topic, $topic, $topic, $topic, $topic]);
    }

    /**
     * Rejects redundant address filters before issuing a remote request.
     */
    public function testLogFilterRejectsDuplicateAddresses(): void
    {
        $account = Address::fromBase58(self::ACCOUNT);
        $this->expectException(ValidationException::class);

        new LogFilter(addresses: [$account, $account]);
    }

    /**
     * Creates a client whose JSON-RPC role is independent from native HTTP nodes.
     */
    private function client(TransportInterface $transport): JsonRpcClient
    {
        $configuration = NodeConfiguration::custom(
            'https://native.example',
            jsonRpcUri: 'https://rpc.example',
        );

        return new JsonRpcClient(new ApiClient($configuration, $transport));
    }
}
