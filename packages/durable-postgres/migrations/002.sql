ALTER TABLE vat_sdk_durable.store ADD COLUMN generation uuid NOT NULL DEFAULT gen_random_uuid();
ALTER TABLE vat_sdk_durable.jobs
    ADD COLUMN worker_state text COLLATE "C" CHECK (
        worker_state IN ('leased', 'retry_scheduled', 'needs_attention', 'outcome_unknown', 'delivered', 'quarantined')
    ),
    ADD COLUMN due_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    ADD COLUMN lease_owner uuid,
    ADD COLUMN lease_epoch bigint NOT NULL DEFAULT 0 CHECK (lease_epoch >= 0),
    ADD COLUMN lease_until timestamptz,
    ADD COLUMN preflights integer NOT NULL DEFAULT 0 CHECK (preflights BETWEEN 0 AND 1000),
    ADD COLUMN preflight_epoch bigint CHECK (preflight_epoch > 0),
    ADD COLUMN permits integer NOT NULL DEFAULT 0 CHECK (permits BETWEEN 0 AND 1000),
    ADD COLUMN retry_ordinal integer NOT NULL DEFAULT 0 CHECK (retry_ordinal >= 0),
    ADD COLUMN uncertain boolean NOT NULL DEFAULT false,
    ADD COLUMN first_permit_at timestamptz,
    ADD COLUMN continuation_digest text COLLATE "C",
    ADD COLUMN continuation_until timestamptz,
    ADD COLUMN frozen_bytes bytea CHECK (octet_length(frozen_bytes) BETWEEN 2 AND 65536),
    ADD COLUMN frozen_sha256 text COLLATE "C" CHECK (frozen_sha256 ~ '^[0-9a-f]{64}$'),
    ADD COLUMN worker_reason text COLLATE "C",
    ADD CONSTRAINT worker_lease_shape CHECK (
        (lease_owner IS NULL AND lease_until IS NULL AND worker_state IS DISTINCT FROM 'leased')
        OR (lease_owner IS NOT NULL AND lease_until IS NOT NULL AND worker_state = 'leased')
    ),
    ADD CONSTRAINT worker_frozen_shape CHECK ((frozen_bytes IS NULL) = (frozen_sha256 IS NULL)),
    ADD CONSTRAINT worker_continuation_shape CHECK ((continuation_digest IS NULL) = (continuation_until IS NULL));
CREATE INDEX due_admission ON vat_sdk_durable.jobs (binding_id, due_at, admitted_at, id)
    WHERE coalesce(worker_state, state) IN ('queued', 'waiting_dependency', 'retry_scheduled', 'leased');
CREATE INDEX live_leases ON vat_sdk_durable.jobs (lease_until)
    WHERE lease_owner IS NOT NULL;

CREATE TABLE vat_sdk_durable.worker_configuration (
    singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
    execution_digest text COLLATE "C" CHECK (execution_digest ~ '^[0-9a-f]{64}$')
);
INSERT INTO vat_sdk_durable.worker_configuration (singleton) VALUES (true);

CREATE TABLE vat_sdk_durable.dispatch_attempts (
    binding_id text COLLATE "C" NOT NULL,
    job_id uuid NOT NULL,
    generation uuid NOT NULL,
    lease_epoch bigint NOT NULL CHECK (lease_epoch > 0),
    lease_owner uuid NOT NULL,
    id text COLLATE "C" NOT NULL CHECK (id ~ '^[0-9a-f]{32}$'),
    request_sha256 text COLLATE "C" NOT NULL CHECK (request_sha256 ~ '^[0-9a-f]{64}$'),
    granted_at timestamptz NOT NULL,
    send_until timestamptz NOT NULL CHECK (send_until > granted_at),
    outcome text COLLATE "C" NOT NULL DEFAULT 'pending'
        CHECK (outcome IN ('pending', 'accepted', 'rejected', 'unknown')),
    PRIMARY KEY (binding_id, job_id, generation, lease_epoch),
    UNIQUE (binding_id, job_id, id),
    FOREIGN KEY (binding_id, job_id) REFERENCES vat_sdk_durable.jobs(binding_id, id)
);
CREATE TABLE vat_sdk_durable.receipts (
    binding_id text COLLATE "C" NOT NULL,
    job_id uuid NOT NULL,
    attempt_id text COLLATE "C" NOT NULL,
    proof_version smallint NOT NULL CHECK (proof_version > 0),
    receipt_bytes bytea NOT NULL CHECK (octet_length(receipt_bytes) BETWEEN 2 AND 65536),
    proof text COLLATE "C" NOT NULL CHECK (proof ~ '^[0-9a-f]{64}$'),
    PRIMARY KEY (binding_id, job_id),
    FOREIGN KEY (binding_id, job_id, attempt_id)
        REFERENCES vat_sdk_durable.dispatch_attempts(binding_id, job_id, id)
);
UPDATE vat_sdk_durable.store SET schema_version = 2 WHERE singleton AND schema_version = 1;
