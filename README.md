# VAT Engine SDK for PHP

The PHP SDK is for server-side applications using the VAT Engine public CORE API. The Direct client has 55 explicit methods across 14 modules. Optional Durable Delivery has its own acceptance and release. [CORE docs](https://vat-engine.app/docs/)

PHP-04W qualified an exact stock Alpine PHP-FPM and Apache prefork profile alongside the existing supervised Linux CLI profile. PHP-05 adds the typed facade and is awaiting independent acceptance. Installation instructions will accompany qualified Composer packages.

```php
use VatEngine\Sdk\VatClient;

$client = new VatClient();
$health = $client->system()->health();
echo $health->data->getStatus();
```

For authenticated methods, supply an API key to `VatClient`. To enable strict context, supply a separately verified `TrustedBinding` for the selected deployment. Each method returns `ApiResponse<T>` with its typed result in `data`. [Public CORE method reference](https://github.com/VAT-Engine/sdk-php/blob/main/MD/CORE_API.md)

- [PHP-00 through PHP-12 implementation plan](https://github.com/VAT-Engine/sdk-php/blob/main/MD/IMPLEMENTATION_PLAN.md)
- [Architecture and compatibility decisions](https://github.com/VAT-Engine/sdk-php/blob/main/MD/ARCHITECTURE.md)
- [Web-SAPI runtime profile](https://github.com/VAT-Engine/sdk-php/blob/main/MD/WEB_SAPI_PROPOSAL.md#php-04w-candidate-profile)
- [CORE contract and offline verification](https://github.com/VAT-Engine/sdk-php/blob/main/contract/README.md)
- [Shared SDK requirements](https://github.com/VAT-Engine/sdk-php/blob/main/MD/SHARED_REQUIREMENTS.md)
- [Changelog](CHANGELOG.md) · [Contributing](https://github.com/VAT-Engine/sdk-php/blob/main/CONTRIBUTING.md) · [Security](SECURITY.md) · [MIT license](LICENSE)
