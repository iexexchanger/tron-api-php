# TronAPI 6.0 examples

The examples are executable PHP files built against the public TronAPI 6.0 API.
Run `composer install` in the project root before using them.

Public-network examples use Shasta by default. Select another network and add a
TronGrid key when required:

```bash
export TRON_NETWORK=shasta
export TRON_API_KEY=your-api-key
```

`TRON_NETWORK` accepts `mainnet`, `shasta`, or `nile`. Native services do not
require TronGrid: example 03 shows independently configured FullNode,
SolidityNode, indexer, and JSON-RPC endpoints.

## Local key examples

Run these examples offline with no wallet settings. Each run creates a fresh
demo account and prints its keys as JSON. **Never fund these addresses or
use the printed keys in an application.**

```bash
php examples/01-addresses-and-amounts.php
php examples/18-hierarchical-wallet.php
php examples/19-message-signature.php
```

- **01** prints `account.private_key`, the corresponding public key, three
  address representations and exact amounts in sun and TRX.
- **18** prints the BIP-39 `mnemonic` and its hexadecimal `entropy`. The first
  key pair and `first_xprv` belong to `m/44'/195'/0'/0/0`. The `account_xpub`
  belongs to `m/44'/195'/0'` and derives `0/1` for a second, watch-only address.
- **19** prints the generated `private_key`, signs a message and recovers the
  address from the signature. Compare `address` with `recovered_address`.

To check the exports from example 18, save this snippet as `restore-demo.php`
in the project root. It restores the first address from both the entropy and
the extended private key. The account xpub reproduces the second address.

```php
<?php

declare(strict_types=1);

use IEXBase\TronAPI\Crypto\Wallet\ExtendedKey;
use IEXBase\TronAPI\Crypto\Wallet\HierarchicalWallet;
use IEXBase\TronAPI\Crypto\Wallet\MnemonicPhrase;

require __DIR__ . '/vendor/autoload.php';

$demo = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (!isset($demo['entropy'])) {
    throw new RuntimeException('Run example 18 without TRON_MNEMONIC or TRON_PASSPHRASE.');
}

$phrase = MnemonicPhrase::fromEntropy($demo['entropy']);
$wallet = HierarchicalWallet::fromMnemonic($phrase);
$first = $wallet->address($demo['first_path']);
$sameAddress = ExtendedKey::fromBase58($demo['first_xprv'])->address();
$second = ExtendedKey::fromBase58($demo['account_xpub'])->derivePath('0/1')->address();

var_dump(
    $phrase->export() === $demo['mnemonic'],
    $first->toBase58() === $demo['first_address'],
    $first->equals($sameAddress),
    $second->toBase58() === $demo['second_watch_only_address'],
);
```

Pipe the generated JSON directly to the snippet. Expect four `bool(true)` lines.

```bash
php examples/18-hierarchical-wallet.php | php restore-demo.php
```

To restore a wallet, set `TRON_MNEMONIC` and optionally `TRON_PASSPHRASE`.
Example 18 omits all five export fields when a mnemonic or a nonempty
passphrase is supplied. Example 19 signs with `TRON_PRIVATE_KEY` when supplied
and omits that key from the output. Spaces in `TRON_PASSPHRASE` and
`TRON_MESSAGE` are significant.

## Balances

Read an activated account's exact TRX balance, TRC-10 atomic balances,
Bandwidth, Energy resources, node state, and current network prices:

```bash
TRON_ADDRESS=T... php examples/02-account-block-and-network.php
```

Read complete TRC-20 metadata and an account balance:

```bash
TRON_ADDRESS=T... \
TRON_CONTRACT=T... \
php examples/08-read-trc20-token.php
```

Set `TRON_SPENDER` to include the account-to-spender allowance in the same
result.

Read TRC-20, TRC-721, and TRC-1155 balances and metadata together:

```bash
TRON_ADDRESS=T... \
TRON_TRC20_CONTRACT=T... \
TRON_TRC721_CONTRACT=T... \
TRON_TRC721_TOKEN_ID=1 \
TRON_TRC1155_CONTRACT=T... \
TRON_TRC1155_TOKEN_ID=1 \
php examples/12-work-with-tokens.php
```

Only the contract variables for the token standards being queried are required.
TRC-10 metadata, precision-aware balance, and transfer construction are shown
in example 06.

