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

namespace IEXBase\TronAPI\Tests\Indexer;

use IEXBase\TronAPI\Api\ApiClient;
use IEXBase\TronAPI\Configuration\NodeConfiguration;
use IEXBase\TronAPI\Enum\HttpMethod;
use IEXBase\TronAPI\Enum\SortOrder;
use IEXBase\TronAPI\Exception\NodeException;
use IEXBase\TronAPI\Exception\ResponseDecodingException;
use IEXBase\TronAPI\Exception\ValidationException;
use IEXBase\TronAPI\Indexer\EventSearch;
use IEXBase\TronAPI\Indexer\IndexerPage;
use IEXBase\TronAPI\Indexer\PageRequest;
use IEXBase\TronAPI\Indexer\TimestampRange;
use IEXBase\TronAPI\Indexer\TransactionSearch;
use IEXBase\TronAPI\Indexer\TronGridProvider;
use IEXBase\TronAPI\Tests\Support\HttpResponseFactory;
use IEXBase\TronAPI\Tests\Support\QueueTransport;
use IEXBase\TronAPI\Value\Address;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Verifies that the optional TronGrid adapter maps neutral searches at one boundary.
 */
#[CoversClass(TronGridProvider::class)]
#[CoversClass(PageRequest::class)]
#[CoversClass(TransactionSearch::class)]
#[CoversClass(EventSearch::class)]
#[CoversClass(TimestampRange::class)]
#[CoversClass(IndexerPage::class)]
final class TronGridProviderTest extends TestCase
{
    /**
     * A missing page payload must never terminate pagination as an empty result.
     */
    public function testSuccessfulResponseRequiresAnExplicitRecordList(): void
    {
        $provider = $this->provider(new QueueTransport(
            HttpResponseFactory::json(['success' => true, 'data' => []]),
            HttpResponseFactory::json(['success' => true]),
        ));
        self::assertCount(0, $provider->trc20Information(new PageRequest()));
        $this->expectException(ResponseDecodingException::class);

        $provider->trc20Information(new PageRequest());
    }

    private const string ACCOUNT = 'TMVQGm1qAQYVdetCeGRRkTWYYrLXuHK2HC';
    private const string CONTRACT = 'TPL66VK2gCXNCD7EJg9pgJRfqcRazjhUZY';

    /**
     * Preserves unknown page fields and cursor bytes on each account, transaction and event path.
     */
    public function testProviderRoutesAndLosslessPagination(): void
    {
        $account = Address::fromBase58(self::ACCOUNT);
        $contract = Address::fromBase58(self::CONTRACT);
        $id = str_repeat('ab', 32);
        $items = [['extension' => ['exact' => '9007199254740993']]];
        $metadata = ['fingerprint' => 'opaque==', 'provider_extra' => 17];
        $response = HttpResponseFactory::json(['success' => true, 'data' => $items, 'meta' => $metadata]);
        $transport = new QueueTransport(...array_fill(0, 8, $response));
        $provider = $this->provider($transport);
        $page = new PageRequest(10, 'cursor+==');
        $events = new EventSearch($page);
        self::assertSame(['limit' => 10, 'cursor' => 'cursor+=='], $page->values());
        self::assertSame($items[0], $provider->account($account));
        $pages = [
            '/v1/accounts/' . self::ACCOUNT . '/transactions/trc20' => $provider->trc20Transactions($account, new TransactionSearch($page)),
            '/v1/accounts/' . self::ACCOUNT . '/internal-transactions' => $provider->internalTransactions($account, $page),
            '/v1/transactions/' . $id . '/internal-transactions' => $provider->transactionInternalTransactions(strtoupper($id), $page),
            '/v1/transactions/' . $id . '/events' => $provider->transactionEvents($id, $page),
            '/v1/blocks/17/events' => $provider->blockEvents(17, $events),
            '/v1/blocks/latest/events' => $provider->latestBlockEvents($events),
            '/v1/contracts/' . self::CONTRACT . '/tokens' => $provider->contractTokens($contract, $page),
        ];
        $position = 1;
        foreach ($pages as $path => $result) {
            $request = $transport->request($position++);
            self::assertSame('https://indexer.example' . $path, $request->uri);
            self::assertSame('cursor+==', $request->parameters['fingerprint']);
            self::assertSame($metadata, $result->metadata());
            self::assertSame($items, $result->items());
            self::assertSame($items, iterator_to_array($result));
            self::assertSame('opaque==', $result->jsonSerialize()['next_cursor']);
        }
    }

