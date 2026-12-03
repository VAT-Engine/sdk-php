# PHP SDK guide

- [Install from local archives](#install-from-local-archives)
- [Evaluate the Direct branch from Packagist](#evaluate-the-direct-branch-from-packagist)
- [Runtime and transport](#runtime-and-transport)
- [Authentication and context](#authentication-and-context)
- [Types and financial precision](#types-and-financial-precision)
- [Pagination](#pagination)
- [Downloads and limits](#downloads-and-limits)

## Install from local archives

Use the exact ZIPs and checksums from your approved release handoff. Tagged Packagist releases of these versions are pending. The qualified versions are `vat-engine/sdk@0.1.0-RC1`, `vat-engine/durable@0.1.0-alpha.2`, and `vat-engine/durable-postgres@0.1.0-alpha.2`. Each approval applies to the identified archive bytes.

In a standalone consumer project, first verify the ZIP against the supplied checksum manifest. Add a Composer [package repository](https://getcomposer.org/doc/05-repositories.md#package) to the application. Substitute the absolute ZIP path, and merge entries into an existing manifest carefully.

```json
{
  "require": {
    "vat-engine/sdk": "0.1.0-RC1"
  },
  "repositories": [
    {
      "type": "package",
      "package": {
        "name": "vat-engine/sdk",
        "version": "0.1.0-RC1",
        "type": "library",
        "dist": {
          "type": "zip",
          "url": "file:///absolute/path/vat-engine-sdk-0.1.0-RC1.zip"
        },
        "require": {
          "php": ">=8.3 <8.7",
          "php-64bit": ">=8.3 <8.7",
          "ext-json": "*",
          "ext-pcre": "*"
        },
        "autoload": {
          "psr-4": { "VatEngine\\Sdk\\": "src/" }
        }
      }
    },
    { "packagist.org": false }
  ]
}
```

```sh
COMPOSER_DISABLE_NETWORK=1 composer install --prefer-dist --no-plugins --no-scripts
composer check-platform-reqs
```

The example disables Packagist for a fresh offline project containing only qualified ZIP dependencies. For the optional packages, add their exact versions and ZIPs to the same application's repositories. Copy `name`, `type`, `require` and `autoload` from each verified ZIP's `composer.json`. Require both optional packages at `0.1.0-alpha.2` alongside Direct. See the [executable examples](../examples/README.md).

After the relevant versions are independently confirmed available on Packagist, use normal Composer resolution with the verified versions and review the resulting lockfile. Local package repositories take precedence and should be removed when switching to the verified registry distribution.

## Evaluate the Direct branch from Packagist

[vat-engine/sdk on Packagist](https://packagist.org/packages/vat-engine/sdk) lists `dev-main` for the public GitHub `main` branch. To evaluate it, explicitly opt in from a separate Composer project:

```sh
composer --no-plugins --no-scripts require 'vat-engine/sdk:dev-main' --prefer-dist
composer check-platform-reqs
```

Check the resolved source commit and keep the resulting `composer.lock` for repeatable installs. An update can select a newer commit. The published branch and the checksummed qualified RC ZIP have distinct artifact identities. Continue to use the qualified ZIPs for the exact RC and alpha versions listed above. The two optional packages are pending registry registration.

## Runtime and transport

Direct requires security-patched 64-bit PHP 8.3–8.6 with JSON and PCRE. Composer 2.11.3 is the pinned build tool used for qualification. The cURL reference adapter also requires ext-curl, libcurl 7.87 or later, TLS support, and asynchronous DNS. Gzip is opt-in and requires ext-zlib.

The qualified native profiles include supervised Linux CLI and the exact stock Alpine PHP-FPM and Apache prefork profiles described in the [web-SAPI profile](WEB_SAPI_PROPOSAL.md#php-04w-candidate-profile). Other PHP/SAPI and native-library combinations need qualification. Use a process supervisor to retire CLI workers under long resolver stalls or resource pressure, and follow the [native runtime update procedure](NATIVE_RUNTIME_UPDATES.md) after runtime or native library changes. Both ordinary and strict mode require verified TLS, destination isolation, no automatic redirects and one dispatch per transport attempt.

`new VatClient()` defaults to `https://api.vat-engine.app`. For another authorized target, inject `new Transport(baseUrl: $trustedUrl)`. An injected adapter must satisfy the [transport qualification rules](ARCHITECTURE.md). A generic HTTP client interface alone does not establish those guarantees.

## Authentication and context

Supply an API key from server-side secret storage. In ordinary mode the key selects the context. In strict mode the application independently enrolls the exact base URL, opaque context ID and `Environment` before using any candidate key.

```php
use VatEngine\Sdk\Client\Environment;
use VatEngine\Sdk\Client\TrustedBinding;
use VatEngine\Sdk\Transport\Transport;
use VatEngine\Sdk\VatClient;

$client = new VatClient(
    apiKey: $keyFromSecretStore,
    transport: new Transport(baseUrl: $trustedUrl),
    binding: new TrustedBinding($trustedUrl, $trustedContextId, Environment::Operational),
);
```

The wire environment value `production` means operational **data**. The separately trusted base URL selects the deployment. `Environment::Sandbox` selects isolated sandbox data. Strict mode preflights authenticated operations and supplies `X-VAT-Expected-Context` automatically. The server independently checks that assertion before business handling. Never learn the intended binding from the untrusted candidate key, override the assertion, or use one deployment's credentials on another.

Use the least scope permitted by the endpoint, for example read-only for eligible reads or full for committed supply. `rotateApiKey()` installs a local candidate credential without authenticating it over the network. In strict mode the SDK verifies it against the enrolled binding before the next protected dispatch. `revokeApiKey()` clears it from that client. Use dashboard credential management for remote revocation. Agent onboarding explicitly starts registration, waits for account approval, claims with the private token and installs the key as a separate step. Neither claim tokens nor returned keys belong in logs.

## Types and financial precision

[CORE methods](CORE_API.md) return `ApiResponse<T>` with typed `data`, HTTP `status`, `mediaType`, selected headers and `requestId()`. Use `has('wire_field')` where presence matters. Absent and explicit null may return the same getter value, while false remains false. Some operations accept an associative array or `stdClass` for JSON objects. Use `new stdClass()` for an explicitly empty object and `[]` for a JSON list where a list is expected.

- Use PHP `int` for documented signed int64 fields on 64-bit PHP, including values above JavaScript's safe integer range. Reject overflow before casting and preserve schema-defined decimal strings.
- Supply amounts and basis points follow the field schema. For example, 700 bps represents 7%, and 10000 EUR minor units at scale 2 represents EUR 100.00. Committed record amounts and receipt `event_version` are returned as strings. UUIDs remain strings.
- Preserve exact minor units and currency scale at storage boundaries. Do not use float for money. At a JavaScript boundary, encode an int64 as a decimal string if a browser consumer cannot represent it exactly, then validate and convert at the application boundary.
- Keep source-reported facts, conditional preview calculations, persisted calculations, committed records, and statutory filing readiness distinct.

## Pagination

| Collection | Pages with HTTP metadata | Typed records |
| --- | --- | --- |
| Transactions | `transactions()->pages()` | `transactions()->iterate()` |
| Committed supplies | `supplies()->pages()` | `supplies()->iterate()` |
| Customer VAT events | `customerVat()->eventPages()` | `customerVat()->iterateEvents()` |

```php
foreach ($client->transactions()->iterate(['country' => 'DE', 'limit' => 100], maxPages: 20) as $record) {
    echo $record->getGrossAmountMinor(), PHP_EOL;
}
```

Generators are lazy. Each snapshots filters, destination and local credential generation. Ordinary mode captures the authenticated context on first iteration and asserts it with each page. Strict mode retains its enrolled binding and preflight. Rotation to a different key or revocation terminates the scan with `pagination_context_changed`. Start a fresh scan after verifying the intended context. Use `isCancelled` for cooperative cancellation and `maxPages` for a bound (default 10,000). Cursors are opaque; repeated cursors fail with `invalid_cursor`. Completion follows the operation's omitted or null cursor rule.

## Downloads and limits

Use `prepareDownload()` for documented CSV, structured JSON exports and locked artifacts. It returns original entity bytes, a safe filename suggestion, SHA-256 and length. Documented structured JSON also has typed data. Use the supported media type or `data` type to select how to consume the response.

```php
$download = $client->reports()->downloadLockedUnionOssExport($record->getId())
    ->prepareDownload($record->getSha256Hex(), $record->getByteSize());
$bytes = $download->bytes();
```

The locked export identifier is already an exact positive int64. Use trusted digest and length from the same authorized record, keep file paths under application control, and preserve the original bytes. The SDK performs no file writes.

| Boundary | Limit |
| --- | --- |
| Typed JSON request codec | Fixed 1 MiB. Oversize input fails before dispatch. |
| Typed JSON response codec | Fixed 16 MiB, including typed structured exports. |
| Transport response body | Defaults to 16 MiB. Configurable from 1 byte to 128 MiB at transport construction. |

Use `new Transport(options: new Options(maxResponseBytes: 32 * 1024 * 1024))` with `VatEngine\Sdk\Transport\Options` when needed. The reference adapter applies the cap to encoded bytes and to decoded bytes with gzip enabled. CSV and immutable downloads use the transport cap, and all exports are buffered. Size the application memory budget for decoding and processing beyond the body limit.

See [workflows](WORKFLOWS.md) and [troubleshooting](TROUBLESHOOTING.md).
