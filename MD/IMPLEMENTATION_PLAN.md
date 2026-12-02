# PHP SDK implementation plan

## Status and source

PHP-00 through PHP-11, including PHP-04W, are complete within their reviewed scopes. Direct PHP Gate A is accepted for the pinned CORE release scope. PHP-12 prepares local and hosted evidence for Gate B. Each gate has separate acceptance and release decisions.

The public CORE baseline is API 1.0.0, 55 operations on 51 paths and 14 logical SDK modules. The published OpenAPI was checked on 30 November 2026 against SHA-256 `d77c47d69b3bc81b1e169265e12b0d3304e8cef40865b2f0f90432242326e127`. Use the neutral bundle, policy, fixture bytes and standalone verification tooling from the accepted JavaScript source at `2e7765abd7c7acc9a70d558ba9fc7eeb2796d943`. Its durable v1 compatibility identity `55486627750498566b07bfb09941ffaea5772fe06657879ce6793c86f8d0502e` is separate. PHP verifies and accepts its own packages and hosted behavior. [Published OpenAPI](https://vat-engine.app/openapi.yaml) · [Approved bundle](https://github.com/VAT-Engine/sdk-js/tree/2e7765abd7c7acc9a70d558ba9fc7eeb2796d943/contract) · [JS plan and evidence](https://github.com/VAT-Engine/sdk-js/blob/2e7765abd7c7acc9a70d558ba9fc7eeb2796d943/MD/IMPLEMENTATION_PLAN.md)

The PHP SDK start supersedes the earlier deferral. Existing classification mapping, the automatic resolver and informational VAT treatment are available within applicable CORE capabilities. Governed confirmation, formal legal assurance, authority-backed actions and unfinished commerce integrations are outside these gates. Keep source information, conditional previews, operational calculations, committed supplies and filing readiness distinct. SDKs preserve backend decisions and business restrictions. Track newly discovered backend limitations separately and gate the SDK only where a limitation affects the pinned contract or required acceptance.

## Common verification and review

- Every milestone records the source revision, exact pins, affected behavior, test results and outstanding dependencies. Independent review examines the exact tree, applicable CI and reproducible evidence before acceptance. Stop at each owner's authorization boundary.
- SDK development and CI use published artifacts and synthetic fixtures. Public source, dist and clean consumers function without another repository, credentials, or live backend access. Test hosted writes on separately approved, isolated QA identities and environments. Keep credentials and operational evidence private.
- Use PHPUnit 12.5 and PHPStan 2.x as the initial direction. Evaluate a focused PHP-CS-Fixer or PHPCS configuration. Use locked dev tooling, lint, `composer validate --strict`, `composer audit`, `check-platform-reqs`, and static security analysis with an available PHP-aware tool such as Psalm taint analysis or Semgrep. Review the maintenance and PHP 8.6 support of exact tool versions in PHP-02. Run advisories separately from the deterministic offline contract checks. Review relevant findings and keep package scripts and plugins disabled unless explicitly required and approved. [PHPUnit supported versions](https://phpunit.de/supported-versions.html) · [Composer audit](https://getcomposer.org/doc/03-cli.md#audit)
- Use read-only, SHA-pinned CI actions and Linux PHP 8.3, 8.4, 8.5 and 8.6 cells after PHP-02. Check generated parity from a clean checkout, oldest/current dependency profiles, strict PHP typing at caller boundaries, consumer installs, arm64 and the unsupported-platform guard. Keep release permissions outside PR workflows. Use separate package jobs and immutable identities, with CI artifacts checked for plausible secrets, allowed file lists and source/dist consistency.
- Unit tests use test doubles at defined boundaries. Local HTTP and PostgreSQL qualification exercise real bytes, locks, process restarts and outage behavior. Distinguish charged attempts, transport invocations and observed requests. Use barriers, controlled fault injection and bounded deadlines rather than assuming exact wall-clock scheduling. Preserve original failures, sorted snapshots and relevant checksums. Treat a later pass as separate evidence.

## Gate A · Direct SDK

### PHP-00 · Planning and context foundation

Confirm the SDK clone, immutable public CORE digest, compatible PHP/Composer options, one-source distribution alternatives and scope. Provide the public plan, sanitized requirements, README, MIT license, contribution and security guidance and ignore rules. Stage canonical private instructions and a local ignored copy. Record proposed decisions with the review PRs and existing project tracker.

**Exit.** verify document links, the upstream pin and operation inventory, clean Git source export, and local instructions that are ignored and untracked. Review runtime/Packagist conclusions and the private disclosure boundary independently. Owner accepts PHP-00 before PHP-01.

**Preparation evidence.** Published OpenAPI bytes matched the accepted JavaScript bundle. Offline verification covered 55 operations, 964 local references, 23 cases, 35 exchanges and 14 supply-reference cases. All 13 neutral tooling tests passed. Disposable Linux x86-64 PHP 8.3.37, 8.4.28, 8.5.13 and 8.6.0 processes reported `PHP_INT_SIZE=8`, JSON, PCRE and hash support. Native JSON round-tripped both int64 bounds and `9007199254740993` exactly. The probe confirmed the overflowing-number/quoted-string ambiguity of `JSON_BIGINT_AS_STRING`, malformed UTF-8 rejection and UTF-8 byte measurement. Composer 2.11.3 validated a disposable platform-only manifest and reported `php-64bit` and the proposed core extensions. SDK consumer, framework and hosted acceptance belong to the implementation milestones.

**Acceptance on 30 November 2026.** The owner accepted the independent review of SDK PR #1 at `b788e686d127cb55785250bf682e7cb0a208f486`. It merged into main at `57836dfbb0a1b76ff9f80b56bb9c12e1325e9035` with the exact reviewed tree `336a7ac9ae95aee27dfccb18d83c59a0c9b4a8f0`. The separately reviewed canonical agent context also merged and matched the ignored local copy. [SDK PR #1](https://github.com/VAT-Engine/sdk-php/pull/1) · [Accepted direction](ARCHITECTURE.md)

### PHP-01 · Contract and shared conformance corpus

Depends on PHP-00. Import and verify the neutral approved OpenAPI, catalog, allowlist, reviewed access/replay policy, synthetic exchanges and payloads. Keep language-specific PHP method mapping separate from the shared bundle and defer public method decisions to PHP-05. Make offline verification fail on missing operations, digest or media drift, broken references, fixture corruption and unapproved contract changes. Use 55 method/path identities, including operations without operation IDs.

**Exit.** offline verifier and negative regressions pass from a clean checkout, repeat assembly is byte-identical, and an independent reviewer matches catalog/policy and fixture counts and source digests.

**Verification evidence on 30 November 2026.** The downloaded OpenAPI matched the approved digest and upstream bytes. All 14 unchanged imported files and all 55 module assignments matched the reviewed source. The offline verifier checked 964 local references, 23 cases, 35 exchanges and 14 supply-reference cases. All 17 tooling tests passed with the six pinned Python dependencies, including the durable v1 static tests. A Git source archive in an isolated network namespace verified without repository history, private context or SDK dependencies. Two independent assemblies reproduced the same eight CORE files byte for byte. The contract bytes also matched with Git `core.autocrlf=true`. These checks qualify the imported corpus for review. PHP runtime conformance, Composer distribution and mixed-language storage interoperability have separate acceptance criteria. [Contract and verification procedure](../contract/README.md)

**Acceptance on 30 November 2026.** The owner accepted independent review of PR #2 at `fa62bf53bc7715937fb9164c59bfe99b68a46481`. It merged into main at `00a3d46169f9552622f954f00932a8f27ed1279a` with the exact tree `f2186966756d6271d64e7a32bba41a2fc34958ae`. Both offline contract commands passed again from the merged source archive. [SDK PR #2](https://github.com/VAT-Engine/sdk-php/pull/2)

### PHP-02 · Composer foundation and technical decisions

Depends on PHP-01 and owner decisions on [architecture](ARCHITECTURE.md). Establish the Direct manifest, PSR-4 namespaces, dev lock, deterministic generator and bounded schema-aware wire codec. Review explicit int64 and DTO presence semantics, proposed PSR dependencies, and consumer dependency solver behavior. Keep the Direct archive free of Durable and database requirements.

**Exit.** clean regeneration, exact integer and DTO tests, Composer checks and content allowlist pass across the selected PHP matrix. Independently verify Composer archives, actual VCS dist archives and source installations. Direct dist excludes optional Durable code and database dependencies. Review public APIs, 64-bit rejection and dependency constraints before approval.

**Local verification evidence.** The offline verifier and 17 regressions pass from a clean source snapshot. Generation reproduces 167 wire DTOs and 623 schema definitions from the unchanged CORE contract. PHPUnit passes 54 tests and 524 assertions on PHP 8.3.37, 8.4.28, 8.5.13 and 8.6.0. These include 55 inline JSON fixture bodies, weak-caller coercion checks, every nullable object getter and UUID request/response coverage. Linux/386 rejects the package via both Composer and the codec guard. Clean offline consumers on PHP 8.3 and 8.6 install the Composer ZIP, GitHub VCS ZIP and local VCS source separately. Each ZIP has the 180 allowed files with exact source bytes. The locked development graph passes Composer audit. See the review PR for the tested commit, checksums and CI. [Reproduction commands](../CONTRIBUTING.md#verify-the-foundation)

**Acceptance on 30 November 2026.** The owner accepted independent review of PR #3 at `2423dd2051eebb7a0961c71f0d74bd2ee680574b`. It merged into main at `f7ec09e3712096260913152d92260c0276f19637` with the exact tree `4b74fbba4d8accfe9ac4d707367758dac6eeef38`. All eight merged-main jobs passed. The two P2 findings and PHP-02 milestone are closed. [SDK PR #3](https://github.com/VAT-Engine/sdk-php/pull/3) · [Merged-main CI](https://github.com/VAT-Engine/sdk-php/actions/runs/46522184363)

### PHP-03 · Shared HTTP transport

Depends on PHP-02. Implement the one-attempt transport seam with verified TLS, unambiguous HTTPS origin resolution, redirect rejection, deadline/cancellation semantics, bounded streams, structured/redacted failures, response metadata and byte-preserving downloads. Qualify the selected reference implementation and a representative application-provided adapter.

**Exit.** controlled HTTP/TLS tests cover status/media/malformed and incomplete errors, stalled connections/body, deadline, cancellation, redirects, credential isolation and exact bytes. Independent review verifies adapter-specific guarantees and the packed runtime paths.

**Candidate verification.** The controlled HTTPS suite inspects exact request bytes and counts actual peer dispatches, including a lost mutation acknowledgement, 417, 421, 401 and 503. It independently observes zero credentialed requests at a redirect destination, an environment-configured proxy and peers that fail TLS verification. A standalone Linux fault probe stalls and releases the OS resolver five times in one long-lived process. It covers both deadlines and live cancellation, records outstanding resolver threads, descriptors and memory, and checks HTTPS recovery to the same hostname after every drain. The suite also exercises monotonic deadline and cooperative cancellation boundaries, malformed or incomplete framing, bounded gzip and exact JSON, CSV and binary responses. A test application explicitly injects a configured adapter that delegates to the reference engine. Distribution checks the exact allowlist, the injected seam and a real request through the installed reference cURL adapter on all three installation routes. See the review PR for the tested commit and CI. [Transport design and limitations](ARCHITECTURE.md#php-03-shared-http-transport)

**Independent review follow-up.** The threaded DNS P2 and installed reference-adapter P3 have candidate evidence in PR #4 and remain open for reviewer acceptance. The proposed bounded worker profile applies before later retry work. [PHP-03 PR](https://github.com/VAT-Engine/sdk-php/pull/4)

**Acceptance on 1 December 2026.** The owner accepted PR #4 and both follow-up findings on `26a05d1bd73a0021568111e4989b60ad379595f4`. Its merged main revision `7b29a853c43ea3566099417e368e2686e499e399` preserves tree `2bb64d3cdd53f511bf52871a01b708a360dfd1c5`. All eight merged-main checks passed. [PHP-03 PR](https://github.com/VAT-Engine/sdk-php/pull/4) · [Merged-main CI](https://github.com/VAT-Engine/sdk-php/actions/runs/46530891858)

### PHP-04 · Authentication, context and resilience

Depends on PHP-03. Implement documented API scopes/environments, opt-in strict enrollment from independent trusted records, preflight and server assertion, same-context rotation, operation-specific replay, bounded jitter/Retry-After, breaker isolation and typed unknown outcomes. Keep credentials, body, destination and total deadline immutable within each logical attempt series. Preserve caller-controlled registration and polling and separate zero-dispatch SDK evidence from server-side zero-persistence evidence.

**Exit.** conformance and fault tests verify spent budgets, fail-closed paths, no sensitive diagnostics, and unchanged replay identities. Independently verify the retry mapping and record hosted strict-context acceptance as a PHP-07 dependency.

**Candidate verification.** The generated operation policy covers the 55 pinned operations. Tests observe zero business dispatch on strict rejections and exact request reuse from the shared calculation and supply fixtures. The isolated DNS fault probe exhausts the process-wide ceiling across preflight, retries, cancellation and credential rotation. It verifies zero extra lookups at exhaustion and a real HTTPS recovery after the isolated worker exits. The qualified worker profile and supervisor duties are documented with the implementation. [PHP-04 architecture](ARCHITECTURE.md#php-04-authentication-context-and-resilience)

**Acceptance on 1 December 2026.** The owner accepted both P2 corrections and the supervised Linux CLI profile at `53a51cd42004a4867dcbd642a372c06f5485eebc`. Main revision `4818f6fac9135843f00b6ab77658946736692674` preserves the reviewed tree `a9d7aabe6dedfe1e67e6edf09687c5426ee9ce21`. All eight merged-main checks passed. The accepted mutation replay cutoff is independent of the logical deadline, and the bounded server-code accessor preserves the exact CORE codes. [PHP-04 PR](https://github.com/VAT-Engine/sdk-php/pull/5) · [Merged-main CI](https://github.com/VAT-Engine/sdk-php/actions/runs/46640441994)

### PHP-04W · Web-SAPI transport qualification

Depends on PHP-04 and is mandatory before PHP-05 and Gate A. Qualify an installed Direct SDK in reusable PHP-FPM and a selected Apache handler configuration. Admit the measured combination of SAPI, ext-curl, libcurl and ordinary c-ares resolution based on runtime identity. Keep the supervised CLI budget and package independence. [Profile and procedure](WEB_SAPI_PROPOSAL.md#php-04w-candidate-profile)

**Exit.** Independent review confirms that real installed workers recover from DNS stalls and cancellation with bounded resources, retain TLS and strict-context invariants and follow the original retry and mutation replay rules. Record the exact build and supported host configuration.

**Acceptance on 1 December 2026.** The owner accepted PR #6 at `e147cbbaf2c1f5d11da7f5d9e7cb166b4b22b3eb` for the exact stock Alpine x86-64 FPM and Apache prefork profile. Main revision `b062bf265ee968d6f1abe5e576fffeb7363af715` preserves tree `2216b5fb7cf00ec7920310752c272254110edd9a`. All 12 merged-main checks passed. Independent review covered 120 installed requests across four reused worker processes. [PHP-04W PR](https://github.com/VAT-Engine/sdk-php/pull/6) · [Merged-main CI](https://github.com/VAT-Engine/sdk-php/actions/runs/46644877516)

### PHP-05 · Complete CORE modules

Depends on accepted PHP-04W and reviewed ergonomics. Implement all 55 explicit typed methods in 14 modules, exact paths, headers, token formats, authentication and semantics, including backend-compatible supply reference normalization and byte validation. Distinguish informational, persisted, committed and filing states. Reuse shared session and transport mechanisms and leave VAT and filing decisions with the API.

**Exit.** matrix exercises each method's declared request shape, status/media and relevant errors. Shared numeric, scope and reference fixtures pass. Independent operation parity and API review covers no missing operations, generated artifacts and package exports.

**Candidate evidence.** The generated facade maps 55 operation identities, including 13 without operation IDs, to 14 modules. The executable matrix covers all 61 declared success status/media combinations and a representative structured failure per operation. Focused tests cover exact int64 record-to-download, reference normalization, strict context, replay and failed decoding after a potentially committed write. Installed FPM and Apache exercise the public health and committed supply methods. [CORE method inventory](CORE_API.md) · [Public API design](ARCHITECTURE.md#php-05-public-core-modules)

**Acceptance.** Independent review approved candidate `caf6e0852e3528deb4504e878e539931d858ef31`. [PR #7](https://github.com/VAT-Engine/sdk-php/pull/7) merged at `25dba06cabf3828e96cfe436c2737c1e64bf4e28` with the exact tree `7906e7d93bd0f4753ccb8c796bbeb5b4062c7470`. All 12 [merged-main checks](https://github.com/VAT-Engine/sdk-php/actions/runs/46650413457) passed.

### PHP-06 · Pagination, exports and developer experience

Depends on PHP-05. Add lazy, typed iterator support for all cursor operations. Bind filters/context/credential to the iterator, reject continuation after incompatible rotation, and detect non-progressing cursors. Support bounded CSV, structured JSON and immutable artifact downloads with exact digest verification and safe filenames. Add concise usage examples and sanitized context/retry diagnostics.

**Exit.** controlled tests prove operation-specific termination, no account crossing, cancellation, exact bytes and bounded memory. Independent clean consumer reviews installation, navigation, IDE types and practical scenarios.

**Candidate evidence.** The three cursor operations have typed page and item generators. Regressions exercise lazy network access, credential generation changes, cancellation, pinned context assertions, operation-specific completion and cursor cycles. Export cases cover typed JSON and byte-preserving CSV and artifacts, integrity failures and unsafe filenames. Boundary tests exercise 1 MiB request, 16 MiB typed response and configurable transport limits independently. The offline installed consumer traverses a two-page response and verifies an immutable download. [Usage examples](../README.md#paginate) · [Design](ARCHITECTURE.md#php-06-pagination-and-exports)

**Independent review follow-up.** With exception arguments enabled, synthetic starting and continuation cursors, invalid page limits and invalid export length arguments stay redacted. Explicit export metadata and byte access are covered separately. An on-demand adapter exercises 4,096 pages to normal termination and 2,048 pages to cancellation. Weak references verify that completed pages, DTOs and transport responses are released. Live heap growth is checked against an independently measured SHA-256 key table plus 1 MiB of headroom. PHP may retain the final yielded page until the closed generator is released. Both paths verify exact dispatch counts. [PHP-06 PR](https://github.com/VAT-Engine/sdk-php/pull/8)

**Acceptance.** The owner independently accepted HEAD `61a32b24c7178a66292e9fe730237bb59e5747ef` and tree `13b58d46c1c8029883bfcd93454c7cdb986245c2`, including all three findings. All 12 candidate CI checks passed. Each PHP runtime passed 354 tests and 48,946 assertions. [PR #8](https://github.com/VAT-Engine/sdk-php/pull/8) · [Candidate CI](https://github.com/VAT-Engine/sdk-php/actions/runs/46656631290)

### PHP-07 · Gate A acceptance and release candidate

Depends on PHP-06, accepted PHP-04W, the exact approved public CORE contract and authorized isolated hosted evidence. Qualify a reproducible Composer archive with availability/recovery, concurrency, retries, financial precision and disclosure review. Exercise strict-client zero dispatch and server assertion zero business persistence independently with read-only observation, positive CORE controls and credential rotation. Keep hosted logs private and verify exact SDK/backend/contract and archive identities.

Resolve the Shared SDK Standard's error detail requirement before acceptance. Review a bounded, explicit accessor that preserves default redaction, or obtain approval for a documented exception. PHP-04's bounded server code remains available. Raw error bodies must remain outside diagnostic and exception serialization surfaces.

Review the lifecycle for security-patched web runtime profiles before acceptance. Record reproducible inputs, binary identities, host configuration and installed regressions for updates. Distinguish an unsupported web profile from missing ext-curl, retain fail-closed checks, and keep upgrade guidance compatible with timely native security patching.

**Candidate procedure.** [Requirement matrix, archive and hosted plan](GATE_A_EVIDENCE.md) · [Native update qualification](NATIVE_RUNTIME_UPDATES.md). The bounded server error detail, reproducible archive and hosted procedure decisions are approved. Independent local acceptance verified the exact installed RC1 archive and the loaded Apache PHP and prefork modules.

**Exit.** all mandatory matrix cells and owner-authorized hosted acceptance pass. Independent application verification and owner acceptance tie to exact artifact digests. Publication has its own authorization.

**Acceptance on 1 December 2026.** The owner approved Direct PHP Gate A for `vat-engine/sdk@0.1.0-RC1`. [SDK PR #9](https://github.com/VAT-Engine/sdk-php/pull/9) merged at `027383f3d7cffaf4218c4c772880fcfcd0d0d895`, preserving the exact tree `e749e451906ea0f35445b97d12a59f71be39fbcc` from the reviewed integration HEAD `d05c59ff23a54a288f3db55e2af2860d2d9b2a4b`. All 12 Direct SDK CI jobs and three CodeQL jobs passed on the merged revision. The accepted RC1 archive SHA-256 is `b415a00a56504052137518706387ba3dcc64a00af0a3fcbcf535cc528e1b9969`. [Acceptance and scope](GATE_A_EVIDENCE.md#final-acceptance-on-1-december-2026) · [Direct SDK CI](https://github.com/VAT-Engine/sdk-php/actions/runs/46758506717) · [CodeQL](https://github.com/VAT-Engine/sdk-php/actions/runs/46758505765)

## Gate B · Durable Delivery

### PHP-08 · Architecture and shared fixtures

Depends on approved Gate A baseline and separate authorization. Evaluate PostgreSQL, SQLite and Redis against durable capture, transactional outbox, locking, authoritative claims, retention and recovery. Design versioned intent/frozen bytes, immutable correction series, trusted binding and credential references, attempt and receipt proofs, replay ownership, migration/quarantine and an approved CORE-only pilot. Define replay defaults and fail closed for unknown outcomes.

**Exit.** versioned conformance and fault fixtures cover concurrent enqueue, identity and dependency conflicts, lost acknowledgements, normalization, restart and upgrades. Independently review adapter guarantee evidence, execution budgets, retention and cross-language compatibility criteria before implementation.

**Accepted.** [ADR 0001](decisions/0001-durable-delivery.md) adopts the accepted JavaScript storage and supply invariants for application-owned PostgreSQL 18, PDO transactions and a bounded supervised PHP CLI worker. The [PHP execution profile](../contract/durable/php/v1/README.md) maps all 33 neutral scenarios to later PHP runtime qualification. The original intent, wire, reference and fault fixtures remain byte-identical to the accepted neutral bundle. The PHP-08 amendments define effective PostgreSQL commit durability and the single-use dispatch deadline for a continuously running, supervised Linux worker. Both amendments were independently accepted and verified after integration in [SDK #12](https://github.com/VAT-Engine/sdk-php/pull/12).

### PHP-09 · Persistent storage and idempotent enqueue

Depends on PHP-08 ADRs. Implement isolated package and storage foundations, versioned schema and atomic dedupe, immutable original-sale and series integrity, trusted enrollment, exact intent and application-owned transactions. Recover committed-but-unacknowledged enqueue and retain comparison identities and dependency facts. Provide an outbox example with transaction-time facts and no memory substitute.

**Exit.** real PostgreSQL integration verifies capacity, conflicting same revision, restart, transaction rollback, local commit loss, dependency isolation and no POST during enqueue. Independent review covers migrations, lock order, archives and fixtures.

**Accepted on 2 December 2026.** [SDK #13](https://github.com/VAT-Engine/sdk-php/pull/13) was independently accepted at `6c6601e4117c8262dd7815c4517d3982bc610f25` and merged as `e5f864772f34b935b6d270d14ebfa44118e2be00` with the exact accepted tree `52a7ef85e69cc9b09259a2b08c15324d21a97681`. The Direct and PostgreSQL matrices and CodeQL passed on the merged revision. The PostgreSQL adapter owns versioned admission, transactional deduplication and recovery. [Direct CI](https://github.com/VAT-Engine/sdk-php/actions/runs/46897750629) · [PostgreSQL CI](https://github.com/VAT-Engine/sdk-php/actions/runs/46897750834) · [CodeQL](https://github.com/VAT-Engine/sdk-php/actions/runs/46897747783)

### PHP-10 · Worker, retries and dependencies

Depends on PHP-09. Implement explicit start/drain, concurrency, renewable fenced leases, per-attempt context and credential verification, single-use reconciled dispatch permits, frozen wire bytes, persisted scheduling with one retry owner and bounded backoff. Preserve atomic validated receipts and linked refunds. Keep automatic ambiguous replay disabled by default and use reviewed synthetic policy for lost-response, duplicate and dependent-correction tests.

**Exit.** PostgreSQL and HTTPS fault tests cover permit commit loss, stale ownership, crash, wrong context, receipt corruption, terminal versus transient retry, and independent-family progress. Independent review verifies budgets and zero unauthorized dispatch.

**Accepted on 2 December 2026.** [SDK #14](https://github.com/VAT-Engine/sdk-php/pull/14) was independently accepted at `8fc9fdfc6448b3240d88d7bbb64d50d9176ce0aa` and merged as `6b3dd0c4914a9ea43a685b333f18af5e8ffb5f86` with the exact accepted tree `ba08a7f6420088957f774bef3dddd9fe0d44383d`. All 19 merged-main checks passed. The acceptance covered resolver-budget retirement, late predecessors, known unconsumed permits and native transport admission before claims. [Direct CI](https://github.com/VAT-Engine/sdk-php/actions/runs/46910001338) · [PostgreSQL CI](https://github.com/VAT-Engine/sdk-php/actions/runs/46910001320) · [CodeQL](https://github.com/VAT-Engine/sdk-php/actions/runs/46910001378)

### PHP-11 · Failure, upgrades and operations

Depends on PHP-10. Implement auditable attention/manual retry, bounded queue statistics and oldest age, integrity-bound compacted metadata, dedupe and receipt retention, quarantine and admission holds. Qualify A-to-B packed upgrade with exact frozen bytes and dependent refund, supported rollback/recovery, migration interruption and backup/restore with generation fencing. Keep destructive cleanup behind separate decisions.

**Exit.** real PostgreSQL tests demonstrate corrupt-state isolation, retained uniqueness, stale-worker rejection, post-restore reconciliation and previous-package replay compatibility. Review exact archives, failure evidence, backup/recovery steps and unsupported modes independently.

**Accepted on 2 December 2026.** [SDK #15](https://github.com/VAT-Engine/sdk-php/pull/15) was independently accepted at `1dd7ebca7097d75be3bedde3bdfa795ebaf520eb` and merged as `56c273271b77a1beaa453d8a492d2ef28b94667f` with the exact accepted tree `ced25869f11a046c2419b16290ae1cc046884369`. All 20 pre-merge and 19 merged-main checks passed. The [operations guide](../packages/durable-postgres/README.md#operational-recovery-and-retention) and [PHP-11 qualification matrix](PHP_11_EVIDENCE.md) record the accepted archive upgrade, recovery safety and retry scheduling. [Merged Direct CI](https://github.com/VAT-Engine/sdk-php/actions/runs/46983125026) · [Merged PostgreSQL CI](https://github.com/VAT-Engine/sdk-php/actions/runs/46983124908) · [Merged CodeQL](https://github.com/VAT-Engine/sdk-php/actions/runs/46983117817)

### PHP-12 · Gate B acceptance and release preparation

Depends on PHP-11 and separately authorized hosted pilot. Complete requirement-to-evidence matrix against independently installed Direct/Durable/adapter candidates and authorized isolated CORE environments. Test rotated credentials, context rejection zero effects, outages, lost local and remote acknowledgement, duplicate receipt, dependent refund, financial and reporting effects and supported operational topology. A deployment-specific replay policy needs independent evidence and explicit approval. Keep package provenance, private observations and reproducible dist hashes tied to exact revisions.

**Exit.** mandatory local and authorized hosted evidence reviewed independently. Owner approves exact artifacts and scope. Document no guaranteed backend replay TTL, supported single-primary guarantees and filing authority limits. Public package registration and publication require separate approval.

**Accepted on 3 December 2026.** Independent review accepted the exact candidate `cae1c5063b107e0855ab5b957744cf1540cc4115` and tree `bf18c5fe4151d3226acbb902c8fafccf9f175a20` after the authorized DEVELOP pilot on build `71784cd846833503fd8ed5e3d22ced5d97794898`. Local qualification and the hosted observer verified zero business effects from denials, one committed sale, one exact audited duplicate with zero extra effects, and one linked refund. The physical audit accounted for 34 GET and six POST dispatches. The reference topology is supervised Linux CLI workers and one application-owned PostgreSQL 18 primary. The three qualified Composer archives retain their accepted versions and checksums. Packagist publication remains a separate owner decision. [Gate B requirement matrix and evidence](PHP_12_GATE_B.md) · [SDK PR #16](https://github.com/VAT-Engine/sdk-php/pull/16)
