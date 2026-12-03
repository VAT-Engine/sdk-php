# VAT Engine SDK for PHP

[![Packagist branch: dev-main](https://badgen.net/static/Packagist/dev-main/blue)](https://packagist.org/packages/vat-engine/sdk)
[![Packagist downloads](https://poser.pugx.org/vat-engine/sdk/downloads)](https://packagist.org/packages/vat-engine/sdk)

Call the VAT Engine public CORE API from a server-side PHP application. The Direct SDK provides 55 typed operations across 14 modules for VAT information and calculations, committed supplies, and reporting. Durable Delivery is optional and covers committed supplies and their supported corrections.

| Composer package | Qualified archive version | Purpose |
| --- | --- | --- |
| `vat-engine/sdk` | `0.1.0-RC1` | Direct CORE client |
| `vat-engine/durable` | `0.1.0-alpha.2` | Immutable supply intents and supervised worker |
| `vat-engine/durable-postgres` | `0.1.0-alpha.2` | Reference storage for the application's own database |

[Packagist lists the Direct SDK](https://packagist.org/packages/vat-engine/sdk) as `dev-main`, a moving development branch for evaluation. Tagged releases and the optional packages are pending. To install a qualified build, follow the [local Composer archive installation](https://github.com/VAT-Engine/sdk-php/blob/main/MD/GUIDE.md#install-from-local-archives). Verify the archive checksum supplied with your release candidate. Matching version labels alone do not identify archive bytes.

## Quickstart

Use a security-patched 64-bit PHP 8.3–8.6 runtime that meets the [native transport requirements](https://github.com/VAT-Engine/sdk-php/blob/main/MD/GUIDE.md#runtime-and-transport). In your Composer application, save this as `health.php` and run `php health.php`. The health check is anonymous.

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use VatEngine\Sdk\VatClient;

$response = (new VatClient())->system()->health();
echo $response->status, ' ', $response->data->getStatus(), PHP_EOL;
```

For authenticated calls, inject a server-side key and choose a trusted deployment. Use an independently verified binding when you want strict context protection.

- [Installation, configuration and Direct SDK guide](https://github.com/VAT-Engine/sdk-php/blob/main/MD/GUIDE.md)
- [Complete CORE operation reference](https://github.com/VAT-Engine/sdk-php/blob/main/MD/CORE_API.md)
- [Supply, reporting and integration workflows](https://github.com/VAT-Engine/sdk-php/blob/main/MD/WORKFLOWS.md)
- [Errors, retries and troubleshooting](https://github.com/VAT-Engine/sdk-php/blob/main/MD/TROUBLESHOOTING.md)
- [Durable Delivery](https://github.com/VAT-Engine/sdk-php/tree/main/packages/durable) · [PostgreSQL adapter](https://github.com/VAT-Engine/sdk-php/tree/main/packages/durable-postgres)
- [Executable examples](https://github.com/VAT-Engine/sdk-php/tree/main/examples) · [Contributing](https://github.com/VAT-Engine/sdk-php/blob/main/CONTRIBUTING.md) · [Changelog](CHANGELOG.md) · [Security](SECURITY.md) · [MIT license](LICENSE)
