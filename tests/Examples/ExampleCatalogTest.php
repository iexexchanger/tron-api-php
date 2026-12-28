<?php

declare(strict_types=1);

/**
 * TronAPI 6.0
 *
 * Copyright (c) 2018-2026 iEXBase.
 *
 * @author  Shamsudin Serderov
 * @license https://github.com/iexexchanger/tron-api-php/blob/6.x/LICENSE MIT License
 * @link    https://github.com/iexexchanger/tron-api-php
 */

namespace IEXBase\TronAPI\Tests\Examples;

use IEXBase\TronAPI\Crypto\LocalPrivateKeySigner;
use IEXBase\TronAPI\Crypto\Wallet\HierarchicalWallet;
use IEXBase\TronAPI\Crypto\Wallet\MnemonicPhrase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Verifies that executable examples remain discoverable and use the current public API.
 */
#[CoversNothing]
final class ExampleCatalogTest extends TestCase
{
    /**
     * Checks that the exported demo keys control the displayed and recovered addresses.
     */
    public function testGeneratedKeysMatchTheExampleAddresses(): void
    {
        $addresses = $this->runLocalExample('01-addresses-and-amounts');
        self::assertIsArray($addresses['account']);
        $account = $addresses['account'];
        self::assertIsString($account['private_key']);
        $signer = new LocalPrivateKeySigner($account['private_key']);
        self::assertSame($signer->address()->toBase58(), $account['base58_address']);
        self::assertSame($signer->publicKeyHex(), $account['public_key']);
        self::assertTrue($account['round_trip_matches']);

        $signature = $this->runLocalExample('19-message-signature');
        self::assertIsString($signature['private_key']);
        $messageSigner = new LocalPrivateKeySigner($signature['private_key']);
        self::assertSame($messageSigner->address()->toBase58(), $signature['recovered_address']);
        self::assertSame("  example\n", $signature['message']);
        self::assertTrue($signature['verified']);
    }

    /**
     * Restores the demo wallet and verifies both the private and watch-only derivations.
     */
    public function testGeneratedWalletExportsDescribeTheSameWallet(): void
    {
        $output = $this->runLocalExample('18-hierarchical-wallet');
        self::assertIsString($output['mnemonic']);
        $phrase = MnemonicPhrase::parse($output['mnemonic']);
        self::assertSame($phrase->exportEntropy(), $output['entropy']);
        self::assertSame($phrase->wordCount(), $output['word_count']);

        $wallet = HierarchicalWallet::fromMnemonic($phrase);
        $first = $wallet->account();
        self::assertSame("m/44'/195'/0'/0/0", $output['first_path']);
        self::assertSame($first->address()->toBase58(), $output['first_address']);
        self::assertSame($first->signer()->exportPrivateKey(), $output['first_private_key']);
        self::assertSame($first->publicKeyHex(), $output['first_public_key']);
        self::assertSame($first->exportPrivate(), $output['first_xprv']);
        self::assertSame($wallet->accountExtendedPublicKey(), $output['account_xpub']);
        self::assertSame($wallet->address("m/44'/195'/0'/0/1")->toBase58(), $output['second_watch_only_address']);
        self::assertFalse($output['watch_only_has_private_key']);
    }

    /**
     * Exercises the configured paths with synthetic inputs, including a whitespace passphrase.
     */
    public function testConfiguredWalletAndSignerKeepTheirExportsPrivate(): void
    {
        $phrase = MnemonicPhrase::fromEntropy(str_repeat('0', 32));
        $restored = $this->runLocalExample('18-hierarchical-wallet', ['TRON_MNEMONIC' => $phrase->export()]);
        self::assertSame('TUEZSdKsoDHQMeZwihtdoBiN46zxhGWYdH', $restored['first_address']);
        $withPassphrase = $this->runLocalExample('18-hierarchical-wallet', ['TRON_PASSPHRASE' => ' ']);
        foreach ([$restored, $withPassphrase] as $wallet) {
            foreach (['mnemonic', 'entropy', 'first_private_key', 'first_xprv', 'account_xpub'] as $field) {
                self::assertArrayNotHasKey($field, $wallet);
            }
        }

        $signature = $this->runLocalExample('19-message-signature', ['TRON_PRIVATE_KEY' => str_repeat('0', 63) . '1']);
        self::assertArrayNotHasKey('private_key', $signature);
        self::assertSame('TMVQGm1qAQYVdetCeGRRkTWYYrLXuHK2HC', $signature['recovered_address']);
        self::assertTrue($signature['verified']);
    }

    /**
     * Executes local examples without inheriting the caller's wallet configuration.
     *
     * @param array<string, string> $environment Synthetic inputs for this run.
     * @return array<mixed> Decoded JSON output of one example.
     */
    private function runLocalExample(string $name, array $environment = []): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/examples/' . $name . '.php'],
            [1 => ['pipe', 'w'], 2 => STDERR],
            $pipes,
            null,
            $environment + ['TRON_MESSAGE' => "  example\n"],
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
