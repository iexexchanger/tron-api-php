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

namespace IEXBase\TronAPI\Api;

use DateTimeImmutable;
use DateTimeZone;
use IEXBase\TronAPI\Configuration\NodeConfiguration;
use IEXBase\TronAPI\Enum\NodeRole;
use IEXBase\TronAPI\Exception\HttpException;
use IEXBase\TronAPI\Exception\NodeException;
use IEXBase\TronAPI\Exception\RateLimitException;
use IEXBase\TronAPI\Exception\ResponseDecodingException;
use IEXBase\TronAPI\Exception\TransportException;
use IEXBase\TronAPI\Http\HttpRequest;
use IEXBase\TronAPI\Http\HttpResponse;
use IEXBase\TronAPI\Http\TransportInterface;
use JsonException;
use stdClass;

/**
 * Routes API requests to the correct node role and applies safe error handling.
 */
final readonly class ApiClient
{
    /** IMF-fixdate requires the literal GMT suffix and a UTC clock. */
    private const string HTTP_DATE_FORMAT = 'D, d M Y H:i:s \G\M\T';

    /**
     * Creates a client from an explicit node topology and HTTP transport.
     */
    public function __construct(
        private NodeConfiguration $configuration,
        private TransportInterface $transport,
    ) {
    }

    /**
     * Sends one request with bounded retries and returns decoded response data.
     */
    public function request(ApiRequest $request): ApiResponse
    {
        $attempt = 0;
        $policy = $this->configuration->retryPolicy;

        while (true) {
            ++$attempt;
            try {
                return $this->sendOnce($request);
            } catch (TransportException|RateLimitException|HttpException $exception) {
                if (!$request->retryable
                    || $attempt >= $policy->maximumAttempts
                    || ($exception instanceof TransportException && !$exception->retryable)
                    || ($exception instanceof HttpException && $exception->statusCode < 500)
                ) {
                    throw $exception;
                }

                $retryAfter = $exception instanceof TransportException ? null : $exception->retryAfterSeconds;
                // Never retry earlier than the server allows just to fit the local delay cap.
                if ($retryAfter !== null && $retryAfter > intdiv($policy->maximumDelayMilliseconds, 1_000)) {
                    throw $exception;
                }
                $delay = $policy->delayMilliseconds($attempt, $retryAfter);
                if ($delay > 0) {
                    self::waitMilliseconds($delay);
                }
            }
        }
    }

    /**
     * Keeps JSON objects distinct from lists until the RPC codec has checked the result shape.
     * The endpoint is single-attempt because reading a stateful filter can consume its changes.
     *
     * @internal
     * @param array{jsonrpc: '2.0', id: int, method: string, params: list<mixed>} $payload
     */
    public function requestJsonRpc(array $payload): stdClass
    {
        $response = $this->sendHttp(Endpoint::JsonRpc->request($payload));
        $decoded = self::decodeJson($response, associative: false);
        if (!$decoded instanceof stdClass) {
            throw new ResponseDecodingException('The JSON-RPC response must be an object.');
        }

        return $decoded;
    }

    /**
     * Validates native error envelopes inside the retry loop.
     */
    private function sendOnce(ApiRequest $request): ApiResponse
    {
        $httpResponse = $this->sendHttp($request);
        $data = self::decodeJson($httpResponse, associative: true);
        if (!is_array($data)) {
            throw new ResponseDecodingException('The TRON endpoint JSON response must be an object or list.');
        }
        if ($request->nodeRole !== NodeRole::JsonRpc) {
            $this->throwForEmbeddedError($data, $httpResponse);
        }

        return new ApiResponse($data, $httpResponse->statusCode, $httpResponse->headers());
    }

    /**
     * Applies the same routing, limits and HTTP status handling to all API protocols.
     */
    private function sendHttp(ApiRequest $request): HttpResponse
    {
        $httpResponse = $this->transport->send(new HttpRequest(
            $request->method,
            $this->configuration->requestUri($request->nodeRole, $request->path),
            $this->configuration->requestHeaders($request->nodeRole),
            $request->parameters,
            $this->configuration->connectTimeoutSeconds,
            $this->configuration->requestTimeoutSeconds,
            $this->configuration->maximumResponseBytes,
        ));
        if (strlen($httpResponse->body) > $this->configuration->maximumResponseBytes) {
            throw new TransportException(sprintf(
                'The TRON response exceeded the configured limit of %d bytes.',
                $this->configuration->maximumResponseBytes,
            ), retryable: false);
        }

        if ($httpResponse->statusCode === 429) {
            $message = self::httpErrorMessage($httpResponse, 'The configured endpoint rate limit was reached.');
            throw self::rateLimit($httpResponse, $message);
        }

        if ($httpResponse->statusCode === 403) {
            $message = self::httpErrorMessage($httpResponse, 'The configured endpoint denied the request.');
            if (self::isRateLimitMessage($message)) {
                throw self::rateLimit($httpResponse, $message);
            }
        }

        if ($httpResponse->statusCode < 200 || $httpResponse->statusCode >= 300) {
            throw new HttpException(
                $httpResponse->statusCode,
                $httpResponse->body,
                self::retryAfterSeconds($httpResponse),
            );
        }

        return $httpResponse;
    }

    /**
     * Preserves integers outside the native range while decoding either API protocol.
     */
    private static function decodeJson(HttpResponse $response, bool $associative): mixed
    {
        if (in_array($response->statusCode, [204, 205], true) && $response->body === '') {
            return [];
        }

        try {
            return json_decode($response->body, $associative, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $exception) {
            throw new ResponseDecodingException('The TRON endpoint returned malformed JSON.', 0, $exception);
        }
    }

    /**
     * Converts HTTP-200 native-node error envelopes to exceptions.
     *
     * @param array<mixed> $data Decoded response data.
     */
    private function throwForEmbeddedError(array $data, HttpResponse $response): void
    {
        $error = $data['Error'] ?? $data['error'] ?? null;
        if ($error === null) {
            return;
        }

        if (is_array($error)) {
            $message = isset($error['message']) && is_scalar($error['message'])
                ? (string) $error['message']
                : json_encode($error, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $code = isset($error['code']) && is_scalar($error['code']) ? (string) $error['code'] : null;
        } else {
            $message = is_scalar($error) ? (string) $error : 'The TRON endpoint returned an unknown error.';
            $code = null;
        }

        $message = is_string($message) ? $message : 'The TRON endpoint returned an unknown error.';
        if (self::isRateLimitMessage($message)) {
            throw self::rateLimit($response, $message);
        }

        throw new NodeException($message, $code);
    }

    /**
     * Honors the same header precedence for HTTP errors and native rate-limit envelopes.
     */
    private static function rateLimit(HttpResponse $response, string $message): RateLimitException
    {
        return new RateLimitException(
            $message,
            self::retryAfterSeconds($response) ?? self::retryAfterFromMessage($message),
        );
    }

    /**
     * Extracts a readable message from a failed HTTP response when possible.
     */
    private static function httpErrorMessage(HttpResponse $response, string $fallback): string
    {
        try {
            $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return $fallback;
        }

        if (!is_array($decoded)) {
            return $fallback;
        }

        $message = $decoded['Error'] ?? $decoded['error'] ?? $decoded['message'] ?? null;
        if (is_array($message)) {
            $message = $message['message'] ?? null;
        }

        return is_scalar($message) ? (string) $message : $fallback;
    }

    /**
     * Converts a Retry-After delay or HTTP date to the remaining number of seconds.
     */
    private static function retryAfterSeconds(HttpResponse $response): ?int
    {
        $value = $response->headerLine('Retry-After');

        if ($value === null || str_contains($value, "\0")) {
            return null;
        }
        $value = trim($value);
        if (ctype_digit($value)) {
            return (int) $value;
        }
        $date = DateTimeImmutable::createFromFormat(self::HTTP_DATE_FORMAT, $value, new DateTimeZone('GMT'));
        if ($date === false || $date->format(self::HTTP_DATE_FORMAT) !== $value) {
            return null;
        }

        return max(0, $date->getTimestamp() - time());
    }

    /**
     * Extracts provider-advised suspension seconds when Retry-After is absent.
     */
    private static function retryAfterFromMessage(string $message): ?int
    {
        if (preg_match('/(?:suspend(?:ed)?|retry)\D{0,32}([0-9]+)\s*(?:s|sec|second)/i', $message, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * Distinguishes provider throttling from authentication and authorization failures.
     */
    private static function isRateLimitMessage(string $message): bool
    {
        return preg_match(
            '/\b(?:rate[\s_-]*limits?|quota|too many requests|request frequency|requests? per (?:second|day)|'
                . 'request limit|frequency limit|suspend(?:ed)? for \d+\s*(?:s|seconds?))\b/i',
            $message,
        ) === 1;
    }

    /**
     * Sleeps in bounded chunks so a configured millisecond value cannot overflow microseconds.
     */
    private static function waitMilliseconds(int $delay): void
    {
        while ($delay > 0) {
            $chunk = min($delay, 60_000);
            usleep($chunk * 1_000);
            $delay -= $chunk;
        }
    }
}
