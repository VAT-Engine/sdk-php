# Security

Report suspected vulnerabilities privately through [GitHub private vulnerability reporting](https://github.com/VAT-Engine/sdk-php/security/advisories/new) or contact the maintainers privately. Identify the affected archive checksum or revision, PHP/SAPI and architecture, and provide a minimal synthetic example. Omit API keys, customer data, claim tokens and private evidence.

Run the SDK server-side with the smallest required API-key scope. Verify the destination and tenant binding independently. Use a qualified transport with TLS peer and hostname verification, bounded requests and no automatic redirect handling. Treat server error detail and downloaded data as private and untrusted.

Apply security updates using the [native runtime qualification procedure](https://github.com/VAT-Engine/sdk-php/blob/main/MD/NATIVE_RUNTIME_UPDATES.md). For optional Durable Delivery, restrict access to the application-owned queue, receipt records and backups. Verify outcomes independently before authorizing an ambiguous replay.