    /**
     * Converts all neutral transaction filters into one TronGrid query.
     */
    public function testTransactionSearchMapsAtProviderBoundary(): void
    {
        $transport = new QueueTransport(HttpResponseFactory::json([
            'success' => true,
            'data' => [['txID' => str_repeat('ab', 32)]],
            'meta' => ['fingerprint' => 'next-page', 'at' => 1_700_000_000_000],
        ]));
        $provider = $this->provider($transport);
        $search = new TransactionSearch(
            new PageRequest(50, 'current-page'),
            confirmed: false,
            outgoingOnly: true,
            contractAddress: Address::fromBase58(self::CONTRACT),
            timestamps: new TimestampRange(100, 200),
            sortOrder: SortOrder::Ascending,
        );
        $page = $provider->transactions(Address::fromBase58(self::ACCOUNT), $search);

        self::assertCount(1, $page);
        self::assertSame('next-page', $page->nextCursor);
        self::assertSame(1_700_000_000_000, $page->generatedAtMilliseconds);
        self::assertSame(HttpMethod::Get, $transport->request()->method);
        self::assertSame(
            'https://indexer.example/v1/accounts/' . self::ACCOUNT . '/transactions',
            $transport->request()->uri,
        );
        self::assertSame([
            'limit' => 50,
            'fingerprint' => 'current-page',
            'order_by' => 'block_timestamp,asc',
            'only_unconfirmed' => 'true',
            'only_from' => 'true',
            'contract_address' => self::CONTRACT,
            'min_timestamp' => 100,
            'max_timestamp' => 200,
        ], $transport->request()->parameters);
    }

    /**
     * Maps event filtering and its timestamp field names independently of native APIs.
     */
    public function testContractEventSearchUsesIndexerRole(): void
    {
        $transport = new QueueTransport(HttpResponseFactory::json([
            'success' => true,
            'data' => [],
            'meta' => [],
        ]));
        $provider = $this->provider($transport);
        $search = new EventSearch(
            new PageRequest(10),
            'Transfer',
            true,
            new TimestampRange(300, 400),
        );

        $page = $provider->contractEvents(Address::fromBase58(self::CONTRACT), $search);

        self::assertCount(0, $page);
        self::assertSame([
            'limit' => 10,
            'order_by' => 'block_timestamp,desc',
            'only_confirmed' => 'true',
            'event_name' => 'Transfer',
            'min_block_timestamp' => 300,
            'max_block_timestamp' => 400,
        ], $transport->request()->parameters);
    }

    /**
     * Rejects the provider's success=false envelope rather than returning an empty page.
     */
    public function testRejectedProviderEnvelopeThrows(): void
    {
        $provider = $this->provider(new QueueTransport(HttpResponseFactory::json([
            'success' => false,
            'data' => [],
        ])));
        $this->expectException(NodeException::class);

        $provider->trc20Balances(Address::fromBase58(self::ACCOUNT), new PageRequest());
    }

    /**
     * Rejects contradictory direction filters before any provider request.
     */
    public function testContradictoryDirectionsAreRejected(): void
    {
        $this->expectException(ValidationException::class);

        new TransactionSearch(outgoingOnly: true, incomingOnly: true);
    }

    /**
     * Creates the optional adapter over a separately configured indexer URI.
     */
    private function provider(QueueTransport $transport): TronGridProvider
    {
        $configuration = NodeConfiguration::custom(
            'https://full-node.example',
            indexerUri: 'https://indexer.example',
        );

        return new TronGridProvider(new ApiClient($configuration, $transport));
    }
}
