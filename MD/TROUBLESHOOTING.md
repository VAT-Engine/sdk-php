# PHP SDK troubleshooting

| What you see | Check |
| --- | --- |
| Composer cannot resolve an SDK package | Use the verified local ZIP and its matching package declaration. Direct is listed as `dev-main`. Tagged releases and optional packages are pending. Check PHP width and extensions with `composer check-platform-reqs`. |
| `curl_unavailable` or `unsupported_web_profile` | Check the actual SAPI, ext-curl, libcurl capabilities, runtime profile and [native update procedure](NATIVE_RUNTIME_UPDATES.md). Use a qualified process rather than disabling admission checks. |
| Invalid key, scope or context | Check the account, deployment, data environment and scope against a trusted record. Strict SDK denial prevents the business request; a server-side assertion rejection is a distinct response. |
| `pagination_context_changed` or `invalid_cursor` | Stop the scan. Verify the active binding and start a fresh traversal if appropriate. Leave opaque cursor values unchanged. |
| Oversized result | Check the [codec and transport limits](GUIDE.md#downloads-and-limits), reduce the page size or narrow the export. |
| Export digest or length mismatch | Discard the candidate bytes. Check the trusted record and ensure you requested the same locked export in the correct context. |
| `unknown_outcome` after a Direct mutation | Confirm the original outcome with authorized evidence. Preserve the request's original economic identity and any idempotency key. |
| Durable job needs attention | Inspect the [adapter's operational procedures](../packages/durable-postgres/README.md#operational-recovery-and-retention). Preserve the evidence and keep dependent jobs blocked if acceptance cannot be proven. |

## Errors and diagnostics

Catch `VatEngine\Sdk\Client\ClientException` for client outcomes and inspect stable `kind` and optional HTTP `status`. Use `serverCode()`, `requestId()`, `retryAfterSeconds()` or `serverDetail()` explicitly when needed. Server detail is optional, untrusted single-line text up to 1,024 UTF-8 bytes from a usable error envelope. Escape it for any display and avoid logging or serializing raw server responses. Construction and local input errors may occur before an invocation.

The `diagnostic` observer receives the phase, operation template and attempt number without keys, context IDs, query values or bodies. Circuit notifications use `circuit_open`, `circuit_half_open` and `circuit_closed` with attempt zero. Keep server correlation metadata private where appropriate.

## Attempts and outages

Direct defaults to one SDK attempt and a 30-second invocation deadline. Retry options apply only where the [pinned operation policy](../contract/README.md) and the request prerequisites allow replay. Eligible retries share an invocation deadline and respect backoff, applicable Retry-After and circuit state. The reference adapter dispatches at most once per transport attempt. Strict context preflights are separate HTTP requests. Credential claiming and other mutations without approved replay semantics must not be blindly repeated.

Durable Delivery owns its own persisted budgets and disables nested SDK retries. Unknown remote acceptance requires independent evidence and explicit reconciliation or reviewed continuation. No backend replay TTL is guaranteed. See the [Durable guide](../packages/durable/README.md).
