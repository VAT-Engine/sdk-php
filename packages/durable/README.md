# VAT Engine Durable for PHP

This optional Composer package captures immutable committed supply intent for application-owned storage. It uses the qualified Direct SDK's CORE schema and reference normalization. It has no database driver dependency.

Enroll a destination and opaque context identity independently of any candidate credential. Set the environment to `Environment::Operational` and give the binding an opaque `ref:` reference to the application's credential provider. Supply capture and enqueue never resolve that reference or send HTTP.

Capture known transaction-time facts with `SupplyIntent::capture($body)`, or pass bounded exact JSON with `SupplyIntent::fromJson($json)`. For a supported correction, pass the immutable local sale job ID as the second argument. Capture does not substitute a remote sale UUID, look up current Source Profile defaults or calculate VAT. A missing effective historical country leaves the job in `needs_attention`.

Enqueue returns a stable local job identity. The supervised CLI `Worker` claims an admitted intent through `WorkerStorage`. It resolves the enrolled credential reference once per invocation, verifies the full scope and exact trusted context, and sends a protected CORE supply request through the qualified Direct cURL transport. Worker execution requires `ext-curl`. The reference storage implementation is a separate package.

Automatic ambiguous replay is disabled when the worker has no continuation policy. A deployment-specific policy requires separate qualification. The policy window limits client replay and carries no server replay guarantee. An unresolved sale blocks its dependent corrections until a matching, integrity-verified successful receipt is available.
