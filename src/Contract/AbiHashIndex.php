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

use IEXBase\TronAPI\Exception\ContractException;

/**
 * Indexes one ABI lazily so name-only callers incur no hashing overhead.
 * Keys originate exclusively from the ABI. Unknown lookups never grow the index.
 *
 * @internal
 */
final class AbiHashIndex
{
    /** @var array<string, array<string, AbiEntry|false>> False marks an ambiguous hash. */
    private array $tables = [];

    /**
     * Shares the immutable entry list with its owning ABI.
     *
     * @param list<AbiEntry> $entries Deduplicated entries in declaration order.
     */
    public function __construct(private readonly array $entries)
    {
    }

    /**
     * Resolves a canonical selector or topic within a single entry kind.
     *
     * @param 'function'|'event'|'error' $type Selector namespace.
     * @throws ContractException If multiple definitions match this exact lookup.
     */
    public function find(string $type, string $hash): ?AbiEntry
    {
        $this->tables[$type] ??= $this->build($type);
        $entry = $this->tables[$type][$hash] ?? null;
        if ($entry === false) {
            throw new ContractException(sprintf('ABI %s hash %s is ambiguous because of a collision.', $type, $hash));
        }

        return $entry;
    }

    /**
     * Skips anonymous events because their logs have no signature topic.
     *
     * @param 'function'|'event'|'error' $type Entry kind to index.
     * @return array<string, AbiEntry|false>
     */
    private function build(string $type): array
    {
        $table = [];
        foreach ($this->entries as $entry) {
            if ($entry->type !== $type || ($type === 'event' && $entry->anonymous)) {
                continue;
            }
            $hash = $type === 'event' ? $entry->eventTopic() : $entry->selector();
            $table[$hash] = isset($table[$hash]) ? false : $entry;
        }

        return $table;
    }
}
