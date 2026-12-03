# PHP SDK workflows

Use the [Direct guide](GUIDE.md) for installation and binding. Refer to the [exact PHP signatures and access table](CORE_API.md) before choosing an operation.

## From preview to recorded activity

1. Read source data with `information()->lookupVat()` or resolve classification with `information()->resolveTaxClass()`. Use the intended source option and explicit facts with `information()->previewVat()`. Respect conditions, unknowns and warnings. An informational preview establishes neither legal applicability nor filing readiness.
2. Use `vat()->calculateAndPersist()` for an application-authorized saved calculation. Retain the original request and stable `Idempotency-Key` for approved exact replay. Server provenance and formal evidence replay eligibility are distinct from REST idempotency.
3. For an actual business event, submit authorized transaction-time facts with `supplies()->commit()`. A commit records the revision and admits processing. Review the resulting processing and filing readiness separately. Sandbox cannot perform operational filing writes.

## Build a committed supply identity

Use the same stable Source Profile, normalized external order and line IDs, event type and revision for an exact repeat. Preserve the request's original economic facts and any explicit event reference. The backend trims `external_order_id`, `external_line_id` and optional `external_event_id` using Go-compatible Unicode whitespace. Length is up to 160 UTF-8 bytes **after** normalization. Required references must remain nonempty. An effectively empty optional event reference is treated as absent. Validate input with the SDK before persisting a dispatchable intent. [Pinned contract](../contract/README.md)

A separate refund or supported correction has its own identity and references the original sale UUID. In Durable Delivery, capture a correction against the original local sale job identity so the worker can resolve the verified remote receipt. Changed bodies or anchors conflict with retained identity. Do not increment a revision merely to recover a lost acknowledgement.

## Choose a delivery pattern

- Use Direct for request/response work such as lookups, conditional previews, reporting and exports. Decide where to store the request identity and reconcile `unknown_outcome` before automating writes.
- Use [Durable Delivery](../packages/durable/README.md) for CORE committed supplies and supported corrections that should survive process restarts. Capture facts once, enqueue in the application's qualifying transaction or relay from a committed outbox, and supervise workers separately. When local COMMIT is uncertain, use the same intent and authoritative store to recover the existing queue ID.
- For outages or restored storage, use the [adapter operational guide](../packages/durable-postgres/README.md#operational-recovery-and-retention). Review receipts and charged permits with independent evidence. Keep incomplete dependencies blocked until resolved. Constrain any explicit continuation to its reviewed scope and deadline.

## Framework integration patterns

These patterns are implemented by the consuming application. Validate your own hosting, persistence and callback semantics. The SDK provides PHP libraries and examples, with no bundled Magento, WooCommerce or Sylius modules.

| Application | Capture point and delivery |
| --- | --- |
| Standalone PHP | Map the authorized merchant event to a CORE payload at commit time. A short transaction can persist the merchant event and `enqueueWithin()` together when both use the same qualified PostgreSQL connection. Use a supervised worker for delivery. |
| Magento Open Source or Adobe Commerce | Put the mapping and outbox integration in an extension service injected into a merchant workflow or observer. Establish the exact order or credit-memo event and persistence boundary. If the commerce store is separate, persist the immutable intent in its own durable outbox, then relay it to the application-owned queue. |
| WooCommerce | Read orders and refunds through WooCommerce order APIs so capture works with the configured store, including HPOS. Establish which finalized event the application journals and how it finds missed or duplicate notifications. A hook alone does not establish a shared PostgreSQL transaction. Relay a durable journal entry outside the storefront request. |
| Sylius | Put mapping in an application service for the approved order or refund transition. If the shop controls the same qualified PDO transaction, enqueue before commit with the agreed bounds. Otherwise capture a durable outbox record at the merchant boundary and relay after commit. Dispatch SDK work from a supervised process or queue worker with the qualified runtime. |

Keep precise amounts and currency scale, original event references, historical countries and source facts at capture time. Leave unknown facts unknown and resolve the prerequisite before dispatch. The [executable helper examples](../examples/README.md) can be used without adopting a commerce framework.

- [Adobe Commerce events and observers](https://developer.adobe.com/commerce/php/development/components/events-and-observers/)
- [WooCommerce HPOS extension guidance](https://developer.woocommerce.com/docs/features/orders/high-performance-order-storage/recipe-book/)

## Reporting and exports

Use the relevant authorized reporting methods and preserve the business stage in the application. Conditional previews, accountant reports and locked artifacts have distinct purposes. Pass a locked export record's exact ID and verify both its original SHA-256 and length before storing the bytes. A locked return or export does not by itself establish statutory filing authority. See [downloads and limits](GUIDE.md#downloads-and-limits).
