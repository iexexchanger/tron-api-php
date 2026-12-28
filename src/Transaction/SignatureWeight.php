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

namespace IEXBase\TronAPI\Transaction;

use IEXBase\TronAPI\Api\DataDecoder;
use IEXBase\TronAPI\Exception\NodeException;
use IEXBase\TronAPI\Exception\ResponseDecodingException;
use IEXBase\TronAPI\Exception\TransactionException;
use IEXBase\TronAPI\Value\Address;

/**
 * Represents node-verified multi-signature weight and approved signer addresses.
 */
final readonly class SignatureWeight
{
    /** @var list<Address> */
    private array $approvedSigners;

    /**
     * Stores the selected permission, accumulated weight, and distinct signers.
     *
     * @param list<Address> $approvedSigners Addresses accepted by the FullNode.
     */
    private function __construct(
        public Permission $permission,
        public int $currentWeight,
        array $approvedSigners,
    ) {
        $this->approvedSigners = $approvedSigners;
    }

    /**
     * Creates a signature weight result from `/wallet/getsignweight` data.
     *
     * @param array<string, mixed> $data Accepted node response.
     */
    public static function fromNodeData(array $data): self
    {
        $code = self::resultCode($data, [0, 1, 'ENOUGH_PERMISSION', 'NOT_ENOUGH_PERMISSION']);
        $permission = Permission::fromNodeData(DataDecoder::object($data['permission'] ?? null, 'permission'));
        $currentWeight = DataDecoder::integer($data['current_weight'] ?? 0, 'current_weight');

        if ($code !== null) {
            $enough = in_array($code, [0, 'ENOUGH_PERMISSION'], true);
            if ($enough !== ($currentWeight >= $permission->threshold)) {
                throw new ResponseDecodingException('The signature result contradicts the reported weight and threshold.');
            }
        }

        $values = array_key_exists('approved_list', $data) ? $data['approved_list'] : [];

        return new self($permission, $currentWeight, self::decodeApprovedSigners($values));
    }

    /**
     * Reads the separate getapprovedlist result. Its code 1 indicates an error,
     * while getsignweight uses 1 for a valid partial signature set.
     *
     * @param array<string, mixed> $data FullNode response.
     * @return list<Address>
     * @throws TransactionException When the legacy list container is malformed.
     */
    public static function fromApprovedList(array $data): array
    {
        self::resultCode($data, [0, 'SUCCESS']);
        $values = array_key_exists('approved_list', $data) ? $data['approved_list'] : [];
        if (!is_array($values) || !array_is_list($values)) {
            throw new TransactionException('The FullNode returned a malformed approved signer list.');
        }

        return self::decodeApprovedSigners($values);
    }

    /**
     * Both RPCs wrap enum codes and plain-text messages in a nested result.
     * Older nodes can omit this envelope or the default code.
     *
     * @param array<string, mixed> $data FullNode response.
     * @param list<int|string> $accepted Named and numeric codes valid for this lookup.
     * @throws NodeException If the calculation failed, before reading any partial data.
     */
    private static function resultCode(array $data, array $accepted): int|string|null
    {
        if (!array_key_exists('result', $data) || $data['result'] === true) {
            return null;
        }

        $result = DataDecoder::object($data['result'], 'result');
        if (!array_key_exists('code', $result)) {
            return null;
        }

        $code = $result['code'];
        if (!is_int($code) && !is_string($code)) {
            throw new ResponseDecodingException('The signature result code must be an integer or an enum name.');
        }
        if (!in_array($code, $accepted, true)) {
            $message = DataDecoder::optionalString($result['message'] ?? null, 'result.message');
            throw new NodeException($message ?? 'The FullNode rejected the signature lookup.', (string) $code);
        }

        return $code;
    }

    /**
     * Normalizes the common list returned by getsignweight and getapprovedlist.
     *
     * @param mixed $approvedValues Raw approved_list field from the node.
     * @return list<Address> Distinct addresses in the order reported by the node.
     * @throws ResponseDecodingException When the list is malformed or contains duplicates.
     */
    public static function decodeApprovedSigners(mixed $approvedValues): array
    {
        if (!is_array($approvedValues) || !array_is_list($approvedValues)) {
            throw new ResponseDecodingException('The `approved_list` response field must be a list.');
        }

        $approved = [];
        $seen = [];
        foreach ($approvedValues as $position => $value) {
            $address = Address::fromString(DataDecoder::string($value, sprintf('approved_list[%d]', $position)));
            $key = $address->toBase58();
            if (isset($seen[$key])) {
                throw new ResponseDecodingException('The node returned a duplicate approved signer.');
            }
            $seen[$key] = true;
            $approved[] = $address;
        }

        return $approved;
    }

    /**
     * Returns whether the node-calculated weight reaches the permission threshold.
     */
    public function hasRequiredWeight(): bool
    {
        return $this->currentWeight >= $this->permission->threshold;
    }

    /**
     * Returns distinct signer addresses accepted by the node.
     *
     * @return list<Address>
     */
    public function approvedSigners(): array
    {
        return $this->approvedSigners;
    }
}
