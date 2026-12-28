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

namespace IEXBase\TronAPI\Tests\Http;

use IEXBase\TronAPI\Api\ApiClient;
use IEXBase\TronAPI\Api\Endpoint;
use IEXBase\TronAPI\Configuration\NodeConfiguration;
use IEXBase\TronAPI\Configuration\RetryPolicy;
use IEXBase\TronAPI\Enum\HttpMethod;
use IEXBase\TronAPI\Enum\Network;
use IEXBase\TronAPI\Enum\NodeRole;
use IEXBase\TronAPI\Exception\ConfigurationException;
use IEXBase\TronAPI\Exception\HttpException;
use IEXBase\TronAPI\Exception\NodeException;
use IEXBase\TronAPI\Exception\RateLimitException;
use IEXBase\TronAPI\Exception\ResponseDecodingException;
use IEXBase\TronAPI\Http\HttpResponse;
use IEXBase\TronAPI\Tests\Support\HttpResponseFactory;
use IEXBase\TronAPI\Tests\Support\QueueTransport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Verifies node topology, routing, headers, retries, and response errors.
 */
#[CoversClass(NodeConfiguration::class)]
#[CoversClass(RetryPolicy::class)]
#[CoversClass(ApiClient::class)]
#[CoversClass(Endpoint::class)]
final class ConfigurationHttpTest extends TestCase
{
    /**
     * A provider may express the next permitted request as an HTTP date.
     */
    public function testRetryAfterHttpDateIsHonored(): void
    {
        $date = gmdate('D, d M Y H:i:s', time() + 60) . ' GMT';
        $transport = new QueueTransport(HttpResponseFactory::json(['error' => 'quota'], 429, ['Retry-After' => [$date]]));
        $client = new ApiClient(NodeConfiguration::custom(
            'https://node.example',
            retryPolicy: new RetryPolicy(2, 0, 0, 0),
        ), $transport);
        try {
            $client->request(Endpoint::GetPendingTransactionCount->request());
            self::fail('An explicit server delay must be honored.');
        } catch (RateLimitException $exception) {
            self::assertGreaterThan(0, $exception->retryAfterSeconds);
            self::assertCount(1, $transport->requests());
        }
    }

