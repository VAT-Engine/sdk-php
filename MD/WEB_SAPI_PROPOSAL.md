# Direct SDK web-SAPI resolver qualification proposal

**Status** · PHP-04W is a mandatory Gate A prerequisite and must be accepted before PHP-05. The candidate uses the stock Alpine package combination below. The feasibility experiment and original design are retained for comparison. PHP-04's supervised Linux CLI profile was accepted separately.

## PHP-04W candidate profile

| Component | Tested combination |
| --- | --- |
| OS and ABI | Alpine 3.24.4, Linux x86-64, musl |
| PHP and ext-curl | Alpine PHP 8.5.13-r0, 64-bit, NTS, with `php85-curl` from the same package release |
| Native resolver and TLS | Alpine libcurl 8.23.0-r0 with ordinary c-ares resolution, c-ares 1.34.9-r0 and OpenSSL 3.5.9 |
| PHP-FPM | `php85-fpm`, `fpm-fcgi`, reusable processes, tested with two static workers |
| Apache | Alpine Apache 2.4.71-r0 with `php85-apache2`, `apache2handler`, prefork, tested with two reusable children |

Use the stock distribution packages and a bounded host worker pool. Set FPM `pm.max_children` or Apache `MaxRequestWorkers` for the deployment. Ensure graceful worker replacement and budget enough time at the application and web-server layers for the SDK deadline. Keep procfs readable for these workers and allow read access to the actual mapped extension and resolver library files. Use the supported system DNS and trust configuration. [FPM process settings](https://www.php.net/manual/en/install.fpm.configuration.php) · [Apache prefork](https://httpd.apache.org/docs/2.4/mod/prefork.html) · [Alpine libcurl packaging](https://github.com/alpinelinux/aports/blob/b92ab102bb2a752ea3f69911889ebd462b801121/main/curl/APKBUILD)

The adapter checks PHP version, SAPI, thread-safety mode and libcurl's reported capabilities. It verifies the executable mappings of Alpine's ext-curl, libcurl and c-ares against the reviewed SHA-256 digests, including device and inode consistency. The result is cached for the current web request. The check assumes a trusted host and package installation. An unknown, inaccessible, multiple, or replaced mapping rejects the web profile before DNS or HTTP. Restart workers after native library upgrades and requalify changed builds. Keep the host security-patched. An unreviewed compatibility update requires the supported CLI path until its installed web behavior is validated. [PHP runtime curl metadata](https://www.php.net/manual/en/function.curl-version.php) · [libcurl resolver metadata](https://curl.se/libcurl/c/curl_version_info.html)

Each web attempt uses one easy handle in a private multi session with its existing connection and total deadline. The PHP loop polls the invocation between I/O waits of up to 50 ms because the native progress callback can remain idle throughout DNS resolution. Cancellation is cooperative and actual elapsed time depends on PHP scheduling and the native operation in progress. The adapter removes the handle on each exit and uses normal c-ares cleanup. The PHP-04 client still owns the single-active-attempt guard, all strict preflights and retries. [PHP multi wait](https://www.php.net/manual/en/function.curl-multi-select.php) · [libcurl handle removal](https://curl.se/libcurl/c/curl_multi_remove_handle.html)

Stock Debian PHP web images with ordinary threaded DNS need a separate qualification. The existing CLI guard counts outstanding invocations across calls, while PHP request teardown resets userland state on FPM and Apache. A supervised CLI deployment retains that bound. An in-process custom adapter, static address mapping, changing resolver integration, Apache worker/event with mod_php, alternative architectures and patched native binaries need their own evidence. A caller capability flag and generic asynchronous DNS are insufficient to qualify cleanup. The web profile uses system c-ares through libcurl and adds no Composer runtime dependency.

### Installed qualification

From the SDK root, build the test image and run each profile. The runner installs the Composer archive as a standalone offline consumer. The DNS and TLS peers listen on loopback in a disposable container.

```sh
docker build --tag vat-sdk-web-sapi tests/support/web-sapi
for profile in fpm apache mismatched; do
  docker run --rm --network none --volume "${PWD}:/sdk:ro" vat-sdk-web-sapi \
    python3 /sdk/tests/support/web-sapi/run.py "$profile" || exit
done
docker build --target threaded --tag vat-sdk-web-sapi-threaded tests/support/web-sapi
docker run --rm --network none --volume "${PWD}:/sdk:ro" vat-sdk-web-sapi-threaded \
  python3 /sdk/tests/support/web-sapi/run.py threaded
```

The probe exercises successive stalls across reused workers, two concurrent requests, connection and logical deadlines, live cancellation, retry cleanup and recovery. It inspects actual DNS and HTTPS observations, process RSS and anonymous memory, threads, open descriptors and sockets before and after each request. The controlled peer verifies exact request bytes, strict preflight, the same-request assertion, zero business dispatch on preflight failure, lost-response behavior, single-attempt dispatch, explicit retry, the independent 30-second mutation replay cutoff and sanitized diagnostics. The TLS tests cover address rotation, CNAME, IPv4/IPv6, certificate trust, hostname verification and an authenticated redirect. The negative profiles exercise a changed libcurl file with the same version metadata and the stock Debian PHP-FPM image with threaded asynchronous DNS. Both require rejection before lookup or dispatch.

The local installed run observed 60 requests per SAPI across two reused workers. For the 200 ms connection and 220 ms logical DNS deadline cases, measured elapsed times were 206–211 ms and 224–230 ms. With cancellation requested 50 ms into the call, the six stalls per SAPI returned in 82–87 ms. Each active cancellation sample contained an additional DNS socket, with the original socket count and one thread restored after return. Observed per-worker RSS spread stayed below 3.4 MiB and anonymous memory spread below 2.3 MiB during the run, including first use of strict context decoding. The controlled 30-second replay test spent just over 30 seconds in preflight, sent one POST and preserved `unknown_outcome` without retry. These measurements describe the tested worker pools and deployment combinations.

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
