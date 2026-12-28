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

namespace IEXBase\TronAPI\Enum;

/**
 * Separates confirmed execution outcomes from insufficient status information.
 * The confirmation level itself is selected when reading the receipt.
 */
enum ExecutionStatus: string
{
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Unknown = 'unknown';

    /**
     * Interprets named and numeric Transaction.Result.contractResult values from Tron.proto.
     * Unrecognized provider extensions stay inconclusive until their meaning is known.
     */
    public static function fromContractResult(string|int $code): self
    {
        return match (is_string($code) ? strtoupper($code) : $code) {
            'SUCCESS', 1 => self::Succeeded,
            2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 14, 15,
            'REVERT', 'BAD_JUMP_DESTINATION', 'OUT_OF_MEMORY', 'PRECOMPILED_CONTRACT',
            'STACK_TOO_SMALL', 'STACK_TOO_LARGE', 'ILLEGAL_OPERATION', 'STACK_OVERFLOW',
            'OUT_OF_ENERGY', 'OUT_OF_TIME', 'JVM_STACK_OVER_FLOW', 'TRANSFER_FAILED',
            'INVALID_CODE', 'FAILED' => self::Failed,
            default => self::Unknown,
        };
    }

    /**
     * Checks one Transaction.Result row. Omitted fields have protobuf defaults,
     * while explicit nulls and unknown codes cannot establish a successful result.
     * This does not replace checking receipt.result for smart contracts.
     *
     * @param array<string, mixed> $result One entry of transaction.ret.
     */
    public static function fromTransactionResult(array $result): self
    {
        $execution = array_key_exists('ret', $result) ? $result['ret'] : 0;
        $contract = array_key_exists('contractRet', $result) ? $result['contractRet'] : 0;
        $contractStatus = is_string($contract) || is_int($contract)
            ? self::fromContractResult($contract)
            : self::Unknown;

        if (in_array($execution, [1, 'FAILED'], true) || $contractStatus === self::Failed) {
            return self::Failed;
        }
        if (!in_array($execution, [0, 'SUCESS', 'SUCCESS'], true)) {
            return self::Unknown;
        }

        return in_array($contract, [0, 'DEFAULT'], true) ? self::Succeeded : $contractStatus;
    }
}
