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

namespace IEXBase\TronAPI\Model;

use IEXBase\TronAPI\Api\DataDecoder;
use IEXBase\TronAPI\Encoding\Hex;
use IEXBase\TronAPI\Enum\ContractType;
use IEXBase\TronAPI\Enum\ExecutionStatus;
use IEXBase\TronAPI\Exception\TransactionException;
use IEXBase\TronAPI\Transaction\Transaction;
use JsonSerializable;

/**
 * Represents an included transaction and its resource/execution result.
 */
final readonly class TransactionReceipt implements JsonSerializable
{
    /** @var array<string, mixed> */
    private array $rawData;

    /** Original result code, with the more specific TVM code preferred when available. */
    public ?string $executionResult;

    /**
     * Stores lossless fee/resource counters and the TVM result if present.
     *
     * @param array<string, mixed> $rawData Complete transaction-info response.
     */
    private function __construct(
        public string $transactionId,
        public int $blockNumber,
        public int $blockTimestampMilliseconds,
        public string $feeSun,
        public string $energyUsage,
        public string $energyPenalty,
        private ?string $nodeResult,
        private ?string $tvmResult,
        public ?string $executionMessage,
        array $rawData,
    ) {
        $this->rawData = $rawData;
        $this->executionResult = $tvmResult ?? $nodeResult;
    }

    /**
     * Creates a receipt from FullNode or confirmed SolidityNode transaction info.
     *
     * @param array<string, mixed> $data Native transaction-info response.
     */
    public static function fromNodeData(array $data): self
    {
        $receipt = DataDecoder::object($data['receipt'] ?? [], 'receipt');
        $message = self::executionMessage($data['resMessage'] ?? null);

        return new self(
            Hex::canonicalize(DataDecoder::string($data['id'] ?? null, 'id'), 32),
            DataDecoder::integer($data['blockNumber'] ?? null, 'blockNumber'),
            DataDecoder::integer($data['blockTimeStamp'] ?? null, 'blockTimeStamp'),
            DataDecoder::unsignedDecimal($data['fee'] ?? 0, 'fee'),
            DataDecoder::unsignedDecimal($receipt['energy_usage_total'] ?? 0, 'receipt.energy_usage_total'),
            DataDecoder::unsignedDecimal($receipt['energy_penalty_total'] ?? 0, 'receipt.energy_penalty_total'),
            array_key_exists('result', $data) ? DataDecoder::string($data['result'], 'result') : null,
            array_key_exists('result', $receipt) ? DataDecoder::string($receipt['result'], 'receipt.result') : null,
            $message,
            $data,
        );
    }

    /**
     * Interprets TransactionInfo without making another network request.
     *
     * Pass the matching transaction for native operations because both success
     * fields may be omitted. Deployments and calls always need explicit TVM success.
     *
     * @throws TransactionException If the supplied transaction belongs to another receipt.
     */
    public function executionStatus(?Transaction $transaction = null): ExecutionStatus
    {
        if ($transaction !== null && $transaction->id() !== $this->transactionId) {
            throw new TransactionException('The transaction does not match this receipt.');
        }

        // SUCESS is the spelling of the zero-valued TransactionInfo.code in Tron.proto.
        $node = strtoupper($this->nodeResult ?? 'SUCESS');
        $tvm = strtoupper($this->tvmResult ?? 'DEFAULT');
        $tvmStatus = ExecutionStatus::fromContractResult($tvm);
        if ($node === 'FAILED' || $tvmStatus === ExecutionStatus::Failed) {
            return ExecutionStatus::Failed;
        }

        $results = $transaction?->executionResults() ?? [];
        $inconclusive = count($results) > 1 || !in_array($node, ['SUCESS', 'SUCCESS'], true);
        foreach ($results as $result) {
            $status = ExecutionStatus::fromTransactionResult($result);
            if ($status === ExecutionStatus::Failed) {
                return ExecutionStatus::Failed;
            }
            $inconclusive = $inconclusive || $status === ExecutionStatus::Unknown;
        }
        if ($inconclusive) {
            return ExecutionStatus::Unknown;
        }
        if ($tvm !== 'DEFAULT') {
            return $tvmStatus;
        }

        return self::statusWithoutTvmResult($transaction);
    }

    /**
     * Resolves a missing TVM result only for known native transaction types.
     */
    private static function statusWithoutTvmResult(?Transaction $transaction): ExecutionStatus
    {
        $contracts = $transaction?->rawData()['contract'] ?? [];
        $type = is_array($contracts) && count($contracts) === 1 ? ($transaction->singleContract()['type'] ?? null) : null;
        $contract = is_string($type) ? ContractType::tryFromProtocolName($type) : null;

        return match ($contract) {
            null, ContractType::CreateSmartContract, ContractType::TriggerSmartContract,
            ContractType::CustomContract, ContractType::GetContract => ExecutionStatus::Unknown,
            default => ExecutionStatus::Succeeded,
        };
    }

    /**
     * Treats unknown status as unsuccessful. Supply the matching body for native transfers.
     */
    public function isSuccessful(?Transaction $transaction = null): bool
    {
        return $this->executionStatus($transaction) === ExecutionStatus::Succeeded;
    }

    /**
     * Rejects missing or failed execution results for contract workflows.
     */
    public function requireSuccessfulExecution(?Transaction $transaction = null): self
    {
        $status = $this->executionStatus($transaction);
        if ($status !== ExecutionStatus::Succeeded) {
            $details = $this->executionMessage ?? match ($status) {
                ExecutionStatus::Unknown => 'insufficient execution information',
                default => $this->failureCode($transaction),
            };
            throw new TransactionException(sprintf(
                'Transaction `%s` did not execute successfully: %s.',
                $this->transactionId,
                $details,
            ));
        }

        return $this;
    }

    /**
     * Selects the failed operation's code even when another part reported success.
     */
    private function failureCode(?Transaction $transaction): string
    {
        if ($this->tvmResult !== null && ExecutionStatus::fromContractResult($this->tvmResult) === ExecutionStatus::Failed) {
            return $this->tvmResult;
        }
        foreach ($transaction?->executionResults() ?? [] as $result) {
            $code = $result['contractRet'] ?? null;
            if ((is_string($code) || is_int($code)) && ExecutionStatus::fromContractResult($code) === ExecutionStatus::Failed) {
                return (string) $code;
            }
        }

        return 'FAILED';
    }

    /**
     * Returns the untouched transaction-info response.
     *
     * @return array<string, mixed>
     */
    public function rawData(): array
    {
        return $this->rawData;
    }

    /**
     * Serializes the original lossless transaction-info response.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->rawData;
    }

    /**
     * Decodes a valid UTF-8 hex execution message while preserving plain text.
     */
    private static function executionMessage(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $message = DataDecoder::string($value, 'resMessage');
        if ($message !== '' && strlen($message) % 2 === 0 && ctype_xdigit($message)) {
            $bytes = hex2bin($message);
            if ($bytes !== false && preg_match('//u', $bytes) === 1) {
                return $bytes;
            }
        }

        return $message;
    }
}
