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

namespace IEXBase\TronAPI\Tests\Examples;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Verifies that executable examples remain discoverable and use the current public API.
 */
#[CoversNothing]
final class ExampleCatalogTest extends TestCase
{
    /**
     * Keeps illustrative console output free of private wallet exports.
     */
    public function testExamplesAvoidPrintingPrivateWalletExports(): void
    {
        $addresses = $this->runLocalExample('01-addresses-and-amounts');
        self::assertIsArray($addresses['account']);
        self::assertArrayNotHasKey('private_key', $addresses['account']);
        self::assertTrue($addresses['account']['round_trip_matches']);

        $wallet = $this->runLocalExample('18-hierarchical-wallet');
        foreach (['mnemonic', 'entropy', 'first_private_key', 'first_xprv', 'account_xpub'] as $field) {
            self::assertArrayNotHasKey($field, $wallet);
        }
        self::assertFalse($wallet['watch_only_has_private_key']);

        $signature = $this->runLocalExample('19-message-signature');
        self::assertArrayNotHasKey('private_key', $signature);
        self::assertSame("  example\n", $signature['message']);
        self::assertTrue($signature['verified']);
    }

    /**
     * Executes only local examples with a fresh environment and a synthetic message.
     *
     * @return array<mixed> Decoded JSON output of one example.
     */
    private function runLocalExample(string $name): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/examples/' . $name . '.php'],
            [1 => ['pipe', 'w'], 2 => STDERR],
            $pipes,
            null,
            ['TRON_MESSAGE' => "  example\n"],
        );
        if (!is_resource($process)) {
            self::fail('Could not start the local example.');
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process));
        self::assertIsString($output);
        $data = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    /**
     * Requires every numbered example to appear exactly once in the complete example map.
     */
    public function testEveryNumberedExampleIsCatalogued(): void
    {
        $root = dirname(__DIR__, 2);
        $paths = glob($root . '/examples/[0-9][0-9]-*.php');
        if ($paths === false) {
            self::fail('The numbered example files could not be enumerated.');
        }

        $filenames = array_map(static fn (string $path): string => basename($path), $paths);
        sort($filenames);

        $matches = [];
        $matchCount = preg_match_all(
            '/^\| `([0-9]{2}-[^`]+\.php)` \|/m',
            self::readFile($root . '/examples/README.md'),
            $matches,
        );
        if ($matchCount === false) {
            self::fail('The example catalog could not be parsed.');
        }

        $catalogued = $matches[1];
        sort($catalogued);

        self::assertCount(19, $filenames);
        self::assertSame($filenames, $catalogued);
    }

    /**
     * Keeps the requested transaction and token workflows explicit without duplicate entry points.
     */
    public function testPrimaryWorkflowsUseDedicatedEntryPoints(): void
    {
        $examples = dirname(__DIR__, 2) . '/examples/';

        foreach ([
            '04-send-trx-transaction.php',
            '08-read-trc20-token.php',
            '09-send-trc20-transaction.php',
            '12-work-with-tokens.php',
            '13-get-transactions.php',
        ] as $filename) {
            self::assertFileExists($examples . $filename);
        }
    }

    /**
     * Rejects obsolete Amount calls in the public installation and quick-start documentation.
     */
    public function testReadmeUsesCurrentAmountMethods(): void
    {
        $readme = self::readFile(dirname(__DIR__, 2) . '/README.md');

        self::assertStringNotContainsString('->atomic()', $readme);
        self::assertStringNotContainsString('->toDecimal()', $readme);
        self::assertStringContainsString('->atomicValue()', $readme);
        self::assertStringContainsString('->decimalValue()', $readme);
    }

    /**
     * Reads a required repository document or fails with its exact path.
     */
    private static function readFile(string $path): string
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            self::fail(sprintf('The required file `%s` could not be read.', $path));
        }

        return $contents;
    }
}
