# Direct SDK web-SAPI resolver qualification proposal

**Status** · Proposed Gate A prerequisite. PHP-04 retains the accepted supervised Linux CLI path and its eight-slot process-lifetime ceiling. Direct PHP-FPM and Apache support requires a separately reviewed transport profile. It remains a Direct SDK compatibility objective for Magento, WooCommerce, Sylius and ordinary PHP applications.

## Proposed admission boundary

Select admission from the **qualified transport and worker profile**. Keep the existing guard for a threaded libcurl resolver, with one active invocation and the eight-slot worker ceiling. Its state must outlive a logical invocation and every client object. PHP starts and shuts down each web request separately, even in a reused worker. PHP userland static state cannot carry this ceiling across web requests. [PHP request lifecycle](https://wiki.php.net/internals/extensions) · [FPM process configuration](https://www.php.net/manual/en/install.fpm.configuration.php)

Prefer a separately qualified in-process c-ares/libcurl profile for compatible FPM and Apache deployments. Use a security-patched, supported libcurl build that uses c-ares for its ordinary lookups and is ABI-compatible with ext-curl. Prove that all DNS work and its sockets are cleaned up on return, including deadline and cancellation exits. The qualified adapter may use request-scoped admission only after that guarantee is established. Bound simultaneous attempts per worker execution context and bound the web worker pool through the host's normal configuration. This profile needs no helper process or separate service. Keep c-ares optional and leave transport selection explicit. [libcurl resolver selection](https://curl.se/docs/faq.html#How_does_libcurl_resolve_hostnames) · [c-ares cancellation](https://c-ares.org/docs/ares_cancel.html)

Check the actual runtime build and supported SAPI rather than trusting a Boolean caller option or the generic AsynchDNS signal. Some libcurl builds use c-ares for HTTPS resource records and threads for normal name lookups. A future selection mechanism must recognize the reviewed ordinary resolver mode and fail closed for an unknown or mismatched build. [libcurl feature reporting](https://curl.se/libcurl/c/curl_version_info.html)

An explicitly supplied adapter can qualify on the same terms when it independently establishes bounded DNS cleanup, a single HTTP dispatch and the SDK's transport security invariants. A separately managed, bounded address resolver used with libcurl's `CURLOPT_RESOLVE` is one candidate if it preserves the original authority, TLS name and port and safely handles address rotation. That workflow needs independent DNS, freshness and cleanup evidence. PSR-18 conformance alone provides no resolver or replay guarantees. [libcurl CURLOPT_RESOLVE](https://curl.se/libcurl/c/CURLOPT_RESOLVE.html) · [PSR-18](https://www.php-fig.org/psr/psr-18/)

Stock threaded web workers remain a separate qualification case. A one-request FPM worker lifecycle with a per-request admission guard could be evaluated for hosts controlling their own pool. It requires evidence that exited workers and their native resolver work cannot overlap replacement without bounds. An Apache per-connection cap cannot establish that property across keep-alive requests. This option is separate from the proposed reusable-worker c-ares profile. [FPM process configuration](https://www.php.net/manual/en/install.fpm.configuration.php) · [Apache MPM directives](https://httpd.apache.org/docs/2.4/mod/mpm_common.html#maxconnectionsperchild)

## Controlled feasibility evidence

Run this development-only probe from the SDK root. Build downloads are limited to public tooling and a verified libcurl source archive. The test container uses only loopback.

```sh
docker build -t vat-sdk-php-web-sapi-probe tests/support/web-sapi-feasibility
docker run --rm --network none vat-sdk-php-web-sapi-probe
```

The probe reuses one PHP-FPM 8.5 worker with one child and a test-only libcurl 8.14.1 c-ares build. It calls a controlled UDP resolver which drops or answers queries for a synthetic hostname. It observes 24 DNS connection deadlines, six cooperative cancellations and four successful verified HTTPS requests covering warmup and the three recoveries. The process-wide identity stays the same and a userland static initialized by the script reports its first invocation on each FastCGI request. Threads and file descriptors return to their baseline after each operation. The negative requests do not reach the TLS peer. The trace logs each timing and resource sample.

The reproduced run used PHP 8.5.13, libcurl 8.14.1 and c-ares 1.34.9. The 200 ms deadline cases returned in 200.3–201.8 ms and the cancellation cases in 1000.9–1001.7 ms. The same worker sampled one thread and seven descriptors after warmup and at the end. Resident memory was 20,596 KiB after the first successful request and 21,100 KiB after the final recovery.

This exercises native ext-curl in FPM to establish feasibility. The SDK's PHP-04 admission guard remains active. Gate A qualification must exercise the actual installed SDK under a production-matched PHP/ext-curl/libcurl build. The probe's cooperative progress callback can fire around a second after it becomes eligible while DNS is idle. Set the supported cancellation and deadline claims from measured behavior in the final profile.

## Gate A acceptance criteria

1. Reproduce the profile from an auditable security-patched PHP/ext-curl/libcurl build. Verify the actual ordinary resolver, dynamic library identity and PHP SAPI. Test rejection of unknown, false and hybrid capability claims.
2. Qualify installed SDK consumers in reused FPM workers and the supported Apache handler/MPM configurations. Cover sustained and concurrent DNS outages across requests, live cancellation, resolver recovery, worker reuse and controlled replacement. Observe native threads, DNS sockets, descriptors and resident memory against a warmed baseline. Teach the supported profile to refuse admission when its cleanup guarantee cannot be established.
3. Prove that the selected admission gate covers preflight, primary dispatch, retries and recovery probes. Verify whole-invocation and replay bounds, strict zero-business-dispatch on failed preflight, credential isolation and exact request identity.
4. Qualify TLS and destination handling with address rotation, CNAME, IPv4/IPv6, negative lookup and trust controls. Verify zero mutation redispatch, no redirects and sanitized diagnostics. Preserve existing CLI DNS lifecycle/admission evidence and packages.
5. Publish the exact supported combinations, host configuration and known limits. Obtain independent acceptance of the in-process web profile before claiming it in a Gate A release.