## Getting transactions

Read confirmed native, TRC-20, and internal transactions for an account through
the configured provider-neutral history adapter:

```bash
TRON_ADDRESS=T... php examples/13-get-transactions.php
```

Set `TRON_PAGE_LIMIT` and the endpoint-specific `TRON_TRANSACTION_CURSOR`,
`TRON_TRC20_CURSOR`, or `TRON_INTERNAL_CURSOR` values to continue a result set.
Opaque cursors returned by one endpoint must not be reused for another endpoint.

Set a transaction ID to retrieve the confirmed native transaction, its receipt,
and its indexed internal transactions in the same result:

```bash
TRON_TRANSACTION_ID=0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef \
php examples/13-get-transactions.php
```

## Sending transactions

Transaction examples read private keys only from environment variables. They
always build and sign locally, but do not broadcast unless
`TRON_BROADCAST=1` is explicitly set.

```bash
TRON_PRIVATE_KEY=... \
TRON_RECIPIENT=T... \
TRON_AMOUNT=1.25 \
php examples/04-send-trx-transaction.php
```

Each execution constructs a new transaction and may produce a different ID.
Set the flag on the intended run to broadcast it.

```bash
TRON_BROADCAST=1 \
TRON_PRIVATE_KEY=... \
TRON_RECIPIENT=T... \
TRON_AMOUNT=1.25 \
php examples/04-send-trx-transaction.php
```

The SDK does not retry a broadcast after a transport failure. Check the
original transaction ID with example 13 before deciding what to do next.
Rerunning a transfer can create a second payment.

Build, sign, and optionally broadcast a TRC-20 token transfer with an exact
token amount and an explicit TRX fee limit:

```bash
TRON_BROADCAST=1 \
TRON_PRIVATE_KEY=... \
TRON_CONTRACT=T... \
TRON_RECIPIENT=T... \
TRON_TOKEN_AMOUNT=25.5 \
TRON_FEE_LIMIT=100 \
php examples/09-send-trc20-transaction.php
```

## Complete example map

| File | Demonstrates |
| --- | --- |
| `01-addresses-and-amounts.php` | Generated private and public keys, Base58/hex addresses, exact TRX/sun |
| `02-account-block-and-network.php` | TRX/TRC-10 balances, account resources, blocks, node and chain prices |
| `03-custom-node-topology.php` | Independent FullNode, SolidityNode, indexer, JSON-RPC and role-specific authentication |
| `04-send-trx-transaction.php` | Verified TRX transfer, memo, Bandwidth estimate, local signature, optional broadcast |
| `05-multisignature.php` | Permission-aware multi-signature collection and weight |
| `06-trc10.php` | TRC-10 metadata, exact balance, amount precision and transfer |
| `07-stake-2.php` | Stake 2.0 resource queries and Energy staking |
| `08-read-trc20-token.php` | TRC-20 metadata, total supply, balance and optional allowance |
| `09-send-trc20-transaction.php` | TRC-20 transfer with exact token amount, fee limit, memo and optional broadcast |
| `10-contract-deployment.php` | ABI/bytecode deployment and predicted contract address |
| `11-abi-and-events.php` | Function calldata and confirmed receipt-event decoding |
| `12-work-with-tokens.php` | Optional TRC-20, TRC-721 and TRC-1155 metadata, ownership and balances |
| `13-get-transactions.php` | Native, TRC-20 and internal history, cursor pagination, transaction, receipt and execution status |
| `14-json-rpc.php` | TRON JSON-RPC node accounts, chain, block, balance and code reads |
| `15-witnesses-and-governance.php` | Super Representatives, proposals and maintenance time |
| `16-native-exchange-and-market.php` | Native exchange list, market pairs, orders and prices |
| `17-low-level-endpoints.php` | Typed low-level access and active shielded TRC-20 routes |
| `18-hierarchical-wallet.php` | Mnemonic, entropy, BIP-44 path, key pair, xprv, xpub and watch-only derivation |
| `19-message-signature.php` | Demo key export and TronWeb-compatible Message Signature V2 sign/recover/verify |

Each script validates required values and throws a descriptive exception when
an environment variable, address, response field, or node capability is
invalid. Amounts are strings or exact value objects; examples never use floats
for TRX or token quantities.
