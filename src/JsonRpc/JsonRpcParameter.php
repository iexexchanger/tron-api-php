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

use IEXBase\TronAPI\Encoding\Hex;
use IEXBase\TronAPI\Exception\ValidationException;
use stdClass;

/**
 * Encodes shared JSON-RPC block references and fixed-width hashes consistently.
 */
final class JsonRpcParameter
{
    /**
     * Keeps empty named arguments as JSON objects without changing nested topic lists.
     *
     * @param array<string, mixed> $fields Named parameters of one call or filter.
     * @return array<string, mixed>|stdClass
     */
    public static function object(array $fields): array|stdClass
    {
        return $fields === [] ? new stdClass() : $fields;
    }

    /**
     * Converts a symbolic block tag or exact quantity to its wire scalar.
     */
    public static function block(BlockTag|Quantity $block): string
    {
        if ($block === BlockTag::Pending) {
            throw new ValidationException('TRON java-tron does not support the `pending` block tag.');
        }

        return $block instanceof BlockTag ? $block->value : $block->hex();
    }

    /**
     * Returns a canonical 0x-prefixed 32-byte hash.
     */
    public static function hash32(string $value): string
    {
        return '0x' . Hex::canonicalize($value, 32);
    }
}
