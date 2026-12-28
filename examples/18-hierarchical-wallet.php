<?php

declare(strict_types=1);

use IEXBase\TronAPI\Crypto\Wallet\DerivationPath;
use IEXBase\TronAPI\Crypto\Wallet\ExtendedKey;
use IEXBase\TronAPI\Crypto\Wallet\HierarchicalWallet;
use IEXBase\TronAPI\Crypto\Wallet\MnemonicPhrase;
use IEXBase\TronAPI\Examples\ExampleEnvironment;

require_once __DIR__ . '/ExampleEnvironment.php';

$configuredMnemonic = ExampleEnvironment::optional('TRON_MNEMONIC');
$passphrase = ExampleEnvironment::exactValue('TRON_PASSPHRASE', '');
$wallet = $configuredMnemonic === null
    ? HierarchicalWallet::generate(passphrase: $passphrase)
    : HierarchicalWallet::fromMnemonic(MnemonicPhrase::parse($configuredMnemonic), $passphrase);
$mnemonic = $wallet->mnemonic();
$firstPath = DerivationPath::tronAccount(account: 0, change: 0, index: 0);
$firstAccount = $wallet->account($firstPath);

// The account xpub can derive the next address without a private key.
$accountXpub = $wallet->accountExtendedPublicKey(0);
$secondWatchOnlyAccount = ExtendedKey::fromBase58($accountXpub)->derivePath('0/1');

$exports = [];
if ($configuredMnemonic === null && $passphrase === '') {
    // Only display recovery material for a disposable wallet created by this demo.
    $exports = [
        'mnemonic' => $mnemonic->export(),
        'entropy' => $mnemonic->exportEntropy(),
        'first_private_key' => $firstAccount->signer()->exportPrivateKey(),
        'first_xprv' => $firstAccount->exportPrivate(),
        'account_xpub' => $accountXpub,
    ];
}

ExampleEnvironment::output([
    ...$exports,
    'word_count' => $mnemonic->wordCount(),
    'first_path' => (string) $firstPath,
    'first_address' => $firstAccount->address(),
    'first_public_key' => $firstAccount->publicKeyHex(),
    'second_watch_only_address' => $secondWatchOnlyAccount->address(),
    'watch_only_has_private_key' => $secondWatchOnlyAccount->hasPrivateKey(),
]);
