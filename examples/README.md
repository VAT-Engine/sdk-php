# PHP SDK integration examples

Install the [verified Composer archives](../MD/GUIDE.md#install-from-local-archives) in a separate application. Copy `health.php` next to that application's `vendor/` and run `php health.php` from a qualified CLI process. It sends one anonymous health request to the SDK's default deployment.

Load `workflows.php` from the application after Composer's autoloader. Its helpers cover trusted binding, bounded pagination, verified locked exports, and explicit caller-authorized calculation and supply writes. Use the same input and original identity for any approved replay. Consult the [CORE reference](../MD/CORE_API.md) for request schemas and credential roles. The [synthetic contract fixtures](../contract/fixtures/README.md) are starting points for offline tests. Authentication and business writes require your own valid binding, credentials, data and authorization.

For an opt-in Durable application, load `outbox.php` after installing [both optional packages](../packages/durable/README.md). `enqueueWithinMerchantTransaction()` uses the caller's existing qualifying PostgreSQL transaction. `relayCommittedIntent()` takes an immutable intent from a separate committed outbox. The application supplies the connection, migration, binding enrollment, commit or rollback handling, and any outbox acknowledgement. See the [PostgreSQL adapter guide](../packages/durable-postgres/README.md#atomic-merchant-outbox) for the transaction example and recovery procedure.

The helper files perform no network or database work on import. The [framework integration patterns](../MD/WORKFLOWS.md#framework-integration-patterns) describe where an application can call these helpers.
