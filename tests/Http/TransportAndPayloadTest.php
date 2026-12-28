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

use ArrayObject;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use IEXBase\TronAPI\Api\ApiClient;
use IEXBase\TronAPI\Api\ApiRequest;
use IEXBase\TronAPI\Api\ApiResponse;
use IEXBase\TronAPI\Api\DataDecoder;
use IEXBase\TronAPI\Configuration\NodeConfiguration;
use IEXBase\TronAPI\Enum\HttpMethod;
use IEXBase\TronAPI\Enum\NodeRole;
use IEXBase\TronAPI\Exception\NodeException;
use IEXBase\TronAPI\Exception\ResponseDecodingException;
use IEXBase\TronAPI\Exception\TransportException;
use IEXBase\TronAPI\Exception\ValidationException;
use IEXBase\TronAPI\Http\GuzzleTransport;
use IEXBase\TronAPI\Http\HttpRequest;
use IEXBase\TronAPI\Http\HttpResponse;
use IEXBase\TronAPI\Tests\Support\QueueTransport;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Verifies transport semantics and strict decoding of untrusted endpoint data.
 */
#[CoversClass(GuzzleTransport::class)]
#[CoversClass(HttpRequest::class)]
#[CoversClass(HttpResponse::class)]
#[CoversClass(ApiRequest::class)]
#[CoversClass(ApiResponse::class)]
#[CoversClass(DataDecoder::class)]
final class TransportAndPayloadTest extends TestCase
{
    /**
     * Sends GET parameters as a query and POST parameters as a JSON document.
     */
    public function testGuzzleTransportPreservesHttpSemantics(): void
    {
        $history = $this->requestHistory();
        $mock = new MockHandler([
            new Response(200, ['X-Node' => ['full', 'primary']], '{"ok":true}'),
            new Response(201, [], '{"created":true}'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::tap(
            static function (RequestInterface $request, array $options) use ($history): void {
                $history->append([
                    'request' => $request,
                    'response' => null,
                    'error' => null,
                    'options' => $options,
                ]);
            },
        ));
        $transport = new GuzzleTransport(new Client(['handler' => $stack]));

        $getResponse = $transport->send(new HttpRequest(
            HttpMethod::Get,
            'https://node.example/wallet/getnodeinfo',
            ['Accept' => 'application/json'],
            ['visible' => true],
            1.0,
            2.0,
            1_048_576,
        ));
        $postResponse = $transport->send(new HttpRequest(
            HttpMethod::Post,
            'https://node.example/wallet/getaccount',
            ['Content-Type' => 'application/json'],
            ['address' => 'TAddress', 'url' => 'https://example.com', 'memo' => 'TRON ✓'],
            1.0,
            2.0,
            1_048_576,
        ));

        self::assertSame(200, $getResponse->statusCode);
        self::assertSame('full, primary', $getResponse->headerLine('x-node'));
        self::assertSame(201, $postResponse->statusCode);
        self::assertCount(2, $history);
        $getRequest = $this->historyRequest($history, 0);
        $postRequest = $this->historyRequest($history, 1);
        self::assertSame('visible=1', $getRequest->getUri()->getQuery());
        self::assertSame('', (string) $getRequest->getBody());
        self::assertSame(
            '{"address":"TAddress","url":"https://example.com","memo":"TRON ✓"}',
            (string) $postRequest->getBody(),
        );
        self::assertFalse($this->historyOptions($history, 1)['allow_redirects'] ?? true);
    }

    /**
     * Returns a request captured by the Guzzle history middleware.
     *
     * @param ArrayObject<int, array{request: RequestInterface, response: null, error: null, options: array<array-key, mixed>}> $history
     */
    private function historyRequest(ArrayObject $history, int $index): RequestInterface
    {
        if (!$history->offsetExists($index)) {
            self::fail(sprintf('History entry %d does not contain a PSR-7 request.', $index));
        }

        $entry = $history->offsetGet($index);
        if ($entry === null) {
            self::fail(sprintf('History entry %d is unexpectedly empty.', $index));
        }

        return $entry['request'];
    }

    /**
     * Returns the transport options captured for one Guzzle request.
     *
     * @param ArrayObject<int, array{request: RequestInterface, response: null, error: null, options: array<array-key, mixed>}> $history
     * @return array<array-key, mixed>
     */
    private function historyOptions(ArrayObject $history, int $index): array
    {
        if (!$history->offsetExists($index)) {
            self::fail(sprintf('History entry %d does not contain Guzzle options.', $index));
        }

        $entry = $history->offsetGet($index);
        if ($entry === null) {
            self::fail(sprintf('History entry %d is unexpectedly empty.', $index));
        }

        return $entry['options'];
    }

    /**
     * Creates a countable, precisely typed request history container.
     *
     * @return ArrayObject<int, array{request: RequestInterface, response: null, error: null, options: array<array-key, mixed>}>
     */
    private function requestHistory(): ArrayObject
    {
        return new ArrayObject();
    }

    /**
     * Converts a Guzzle connection failure into the package transport exception.
     */
    public function testGuzzleFailureDoesNotLeakVendorException(): void
    {
        $request = new Request('GET', 'https://node.example');
        $transport = new GuzzleTransport(new Client([
            'handler' => HandlerStack::create(new MockHandler([
                new ConnectException('offline', $request),
            ])),
        ]));
        $this->expectException(TransportException::class);

        $transport->send(new HttpRequest(
            HttpMethod::Get,
            'https://node.example/wallet/getnodeinfo',
            [],
            [],
            1.0,
            2.0,
            1_048_576,
        ));
    }

    /**
     * Stops reading a streamed response immediately after its configured size limit.
     */
    public function testGuzzleTransportRejectsOversizedResponse(): void
    {
        $transport = new GuzzleTransport(new Client([
            'handler' => HandlerStack::create(new MockHandler([
                new Response(200, [], '12345'),
            ])),
        ]));
        $this->expectException(TransportException::class);

        $transport->send(new HttpRequest(
            HttpMethod::Get,
            'https://node.example/wallet/getnodeinfo',
            [],
            [],
            1.0,
            2.0,
            4,
        ));
    }

    /**
     * Guzzle 8 can report EOF only after reading the empty chunk that ends the response.
     */
    public function testGuzzleTransportAcceptsFinalEmptyReadAtResponseLimit(): void
    {
        $expected = '{"balance":1}';
        $response = $this->sendChunkedResponse(strlen($expected), '{"balance":', '1}', '');

        self::assertSame($expected, $response->body);
    }

    /**
     * A response may contain just the terminating chunk without any payload bytes.
     */
    public function testGuzzleTransportAcceptsEmptyChunkedBody(): void
    {
        self::assertSame('', $this->sendChunkedResponse(1024, '')->body);
    }

    /**
     * Exercises the installed Guzzle and PSR-7 stream implementations over HTTP/1.1.
     * The local server terminates the stream separately at the exact byte limit.
     */
    public function testRealChunkedHttpResponseAtTheByteLimit(): void
    {
        $expected = '{"data":"' . str_repeat('a', 8_192) . str_repeat('b', 8_192) . '"}';
        $response = $this->readLoopbackResponse(strlen($expected));
        self::assertSame(200, $response->statusCode);
        self::assertSame($expected, $response->body);
    }

    /**
     * A valid JSON payload is still incomplete when the terminal HTTP chunk never arrives.
     */
    public function testRealChunkedHttpResponseRequiresTheTerminalChunk(): void
    {
        $this->expectException(TransportException::class);
        $this->readLoopbackResponse(32_768, truncated: true);
    }

    /**
     * Both supported transports must stop an oversized HTTP response without retrying it.
     */
    public function testRealOversizedResponseIsNotRetryable(): void
    {
        try {
            $this->readLoopbackResponse(16_393);
            self::fail('The response exceeded the configured limit.');
        } catch (TransportException $exception) {
            self::assertFalse($exception->retryable);
            self::assertStringContainsString('configured limit', $exception->getMessage());
        }
    }

    /**
     * Starts an isolated one-request server and joins it on both success and failure.
     */
    private function readLoopbackResponse(int $limit, bool $truncated = false): HttpResponse
    {
        $server = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Support/serve-chunked.php', $truncated ? 'truncated' : 'complete'],
            [1 => ['pipe', 'w'], 2 => STDERR],
            $pipes,
        );
        if (!is_resource($server)) {
            self::fail('Could not start the local HTTP test server.');
        }

        try {
            stream_set_timeout($pipes[1], 5);
            $address = trim((string) fgets($pipes[1]));
            self::assertMatchesRegularExpression('/^127\.0\.0\.1:[0-9]+$/D', $address);
            $request = new HttpRequest(HttpMethod::Get, 'http://' . $address . '/', [], [], 2.0, 5.0, $limit);

            return (new GuzzleTransport(new Client(['proxy' => ''])))->send($request);
        } finally {
            fclose($pipes[1]);
            self::assertSame(0, proc_close($server));
        }
    }

    /**
     * A connection can close after a valid JSON value but before the declared end of the message.
     */
    public function testShortResponseWithValidJsonIsATransportFailure(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Content-Length');

        $this->sendStream(Utils::streamFor('{}'), 128, ['Content-Length' => '3']);
    }

    /**
     * Content-Length counts bytes and can be equal to the inclusive transport limit.
     */
    public function testFixedLengthResponseAtTheByteLimit(): void
    {
        $json = '{"text":"€"}';
        $size = strlen($json);
        $response = $this->sendStream(Utils::streamFor($json), $size, ['content-length' => (string) $size]);

        self::assertSame($json, $response->body);
    }

    /**
     * An empty read before EOF must not silently truncate a partially received response.
     */
    public function testGuzzleTransportRejectsStalledResponseStream(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('The TRON response stream stopped before reaching end-of-file.');

        $this->sendChunkedResponse(1024, '{"balance":', '', '1}');
    }

    /**
     * Initial EOF queries can fail before the first body read.
     */
    public function testStreamInitializationFailureIsATransportException(): void
    {
        $body = FnStream::decorate(Utils::streamFor(''), [
            'eof' => static fn (): bool => throw new LogicException('Stream closed'),
        ]);
        $this->expectException(TransportException::class);
        $this->sendStream($body, 1024);
    }

    /**
     * Simulates a PSR-7 body that reaches EOF only once the last read has been consumed.
     */
    private function sendChunkedResponse(int $maximumBytes, string ...$chunks): HttpResponse
    {
        $body = FnStream::decorate(Utils::streamFor(''), [
            'eof' => static function () use (&$chunks): bool {
                return $chunks === [];
            },
            'read' => static function (int $length) use (&$chunks): string {
                $chunk = array_shift($chunks) ?? throw new LogicException('Unexpected read past EOF.');
                self::assertLessThanOrEqual($length, strlen($chunk));

                return $chunk;
            },
        ]);

        return $this->sendStream($body, $maximumBytes);
    }

    /**
     * Executes the actual Guzzle adapter with a deterministic response stream.
     *
     * @param array<string, string> $headers Response headers after Guzzle has processed the stream.
     */
    private function sendStream(
        StreamInterface $body,
        int $maximumBytes,
        array $headers = ['Transfer-Encoding' => 'chunked'],
    ): HttpResponse {
        $transport = new GuzzleTransport(new Client([
            'handler' => HandlerStack::create(new MockHandler([
                new Response(200, $headers, $body),
            ])),
        ]));

        return $transport->send(new HttpRequest(
            HttpMethod::Post,
            'https://node.example/wallet/getaccount',
            [],
            [],
            1.0,
            2.0,
            $maximumBytes,
        ));
    }

    /**
     * Rejects malformed response status and header values from custom transports.
     */
    public function testHttpResponseRejectsMalformedTransportMetadata(): void
    {
        foreach ([
            static fn (): HttpResponse => new HttpResponse(99, [], ''),
            static fn (): HttpResponse => new HttpResponse(200, ['X-Test' => [123]], ''),
            static fn (): HttpResponse => new HttpResponse(200, ['Bad Header' => ['value']], ''),
        ] as $response) {
            try {
                $response();
                self::fail('Malformed transport response metadata was accepted.');
            } catch (TransportException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * Coalesces duplicate response header names without case-sensitive data loss.
     */
    public function testHttpResponseCombinesHeaderNamesCaseInsensitively(): void
    {
        $response = new HttpResponse(200, [
            'X-Node' => ['primary'],
            'x-node' => ['secondary'],
        ], '');

        self::assertSame('primary, secondary', $response->headerLine('X-NODE'));
        self::assertSame(['x-node' => ['primary', 'secondary']], $response->headers());
    }

    /**
     * Enforces the configured body limit even when a replacement transport ignores it.
     */
    public function testApiClientRejectsOversizedCustomTransportResponse(): void
    {
        $transport = new QueueTransport(
            new HttpResponse(200, [], '12345'),
        );
        $client = new ApiClient(
            NodeConfiguration::custom(
                'https://node.example',
                maximumResponseBytes: 4,
            ),
            $transport,
        );
        try {
            $client->request(new ApiRequest(
                NodeRole::FullNode,
                HttpMethod::Get,
                '/wallet/getnodeinfo',
            ));
            self::fail('An oversized custom-transport response must be rejected.');
        } catch (TransportException $exception) {
            self::assertFalse($exception->retryable);
            self::assertCount(1, $transport->requests());
        }
    }

    /**
     * Rejects unsafe relative paths before they can reach a configured node.
     */
    public function testApiRequestRejectsPathTraversal(): void
    {
        foreach ([
            '/wallet/../admin',
            '/wallet/%2e%2e/admin',
            '/wallet/getnodeinfo?api_key=secret',
            '/wallet/getnodeinfo#fragment',
            '/wallet\\getnodeinfo',
        ] as $path) {
            try {
                new ApiRequest(NodeRole::FullNode, HttpMethod::Post, $path);
                self::fail(sprintf('The unsafe API path `%s` was accepted.', $path));
            } catch (ValidationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * Reads nested response values and decodes a node rejection message.
     */
    public function testApiResponseProvidesTypedEnvelopeBehavior(): void
    {
        $accepted = new ApiResponse(['outer' => ['value' => 7]], 200, ['x-test' => ['yes']]);

        self::assertSame(7, $accepted->value('outer', 'value'));
        self::assertNull($accepted->value('missing'));
        self::assertSame(['x-test' => ['yes']], $accepted->headers());
        self::assertSame($accepted, $accepted->requireAccepted());

        try {
            (new ApiResponse([
                'result' => ['result' => false, 'code' => 'SIGERROR', 'message' => bin2hex('bad signature')],
            ], 200, []))->requireAccepted();
            self::fail('A rejected node envelope must throw.');
        } catch (NodeException $exception) {
            self::assertSame('bad signature', $exception->getMessage());
            self::assertSame('SIGERROR', $exception->nodeCode);
        }
    }

    /**
     * Accepts exact scalar shapes and rejects list/object ambiguity.
     */
    public function testDataDecoderRequiresExactJsonShapes(): void
    {
        self::assertSame(['name' => 'TRON'], DataDecoder::object(['name' => 'TRON'], 'item'));
        self::assertSame([['id' => 1]], DataDecoder::objectList([['id' => 1]], 'items'));
        self::assertSame('-5', DataDecoder::signedDecimal('-5', 'value'));
        self::assertSame(5, DataDecoder::integer('5', 'value'));

        $this->expectException(ResponseDecodingException::class);
        DataDecoder::object(['list-item'], 'object');
    }
}
