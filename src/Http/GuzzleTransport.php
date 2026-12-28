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

namespace IEXBase\TronAPI\Http;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use IEXBase\TronAPI\Enum\HttpMethod;
use IEXBase\TronAPI\Exception\TransportException;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Sends TRON HTTP requests through Guzzle with correct GET and POST semantics.
 */
final readonly class GuzzleTransport implements TransportInterface
{
    /**
     * Creates a transport with an injectable client for framework integration.
     */
    public function __construct(private ClientInterface $client = new Client())
    {
    }

    /**
     * Sends a request without allowing Guzzle to hide non-2xx response bodies.
     */
    public function send(HttpRequest $request): HttpResponse
    {
        if ($request->maximumResponseBytes < 1) {
            throw new TransportException('The maximum TRON response size must be positive.', retryable: false);
        }

        $options = [
            'allow_redirects' => false,
            'connect_timeout' => $request->connectTimeoutSeconds,
            'headers' => $request->headers,
            'http_errors' => false,
            'timeout' => $request->requestTimeoutSeconds,
            ...self::responseOptions(ClientInterface::MAJOR_VERSION, $request->maximumResponseBytes),
        ];

        if ($request->method === HttpMethod::Get) {
            $options['query'] = $request->parameters;
        } else {
            try {
                $options['body'] = json_encode(
                    $request->parameters,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                );
            } catch (JsonException $exception) {
                throw new TransportException(
                    'The TRON request parameters could not be encoded as JSON.',
                    previous: $exception,
                    retryable: false,
                );
            }
        }

        try {
            $response = $this->client->request($request->method->value, $request->uri, $options);
        } catch (GuzzleException $exception) {
            throw new TransportException('The TRON endpoint request failed: ' . $exception->getMessage(), 0, $exception);
        }

        return new HttpResponse(
            $response->getStatusCode(),
            $response->getHeaders(),
            $this->readBody($response, $request->maximumResponseBytes),
        );
    }

    /**
     * Guzzle 7 streams through PHP's HTTP wrapper, which hides a missing terminal
     * chunk. Let its cURL handler validate framing and cap each write to the sink.
     * Guzzle 8 validates framing directly while streaming.
     *
     * @return array{stream: bool, sink?: FnStream}
     */
    private static function responseOptions(int $guzzleMajor, int $maximumBytes): array
    {
        if ($guzzleMajor >= 8) {
            return ['stream' => true];
        }

        $sink = Utils::streamFor();
        return [
            'stream' => false,
            'sink' => FnStream::decorate($sink, [
                'write' => static function (string $chunk) use ($sink, $maximumBytes): int {
                    if (strlen($chunk) > $maximumBytes - $sink->tell()) {
                        throw self::sizeLimitExceeded($maximumBytes);
                    }

                    return $sink->write($chunk);
                },
            ]),
        ];
    }

    /**
     * The same response cannot fit on another attempt with the same configured limit.
     */
    private static function sizeLimitExceeded(int $maximumBytes): TransportException
    {
        return new TransportException(sprintf(
            'The TRON response exceeded the configured limit of %d bytes.',
            $maximumBytes,
        ), retryable: false);
    }

    /**
     * Reads a streamed response without allowing an endpoint to exhaust process memory.
     */
    private function readBody(ResponseInterface $response, int $maximumBytes): string
    {
        $contents = '';
        try {
            $body = $response->getBody();
            if ($body->isSeekable() && $body->tell() !== 0) {
                $body->rewind();
            }
            $atEnd = $body->eof();
            while (!$atEnd) {
                $remaining = $maximumBytes - strlen($contents);
                $readLength = $remaining >= 8_192 ? 8_192 : $remaining + 1;
                $chunk = $body->read($readLength);
                // Reading the terminating HTTP chunk can set EOF without returning any bytes.
                $atEnd = $body->eof();

                if ($chunk === '' && !$atEnd) {
                    throw new TransportException('The TRON response stream stopped before reaching end-of-file.');
                }
                if (strlen($chunk) > $remaining) {
                    throw self::sizeLimitExceeded($maximumBytes);
                }
                $contents .= $chunk;
            }
        } catch (TransportException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new TransportException('The TRON response body could not be read.', 0, $exception);
        }

        // PHP streams can report ordinary EOF after a premature close. Guzzle removes
        // the original Content-Length when it decompresses a response.
        $length = trim($response->getHeaderLine('Content-Length'));
        if ($response->getStatusCode() >= 200
            && !in_array($response->getStatusCode(), [204, 304], true)
            && !$response->hasHeader('Transfer-Encoding')
            && ctype_digit($length)
            && strlen($contents) !== (int) $length
        ) {
            throw new TransportException('The TRON response body length does not match Content-Length.');
        }

        return $contents;
    }
}
