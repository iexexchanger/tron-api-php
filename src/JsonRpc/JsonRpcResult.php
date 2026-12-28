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

namespace IEXBase\TronAPI\JsonRpc;

use IEXBase\TronAPI\Api\DataDecoder;
use IEXBase\TronAPI\Exception\JsonRpcException;
use IEXBase\TronAPI\Exception\ResponseDecodingException;
use stdClass;

/**
 * Validates the JSON-RPC envelope and the TRON-specific result shapes.
 *
 * @internal
 */
final class JsonRpcResult
{
    /**
     * Matches one response to its request and keeps explicit null results intact.
     *
     * @throws JsonRpcException When a well-formed error is returned.
     * @throws ResponseDecodingException When the response envelope is inconsistent.
     */
    public static function unwrap(stdClass $response, int $requestId): mixed
    {
        if (($response->jsonrpc ?? null) !== '2.0' || ($response->id ?? null) !== $requestId) {
            throw new ResponseDecodingException('The JSON-RPC response version or request ID does not match.');
        }
        $hasResult = property_exists($response, 'result');
        $hasError = property_exists($response, 'error');
        if ($hasResult === $hasError) {
            throw new ResponseDecodingException('A JSON-RPC response must contain exactly one result or error field.');
        }
        if ($hasError) {
            $error = $response->error;
            if (!$error instanceof stdClass
                || !is_int($error->code ?? null)
                || !is_string($error->message ?? null)
            ) {
                throw new ResponseDecodingException('The JSON-RPC response contains a malformed error object.');
            }

            throw new JsonRpcException(
                $error->code,
                $error->message,
                self::normalize($error->data ?? null),
            );
        }
        return $response->result;
    }

    /**
     * Converts nested objects to the arrays exposed by the public 6.x API.
     */
    public static function normalize(mixed $value): mixed
    {
        if (!is_array($value) && !$value instanceof stdClass) {
            return $value;
        }

        $values = (array) $value;
        foreach ($values as $key => $item) {
            if (is_array($item) || $item instanceof stdClass) {
                $values[$key] = self::normalize($item);
            }
        }

        return $values;
    }

    /**
     * Checks the wire type before converting an object, including an empty one.
     *
     * @return array<string, mixed>
     */
    public static function object(mixed $result, string $method): array
    {
        if (!$result instanceof stdClass) {
            throw new ResponseDecodingException(sprintf('JSON-RPC method `%s` must return an object.', $method));
        }

        $fields = [];
        foreach ((array) $result as $name => $value) {
            if (!is_string($name)) {
                throw new ResponseDecodingException(sprintf('A `%s` result contains a numeric field name.', $method));
            }
            $fields[$name] = is_array($value) || $value instanceof stdClass ? self::normalize($value) : $value;
        }

        return $fields;
    }

    /**
     * Ensures a log or receipt list contains actual objects even when a row is empty.
     *
     * @return list<array<string, mixed>>
     */
    public static function objectList(mixed $result, string $method): array
    {
        if (!is_array($result) || !array_is_list($result)) {
            throw new ResponseDecodingException(sprintf('JSON-RPC method `%s` must return a list.', $method));
        }

        return array_map(static fn (mixed $item): array => self::object($item, $method), $result);
    }

    /**
     * TRON supplies a block hash with two nullable compatibility fields.
     *
     * @return array{string, ?string, ?string}
     */
    public static function work(mixed $result): array
    {
        if (!is_array($result) || !array_is_list($result) || count($result) !== 3) {
            throw new ResponseDecodingException('eth_getWork must return three fields.');
        }

        return [
            DataDecoder::string($result[0], 'eth_getWork[0]'),
            DataDecoder::optionalString($result[1], 'eth_getWork[1]'),
            DataDecoder::optionalString($result[2], 'eth_getWork[2]'),
        ];
    }

    /**
     * Block filters produce hashes and event filters produce log objects.
     *
     * @return list<string>|list<array<string, mixed>>
     */
    public static function filterChanges(mixed $result): array
    {
        if (!is_array($result) || !array_is_list($result) || !is_string($result[0] ?? null)) {
            return self::objectList($result, 'eth_getFilterChanges');
        }

        $hashes = [];
        foreach ($result as $hash) {
            if (!is_string($hash) || preg_match('/^(?:0x)?[0-9a-f]{64}$/iD', $hash) !== 1) {
                throw new ResponseDecodingException('eth_getFilterChanges returned an invalid block hash.');
            }
            $hashes[] = $hash;
        }

        return $hashes;
    }
}
