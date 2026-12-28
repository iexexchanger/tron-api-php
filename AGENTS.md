# TronAPI PHP

## Code and documentation

- Support 64-bit PHP 8.4 and 8.5. Use strict types, native signatures, typed constants, PSR-4 and final readonly classes for immutable data and settings.
- Keep the public 6.x API and the Composer package name stable. Document observable behavior changes in CHANGELOG.md.
- Follow CONTRIBUTING.md for headers and English PHPDoc. Explain caller obligations, side effects, significant errors, protocol defaults and byte representations. Document arrays with precise shapes or generic types.
- Keep services focused. Compose them in Tron, register native routes in Endpoint and share the ApiClient transport. Keep provider-specific fields inside their adapters.

## Protocol and tests

- Verify routes and data types against java-tron, the TRON protocol definitions and the relevant API reference. Preserve decimal strings, provider extensions and original response snapshots.
- Test money, transaction construction, signing, ABI encoding, wire formats and retry behavior before changing them. Use independent reference bytes for protocol tests. Exercise public service methods through isolated transports.
- Keep transaction signing local and explicit. Never automatically retry a broadcast. Use synthetic fixtures and loopback HTTP for the test suite. Do not require live accounts or provider credentials.
- Run composer validate --strict and composer check. The latter runs lint, Pint in check mode, PHPStan at maximum level and PHPUnit. Check both supported Guzzle lines for transport changes.
