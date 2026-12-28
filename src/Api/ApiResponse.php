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

use IEXBase\TronAPI\Enum\ExecutionStatus;
use IEXBase\TronAPI\Exception\NodeException;
use IEXBase\TronAPI\Exception\ResponseDecodingException;

/**
 * Wraps decoded API data with status and headers instead of returning arrays.
 */
final readonly class ApiResponse
{
    /**
     * Stores one decoded response with its HTTP metadata.
     *
     * @param array<mixed>                $data Decoded JSON object or list.
     * @param int                         $statusCode Successful HTTP status.
     * @param array<string, list<string>> $headers Response headers keyed by lower-case names.
     */
    public function __construct(
        private array $data,
        public int $statusCode,
        private array $headers,
    ) {
    }

    /**
     * Returns the complete decoded response.
     *
     * @return array<mixed>
     */
    public function data(): array
    {
        return $this->data;
    }

    /**
     * Reads a nested value by a sequence of string or integer keys.
     */
    public function value(string|int ...$path): mixed
    {
        $value = $this->data;
        foreach ($path as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * Returns HTTP response headers indexed by lower-case names.
     *
     * @return array<string, list<string>>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * Throws a decoded node error when an operation response reports rejection.
     */
    public function requireAccepted(): self
    {
        $result = $this->data['result'] ?? null;
        $rejected = $result === false
            || (is_array($result) && ($result['result'] ?? null) === false);

        if ($rejected) {
            throw $this->rejection();
        }

        return $this;
    }

    /**
     * Checks node acceptance and TVM execution separately before decoding return bytes.
     *
     * @throws NodeException When a constant call was rejected or reverted.
     * @throws ResponseDecodingException When the node omitted the execution envelope.
     */
    public function requireSuccessfulSimulation(): self
    {
        $this->requireAccepted();
        $result = $this->value('result');
        if (!is_array($result) && $result !== true) {
            throw new ResponseDecodingException('The node omitted the contract simulation result.');
        }

        if (is_array($result) && ($result['result'] ?? null) !== true) {
            throw $this->rejection();
        }

        // A node can handle the request successfully even when the TVM reverted.
        $transaction = array_key_exists('transaction', $this->data)
            ? DataDecoder::object($this->data['transaction'], 'transaction')
            : [];
        $results = array_key_exists('ret', $transaction)
            ? DataDecoder::objectList($transaction['ret'], 'transaction.ret')
            : [];
        foreach ($results as $entry) {
            if (ExecutionStatus::fromTransactionResult($entry) !== ExecutionStatus::Succeeded) {
                $code = $entry['contractRet'] ?? null;
                throw $this->rejection(is_string($code) && !in_array($code, ['DEFAULT', 'SUCCESS'], true) ? $code : null);
            }
        }
        if (count($results) > 1) {
            throw new ResponseDecodingException('A single contract simulation returned multiple execution results.');
        }

        return $this;
    }

    /**
     * Preserves diagnostics from both nested and top-level TRON responses.
     */
    private function rejection(?string $executionCode = null): NodeException
    {
        $code = $this->value('result', 'code') ?? $this->value('code') ?? $executionCode;
        $message = $this->value('result', 'message') ?? $this->value('message') ?? $executionCode;

        return new NodeException(
            is_scalar($message) ? self::decodeNodeMessage((string) $message) : 'The TRON node rejected the operation.',
            is_scalar($code) ? (string) $code : null,
        );
    }

    /**
     * Decodes the protocol's common hex-encoded validation messages when valid.
     */
    private static function decodeNodeMessage(string $message): string
    {
        if ($message !== '' && strlen($message) % 2 === 0 && ctype_xdigit($message)) {
            $decoded = hex2bin($message);
            if ($decoded !== false && preg_match('//u', $decoded) === 1) {
                return $decoded;
            }
        }

        return $message;
    }
}
