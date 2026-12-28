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

namespace IEXBase\TronAPI\Contract;

use IEXBase\TronAPI\Encoding\Hex;
use IEXBase\TronAPI\Exception\ContractException;
use JsonException;
use JsonSerializable;

/**
 * Stores a contract ABI and resolves overloads by canonical signature.
 */
final readonly class Abi implements JsonSerializable
{
    /** @var list<AbiEntry> */
    private array $entries;

    /** @var array<string, AbiEntry> Entries keyed by kind and canonical signature. */
    private array $identities;

    private AbiHashIndex $hashIndex;

    /**
     * Rejects ambiguous duplicates and stores one copy of repeated error declarations.
     *
     * @param array<mixed> $entries Parsed ABI entries to validate.
     */
    public function __construct(array $entries)
    {
        if (!array_is_list($entries)) {
            throw new ContractException('A contract ABI must be a list of entries.');
        }

        $identities = [];
        foreach ($entries as $entry) {
            if (!$entry instanceof AbiEntry) {
                throw new ContractException('Every contract ABI entry must be an AbiEntry.');
            }
            $identity = in_array($entry->type, ['function', 'event', 'error'], true)
                ? $entry->type . ':' . $entry->signature()
                : $entry->type;
            if (isset($identities[$identity])) {
                if ($entry->type === 'error') {
                    continue;
                }
                throw new ContractException(sprintf('The ABI contains duplicate entry `%s`.', $identity));
            }
            $identities[$identity] = $entry;
        }

        $this->identities = $identities;
        $this->entries = array_values($identities);
        $this->hashIndex = new AbiHashIndex($this->entries);
    }

    /**
     * Parses a JSON ABI array with exceptions instead of silent null values.
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ContractException('The contract ABI contains malformed JSON.', 0, $exception);
        }

        if (!is_array($data)) {
            throw new ContractException('A contract ABI JSON document must decode to an array.');
        }

        return self::fromArray($data);
    }

    /**
     * Parses a standard list, compiler artifact, or java-tron ABI container.
     *
     * @param array<mixed> $data Decoded ABI data.
     */
    public static function fromArray(array $data): self
    {
        if (array_key_exists('abi', $data) && array_key_exists('entrys', $data)) {
            throw new ContractException('An ABI container cannot contain both `abi` and `entrys`.');
        }
        if (array_key_exists('abi', $data)) {
            $data = $data['abi'];
            if (!is_array($data)) {
                throw new ContractException('A compiler artifact `abi` field must be a list.');
            }
        }
        if (array_key_exists('entrys', $data)) {
            $data = $data['entrys'];
            if (!is_array($data)) {
                throw new ContractException('The java-tron ABI `entrys` field must be a list.');
            }
        }

        if (!array_is_list($data)) {
            throw new ContractException('A contract ABI must be a list of entries.');
        }

        $entries = [];
        foreach ($data as $entry) {
            if (!is_array($entry)) {
                throw new ContractException('Every contract ABI entry must be an object.');
            }
            $record = [];
            foreach ($entry as $key => $value) {
                if (!is_string($key)) {
                    throw new ContractException('An ABI entry object must use string field names.');
                }
                $record[$key] = $value;
            }
            $entries[] = AbiEntry::fromArray($record);
        }

        return new self($entries);
    }

    /**
     * Resolves a function by exact signature or by an unambiguous name/count.
     */
    public function function(string $nameOrSignature, ?int $argumentCount = null): AbiEntry
    {
        return $this->resolve('function', $nameOrSignature, $argumentCount);
    }

    /**
     * Resolves an event by exact signature or by an unambiguous name/count.
     */
    public function event(string $nameOrSignature, ?int $argumentCount = null): AbiEntry
    {
        return $this->resolve('event', $nameOrSignature, $argumentCount);
    }

    /**
     * Resolves a custom Solidity error by signature or unambiguous name/count.
     */
    public function error(string $nameOrSignature, ?int $argumentCount = null): AbiEntry
    {
        return $this->resolve('error', $nameOrSignature, $argumentCount);
    }

    /**
     * Resolves a function from its exact four-byte selector, or returns null.
     */
    public function functionBySelector(string $selector): ?AbiEntry
    {
        return $this->hashIndex->find('function', Hex::canonicalize($selector, 4));
    }

    /**
     * Resolves a custom error from its exact four-byte selector, or returns null.
     */
    public function errorBySelector(string $selector): ?AbiEntry
    {
        return $this->hashIndex->find('error', Hex::canonicalize($selector, 4));
    }

    /**
     * Resolves a non-anonymous event from its complete 32-byte topic, or returns null.
     */
    public function eventByTopic(string $topic): ?AbiEntry
    {
        return $this->hashIndex->find('event', Hex::canonicalize($topic, 32));
    }

    /**
     * Returns the single constructor definition, or null when it is omitted.
     */
    public function constructor(): ?AbiEntry
    {
        return $this->identities['constructor'] ?? null;
    }

    /**
     * Returns every parsed ABI entry in source order.
     *
     * @return list<AbiEntry>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * Returns the exact field structure represented by TRON's ABI protobuf.
     *
     * @return array{entrys: list<array<string, mixed>>}
     */
    public function protocolFields(): array
    {
        return [
            'entrys' => array_map(
                static fn (AbiEntry $entry): array => $entry->protocolFields(),
                $this->entries,
            ),
        ];
    }

    /**
     * Serializes the ABI as the standard top-level entry list.
     *
     * @return list<AbiEntry>
     */
    public function jsonSerialize(): array
    {
        return $this->entries;
    }

    /**
     * Resolves overloads and requires callers to disambiguate when necessary.
     */
    private function resolve(string $type, string $nameOrSignature, ?int $argumentCount): AbiEntry
    {
        if (str_contains($nameOrSignature, '(')) {
            $entry = $this->identities[$type . ':' . $nameOrSignature] ?? null;
            if ($entry !== null && ($argumentCount === null || count($entry->inputs()) === $argumentCount)) {
                return $entry;
            }
        } else {
            $match = null;
            foreach ($this->entries as $entry) {
                if ($entry->type !== $type || $entry->name !== $nameOrSignature
                    || ($argumentCount !== null && count($entry->inputs()) !== $argumentCount)
                ) {
                    continue;
                }
                if ($match !== null) {
                    throw new ContractException(sprintf(
                        'ABI %s `%s` is overloaded. Use its full canonical signature.',
                        $type,
                        $nameOrSignature,
                    ));
                }
                $match = $entry;
            }

            if ($match !== null) {
                return $match;
            }
        }

        throw new ContractException(sprintf('ABI %s `%s` was not found.', $type, $nameOrSignature));
    }
}