    /**
     * A maintenance window longer than the configured delay must stop an otherwise retryable read.
     */
    public function testServiceUnavailableRespectsRetryAfter(): void
    {
        $transport = new QueueTransport(
            new HttpResponse(503, ['Retry-After' => ['30']], 'maintenance'),
            HttpResponseFactory::json(['count' => 2]),
        );
        $client = new ApiClient(NodeConfiguration::custom(
            'https://node.example',
            retryPolicy: new RetryPolicy(2, 0, 0, 0),
        ), $transport);

        try {
            $client->request(Endpoint::GetPendingTransactionCount->request());
            self::fail('The server delay exceeds the retry budget.');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->statusCode);
            self::assertSame('maintenance', $exception->responseBody);
            self::assertSame(30, $exception->retryAfterSeconds);
            self::assertCount(1, $transport->requests());
        }
    }

    /**
     * Native nodes can signal throttling inside a successful HTTP envelope.
     */
    public function testEmbeddedRateLimitHonorsTheHeaderBeforeTheMessage(): void
    {
        $transport = new QueueTransport(
            HttpResponseFactory::json(['Error' => 'Rate limit, retry in 0s'], 200, ['retry-after' => ['7']]),
            HttpResponseFactory::json(['count' => 2]),
        );
        $client = new ApiClient(NodeConfiguration::custom(
            'https://node.example',
            retryPolicy: new RetryPolicy(2, 0, 0, 0),
        ), $transport);

        try {
            $client->request(Endpoint::GetPendingTransactionCount->request());
            self::fail('The explicit header must take precedence over a message hint.');
        } catch (RateLimitException $exception) {
            self::assertSame(7, $exception->retryAfterSeconds);
            self::assertCount(1, $transport->requests());
        }
    }

    /**
     * A zero delay still permits an immediate retry of a read.
     */
    public function testServiceUnavailableWithZeroDelayCanRecover(): void
    {
        $transport = new QueueTransport(
            new HttpResponse(503, ['Retry-After' => ['0']], ''),
            HttpResponseFactory::json(['count' => 2]),
        );
        $client = new ApiClient(NodeConfiguration::custom(
            'https://node.example',
            retryPolicy: new RetryPolicy(2, 0, 0, 0),
        ), $transport);

        self::assertSame(2, $client->request(Endpoint::GetPendingTransactionCount->request())->value('count'));
        self::assertCount(2, $transport->requests());
    }

    /**
     * Keeps a routing-sensitive trailing slash on a complete JSON-RPC endpoint.
     */
    public function testCustomRpcUriIsUsedVerbatim(): void
    {
        $configuration = NodeConfiguration::custom('https://node.example/', jsonRpcUri: 'https://rpc.example/v1/');
        self::assertSame('https://rpc.example/v1/', $configuration->requestUri(NodeRole::JsonRpc, '/jsonrpc'));
        self::assertSame('https://node.example/wallet/getaccount', $configuration->requestUri(NodeRole::FullNode, '/wallet/getaccount'));
    }

    /**
     * Preserves integers too large for PHP even inside fields unknown to the SDK.
     */
    public function testOversizedJsonIntegerIsDecodedAsDecimalText(): void
    {
        $transport = new QueueTransport(new HttpResponse(200, [], '{"custom":18446744073709551615}'));
        $client = new ApiClient(NodeConfiguration::custom('https://node.example'), $transport);
        $response = $client->request(Endpoint::GetPendingTransactionCount->request());

        self::assertSame('18446744073709551615', $response->value('custom'));
    }

    /**
     * A blank HTTP 200 body cannot stand in for the empty JSON object of an unknown account.
     */
    public function testBlankJsonResponseIsRejected(): void
    {
        $transport = new QueueTransport(new HttpResponse(200, [], " \n"));
        $client = new ApiClient(NodeConfiguration::custom('https://node.example'), $transport);
        $this->expectException(ResponseDecodingException::class);

        $client->request(Endpoint::GetAccount->request());
    }

    /**
     * Reports a permanent request error once even if the message contains "exceeded".
     */
    public function testRequestRangeErrorIsNotRetried(): void
    {
        $transport = new QueueTransport(HttpResponseFactory::json(['Error' => 'Block range exceeded maximum size']));
        $client = new ApiClient(NodeConfiguration::custom(
            'https://node.example',
            retryPolicy: new RetryPolicy(2, 0, 0, 0),
        ), $transport);
        $this->expectException(NodeException::class);

        $client->request(Endpoint::GetPendingTransactionCount->request());
    }

    /**
     * Returns control when the server requires a longer delay than the caller allows.
     */
    public function testRetryAfterBeyondTheDelayBudgetDoesNotRetryEarly(): void
    {
        $transport = new QueueTransport(HttpResponseFactory::json(['error' => 'quota'], 429, ['Retry-After' => ['60']]));
        $client = new ApiClient(NodeConfiguration::custom(
            'https://node.example',
            retryPolicy: new RetryPolicy(2, 0, 0, 0),
        ), $transport);
        $this->expectException(RateLimitException::class);

        $client->request(Endpoint::GetPendingTransactionCount->request());
    }

    /**
     * Routes each API role to an independently configured base URI.
     */
    public function testCustomTopologyRoutesRolesIndependently(): void
    {
        $configuration = NodeConfiguration::custom(
            'http://full-node:8090',
            'http://solidity-node:8091',
            'https://indexer.example',
            'http://json-rpc:8545',
        );

        self::assertSame('http://full-node:8090', $configuration->baseUri(NodeRole::FullNode));
        self::assertSame('http://solidity-node:8091', $configuration->baseUri(NodeRole::SolidityNode));
        self::assertSame('https://indexer.example', $configuration->baseUri(NodeRole::Indexer));
        self::assertSame('http://json-rpc:8545', $configuration->baseUri(NodeRole::JsonRpc));
        self::assertSame(
            'http://json-rpc:8545',
            $configuration->requestUri(NodeRole::JsonRpc, Endpoint::JsonRpc->value),
        );
    }

    /**
     * Rejects absent optional providers instead of silently choosing a vendor or port.
     */
    public function testCustomTopologyDoesNotAssumeOptionalProviders(): void
    {
        $configuration = NodeConfiguration::custom('http://localhost:8090');

        self::assertFalse($configuration->hasEndpoint(NodeRole::Indexer));
        self::assertFalse($configuration->hasEndpoint(NodeRole::JsonRpc));

        foreach ([NodeRole::Indexer, NodeRole::JsonRpc] as $role) {
            try {
                $configuration->baseUri($role);
                self::fail(sprintf('An absent %s provider was silently resolved.', $role->value));
            } catch (ConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * Keeps the hosted JSON-RPC path in public profiles without imposing it on custom nodes.
     */
    public function testPublicJsonRpcUsesTheTronGridGatewayEndpoint(): void
    {
        $configuration = NodeConfiguration::forNetwork(Network::Shasta);

        self::assertSame(
            'https://api.shasta.trongrid.io/jsonrpc',
            $configuration->requestUri(NodeRole::JsonRpc, Endpoint::JsonRpc->value),
        );
    }

    /**
     * Redacts provider authentication material in debugger output.
     */
    public function testAuthenticationHeadersAreRedacted(): void
    {
        $configuration = NodeConfiguration::custom(
            'https://node.example',
            authenticationHeadersByRole: [
                NodeRole::Indexer->value => ['Authorization' => 'Bearer secret-value'],
            ],
        );
        $debug = print_r($configuration, true);

        self::assertStringContainsString('[REDACTED]', $debug);
        self::assertStringNotContainsString('secret-value', $debug);
        self::assertArrayNotHasKey('Authorization', $configuration->requestHeaders(NodeRole::FullNode));
        self::assertSame(
            'Bearer secret-value',
            $configuration->requestHeaders(NodeRole::Indexer)['Authorization'],
        );
    }

    /**
     * Rejects credentials, queries, and fragments in every configured node URI.
     */
    public function testNodeUrisRejectAuthorityAndRequestComponents(): void
    {
        foreach ([
            'https://user@node.example',
            'https://user:password@node.example',
            'https://node.example?api_key=secret',
            'https://node.example#fragment',
        ] as $uri) {
            try {
                NodeConfiguration::custom($uri);
                self::fail(sprintf('The unsafe node URI `%s` was accepted.', $uri));
            } catch (ConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * Rejects authentication maps that are not assigned to a known node role.
     */
    public function testAuthenticationHeadersRequireAKnownNodeRole(): void
    {
        $this->expectException(ConfigurationException::class);

        NodeConfiguration::custom(
            'https://node.example',
            authenticationHeadersByRole: ['unknown' => ['Authorization' => 'Bearer secret-value']],
        );
    }

    /**
     * Prevents a credential from being assigned to global headers shared by every node role.
     */
    public function testDefaultHeadersRejectCredentialNames(): void
    {
        $this->expectException(ConfigurationException::class);

        NodeConfiguration::custom(
            'https://node.example',
            defaultHeaders: ['Authorization' => 'Bearer secret-value'],
        );
    }

    /**
     * Rejects non-finite timeouts and non-positive response limits before transport creation.
     */
    public function testTransportLimitsMustBeFiniteAndPositive(): void
    {
        $invalidConfigurations = [
            static fn (): NodeConfiguration => NodeConfiguration::custom(
                'https://node.example',
                connectTimeoutSeconds: NAN,
            ),
            static fn (): NodeConfiguration => NodeConfiguration::custom(
                'https://node.example',
                requestTimeoutSeconds: INF,
            ),
            static fn (): NodeConfiguration => NodeConfiguration::custom(
                'https://node.example',
                maximumResponseBytes: 0,
            ),
        ];

        foreach ($invalidConfigurations as $configuration) {
            try {
                $configuration();
                self::fail('An invalid HTTP transport limit was accepted.');
            } catch (ConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * Sends pending-list requests through GET with no JSON array body.
     */
    public function testEndpointUsesDocumentedGetSemantics(): void
    {
        $transport = new QueueTransport(HttpResponseFactory::json(['txId' => []]));
        $client = new ApiClient(NodeConfiguration::forNetwork(Network::Mainnet), $transport);

        $client->request(Endpoint::GetPendingTransactions->request());

        self::assertSame(HttpMethod::Get, $transport->request()->method);
        self::assertSame([], $transport->request()->parameters);
        self::assertSame('https://api.trongrid.io/wallet/gettransactionlistfrompending', $transport->request()->uri);
    }

    /**
     * Exposes self-hosted java-tron network aliases and monitor routes as GET requests.
     */
    public function testSelfHostedNodeDiagnosticsUseRegisteredRoutes(): void
    {
        self::assertSame('/net/listnodes', Endpoint::ListNodesNetworkAlias->request()->path);
        self::assertSame('/monitor/getnodeinfo', Endpoint::GetMonitorNodeInfo->request()->path);
        self::assertSame('/monitor/getstatsinfo', Endpoint::GetMonitorStatistics->request()->path);
        self::assertSame(HttpMethod::Get, Endpoint::ListNodes->httpMethod());
        self::assertSame(HttpMethod::Get, Endpoint::GetMonitorStatistics->httpMethod());
        self::assertSame(NodeRole::FullNode, Endpoint::GetMonitorStatistics->nodeRole());
    }

    /**
     * Matches every GET route currently declared by the official TRON HTTP reference.
     */
    public function testDocumentedNativeReadRoutesUseGet(): void
    {
        foreach ([
            Endpoint::GetChainParameters,
            Endpoint::GetEnergyPrices,
            Endpoint::GetBandwidthPrices,
            Endpoint::GetBurnedTrx,
            Endpoint::ListAssets,
            Endpoint::ListWitnesses,
            Endpoint::ListWitnessesPaginated,
            Endpoint::GetNextMaintenanceTime,
            Endpoint::GetConfirmedLatestBlock,
            Endpoint::GetConfirmedBurnedTrx,
            Endpoint::ListConfirmedAssets,
            Endpoint::ListConfirmedWitnesses,
            Endpoint::ListConfirmedWitnessesPaginated,
        ] as $endpoint) {
            self::assertSame(HttpMethod::Get, $endpoint->httpMethod(), $endpoint->value);
        }
    }

    /**
     * Keeps all current TronGrid v1 paths available through the low-level catalog.
     */
    public function testCurrentIndexerRoutesAreRegistered(): void
    {
        self::assertSame('/v1/assets/{name}/list', Endpoint::GetIndexedAssetsByName->value);
        self::assertSame(
            '/v1/contracts/{contractAddress}/internal-transactions',
            Endpoint::GetIndexedContractInternalTransactions->value,
        );
        self::assertSame(
            '/v1/contracts/{contractAddress}/transactions',
            Endpoint::GetIndexedContractTransactions->value,
        );
    }

    /**
     * Prevents broadcasts and stateful JSON-RPC methods from hidden retries.
     */
    public function testBroadcastEndpointsAreNotRetryableByDefault(): void
    {
        self::assertFalse(Endpoint::BroadcastTransaction->request()->retryable);
        self::assertFalse(Endpoint::BroadcastHex->request()->retryable);
        self::assertFalse(Endpoint::JsonRpc->request()->retryable);
        self::assertTrue(Endpoint::GetNodeInfo->request()->retryable);
    }

    /**
     * Retries a transient server error using a deterministic zero-delay policy.
     */
    public function testTransientHttpFailureIsRetried(): void
    {
        $transport = new QueueTransport(
            HttpResponseFactory::json(['error' => 'temporary'], 500),
            HttpResponseFactory::json(['pendingSize' => 3]),
        );
        $configuration = NodeConfiguration::custom(
            'https://node.example',
            retryPolicy: new RetryPolicy(2, 0, 0, 0),
        );
        $client = new ApiClient($configuration, $transport);

        self::assertSame(3, $client->request(Endpoint::GetPendingTransactionCount->request())->value('pendingSize'));
        self::assertCount(2, $transport->requests());
    }

    /**
     * Treats an authentication-related HTTP 403 as a non-retryable HTTP failure.
     */
    public function testForbiddenAuthenticationFailureIsNotClassifiedAsRateLimit(): void
    {
        $this->assertForbiddenResponseIsNotRetried('invalid API key');
    }

    /**
     * Does not mistake ordinary words containing `rate` for a provider rate limit.
     */
    public function testForbiddenMessageUsesCompleteRateLimitTerms(): void
    {
        $this->assertForbiddenResponseIsNotRetried('corporate access policy denied');
    }

    /**
     * Verifies that one ordinary HTTP 403 response keeps its HTTP classification.
     */
    private function assertForbiddenResponseIsNotRetried(string $message): void
    {
        $transport = new QueueTransport(
            HttpResponseFactory::json(['error' => $message], 403),
            HttpResponseFactory::json(['pendingSize' => 3]),
        );
        $client = new ApiClient(NodeConfiguration::custom(
            'https://node.example',
            retryPolicy: new RetryPolicy(2, 0, 0, 0),
        ), $transport);

        try {
            $client->request(Endpoint::GetPendingTransactionCount->request());
            self::fail('An authorization failure must not be treated as a rate limit.');
        } catch (HttpException $exception) {
            self::assertSame(403, $exception->statusCode);
            self::assertCount(1, $transport->requests());
        }
    }

    /**
     * Retries an HTTP 403 only when the provider explicitly identifies throttling.
     */
    public function testForbiddenRateLimitResponseUsesBoundedRetry(): void
    {
        $transport = new QueueTransport(
            HttpResponseFactory::json(['error' => 'API rate limit exceeded'], 403),
            HttpResponseFactory::json(['pendingSize' => 3]),
        );
        $client = new ApiClient(NodeConfiguration::custom(
            'https://node.example',
            retryPolicy: new RetryPolicy(2, 0, 0, 0),
        ), $transport);

        self::assertSame(
            3,
            $client->request(Endpoint::GetPendingTransactionCount->request())->value('pendingSize'),
        );
        self::assertCount(2, $transport->requests());
    }

    /**
     * Exposes an exhausted HTTP 429 response as a typed rate-limit exception.
     */
    public function testRateLimitResponseUsesTypedException(): void
    {
        $transport = new QueueTransport(HttpResponseFactory::json(
            ['error' => 'too many requests'],
            429,
            ['Retry-After' => ['1']],
        ));
        $client = new ApiClient(NodeConfiguration::custom(
            'https://node.example',
            retryPolicy: new RetryPolicy(1, 0, 0, 0),
        ), $transport);

        try {
            $client->request(Endpoint::GetPendingTransactionCount->request());
            self::fail('An exhausted rate limit must throw.');
        } catch (RateLimitException $exception) {
            self::assertSame(1, $exception->retryAfterSeconds);
        }
    }

    /**
     * Keeps exponential delay and jitter arithmetic inside the native integer range.
     */
    public function testRetryPolicyCannotOverflowAtThePlatformLimit(): void
    {
        $policy = new RetryPolicy(10, PHP_INT_MAX, PHP_INT_MAX, 100);

        self::assertSame(PHP_INT_MAX, $policy->delayMilliseconds(10, PHP_INT_MAX));
    }

    /**
     * Rejects a negative server Retry-After value supplied by custom integrations.
     */
    public function testRetryPolicyRejectsNegativeRetryAfter(): void
    {
        $this->expectException(ConfigurationException::class);

        (new RetryPolicy())->delayMilliseconds(1, -1);
    }

    /**
     * Rejects malformed JSON instead of returning null or an empty object.
     */
    public function testMalformedJsonIsRejected(): void
    {
        $transport = new QueueTransport(new HttpResponse(200, [], '{broken'));
        $client = new ApiClient(NodeConfiguration::forNetwork(Network::Shasta), $transport);
        $this->expectException(ResponseDecodingException::class);

        $client->request(Endpoint::GetPendingTransactionCount->request());
    }

    /**
     * Converts HTTP-200 node Error envelopes into typed exceptions.
     */
    public function testEmbeddedNodeErrorIsRejected(): void
    {
        $transport = new QueueTransport(HttpResponseFactory::json(['Error' => 'invalid request']));
        $client = new ApiClient(NodeConfiguration::forNetwork(Network::Nile), $transport);
        $this->expectException(NodeException::class);

        $client->request(Endpoint::GetPendingTransactionCount->request());
    }
}
