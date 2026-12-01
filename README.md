# VAT Engine SDK for PHP

The PHP SDK is for server-side applications using the VAT Engine public CORE API. The Direct client has 55 explicit methods across 14 modules. Optional Durable Delivery has its own acceptance and release. [CORE docs](https://vat-engine.app/docs/)

PHP-04W qualified an exact stock Alpine PHP-FPM and Apache prefork profile alongside the existing supervised Linux CLI profile. PHP-05 qualified the typed CORE facade. Installation instructions will accompany qualified Composer packages.

```php
use VatEngine\Sdk\VatClient;

$client = new VatClient();
$health = $client->system()->health();
echo $health->data->getStatus();
```

For authenticated methods, supply an API key to `VatClient`. To enable strict context, supply a separately verified `TrustedBinding` for the selected deployment. Each method returns `ApiResponse<T>` with its typed result in `data`. [Public CORE method reference](https://github.com/VAT-Engine/sdk-php/blob/main/MD/CORE_API.md)

## Paginate

The following helpers return lazy PHP generators. A single-page method such as `transactions()->list()` remains available for applications that want to manage cursors themselves.

| Collection | Pages with HTTP metadata | Typed records |
| --- | --- | --- |
| Transactions | `transactions()->pages()` | `transactions()->iterate()` |
| Committed supplies | `supplies()->pages()` | `supplies()->iterate()` |
| Customer VAT events | `customerVat()->eventPages()` | `customerVat()->iterateEvents()` |

```php
foreach ($client->transactions()->iterate(['country' => 'DE', 'limit' => 100]) as $transaction) {
    echo $transaction->getGrossAmountMinor(), PHP_EOL;
}
```

Use an authenticated client for these collections. Each generator snapshots the filters, destination and local credential generation when created. In ordinary mode it reads the authenticated context on first iteration and sends its assertion with each page. Strict mode uses the independently enrolled binding and retains the normal strict preflight for each page. The SDK supplies the assertion header in both cases. Rotation to a different key or revocation terminates that scan with `pagination_context_changed`. Start a fresh scan explicitly after verifying the intended context. Use `isCancelled` for cooperative cancellation and `maxPages` to cap a scan (10,000 by default). Repeated cursors fail with `invalid_cursor`. Completion follows each operation's omitted or null cursor rule.

## Download exports

`prepareDownload()` returns the original entity bytes of documented CSV and JSON exports, including locked artifacts, alongside a safe filename suggestion, SHA-256 and byte length. Structured JSON exports also expose their typed `data`. Supply a trusted digest and/or byte length to verify integrity. The following example uses a selected `UnionOSSLockedReturnExportResponse` from the locked-period listing.

```php
$download = $client->reports()->downloadLockedUnionOssExport($record->getId())
    ->prepareDownload($record->getSha256Hex(), $record->getByteSize());

$bytes = $download->bytes();
```

Keep destination paths under application control. Treat `$download->filename` as a display or naming suggestion. The SDK verifies bytes before returning a prepared download and does not write files.

### Response and request limits

| Boundary | Byte limit |
| --- | --- |
| Typed JSON request codec | Fixed 1 MiB (1,048,576 bytes). Oversize inputs fail before dispatch. |
| Typed JSON response codec | Fixed 16 MiB (16,777,216 bytes). Applies to structured exports as well. |
| Transport response body | Defaults to 16 MiB, configurable from 1 byte to 128 MiB (134,217,728 bytes). |

Configure the transport at construction using `new Transport(options: new Options(maxResponseBytes: 32 * 1024 * 1024))` with `VatEngine\Sdk\Transport\Transport` and `VatEngine\Sdk\Transport\Options`. This setting also governs raw CSV and immutable artifact downloads, independent of the two codec limits. The reference adapter applies the cap to encoded body bytes and to decoded bytes when gzip is explicitly enabled. Exports are buffered in memory. Allow headroom for decoding and application processing, and use the smallest limit suitable for the application.

A `diagnostic` observer on `VatClient` receives the phase, operation template and attempt number without keys, context IDs, query values or bodies. Circuit transitions use `circuit_open`, `circuit_half_open` and `circuit_closed` with attempt zero. Agent registration, credential claiming and installing the resulting key remain separate caller actions.

## Errors and runtime upgrades

SDK exceptions expose a stable kind and optional HTTP status. Call `serverCode()`, `serverDetail()`, `requestId()` and `retryAfterSeconds()` deliberately when handling a failure. The detail accessor returns up to 1,024 UTF-8 bytes of single-line text from a valid bounded error envelope, or null when the field is absent or unusable. Server metadata is untrusted and may contain private data. Use the exception kind and status in logs. Escape detail for the intended display context and omit it where disclosure is inappropriate.

On the reference adapter, `curl_unavailable` covers missing ext-curl and unsupported CLI curl prerequisites. `unsupported_web_profile` identifies an installed web runtime that failed qualification. Review [the native upgrade workflow](https://github.com/VAT-Engine/sdk-php/blob/main/MD/NATIVE_RUNTIME_UPDATES.md) before changing packages in an FPM or Apache pool.

- [PHP-00 through PHP-12 implementation plan](https://github.com/VAT-Engine/sdk-php/blob/main/MD/IMPLEMENTATION_PLAN.md)
- [Architecture and compatibility decisions](https://github.com/VAT-Engine/sdk-php/blob/main/MD/ARCHITECTURE.md)
- [Web-SAPI runtime profile](https://github.com/VAT-Engine/sdk-php/blob/main/MD/WEB_SAPI_PROPOSAL.md#php-04w-candidate-profile)
- [CORE contract and offline verification](https://github.com/VAT-Engine/sdk-php/blob/main/contract/README.md)
- [Shared SDK requirements](https://github.com/VAT-Engine/sdk-php/blob/main/MD/SHARED_REQUIREMENTS.md)
- [Changelog](CHANGELOG.md) · [Contributing](https://github.com/VAT-Engine/sdk-php/blob/main/CONTRIBUTING.md) · [Security](SECURITY.md) · [MIT license](LICENSE)
