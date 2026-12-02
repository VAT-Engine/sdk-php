CREATE SCHEMA vat_sdk_durable;
CREATE TABLE vat_sdk_durable.store (
    singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
    store_id uuid NOT NULL,
    schema_version integer NOT NULL CHECK (schema_version > 0),
    contract_sha256 text NOT NULL CHECK (contract_sha256 ~ '^[0-9a-f]{64}$')
);
CREATE TABLE vat_sdk_durable.bindings (
    id text COLLATE "C" PRIMARY KEY CHECK (id ~ '^[0-9a-f]{64}$'),
    base_url text COLLATE "C" NOT NULL,
    context_id text COLLATE "C" NOT NULL,
    environment text COLLATE "C" NOT NULL CHECK (environment = 'production'),
    credential_ref text COLLATE "C" NOT NULL,
    capacity integer NOT NULL CHECK (capacity > 0),
    retained integer NOT NULL DEFAULT 0 CHECK (retained BETWEEN 0 AND capacity),
    UNIQUE (base_url, context_id, environment)
);
CREATE TABLE vat_sdk_durable.sale_families (
    binding_id text COLLATE "C" NOT NULL REFERENCES vat_sdk_durable.bindings(id),
    id uuid NOT NULL,
    PRIMARY KEY (binding_id, id)
);
CREATE TABLE vat_sdk_durable.series (
    binding_id text COLLATE "C" NOT NULL REFERENCES vat_sdk_durable.bindings(id),
    id uuid NOT NULL,
    source_profile_id bigint NOT NULL CHECK (source_profile_id > 0),
    order_ref text COLLATE "C" NOT NULL CHECK (octet_length(order_ref) BETWEEN 1 AND 160),
    line_ref text COLLATE "C" NOT NULL CHECK (octet_length(line_ref) BETWEEN 1 AND 160),
    event_ref text COLLATE "C" NOT NULL CHECK (octet_length(event_ref) <= 160),
    event_type text COLLATE "C" NOT NULL CHECK (event_type IN ('sale', 'refund', 'cancellation', 'credit_note', 'adjustment')),
    sale_job_id uuid,
    family_id uuid NOT NULL,
    dispatch_high_water bigint CHECK (dispatch_high_water > 0),
    PRIMARY KEY (binding_id, id),
    UNIQUE (binding_id, source_profile_id, order_ref, line_ref, event_ref),
    FOREIGN KEY (binding_id, family_id) REFERENCES vat_sdk_durable.sale_families(binding_id, id)
        DEFERRABLE INITIALLY DEFERRED,
    CHECK (
        (event_type = 'sale' AND event_ref = '' AND sale_job_id IS NULL AND family_id = id)
        OR (event_type <> 'sale' AND event_ref <> '' AND sale_job_id IS NOT NULL AND family_id <> id)
    )
);
CREATE TABLE vat_sdk_durable.jobs (
    binding_id text COLLATE "C" NOT NULL,
    id uuid NOT NULL,
    series_id uuid NOT NULL,
    revision bigint NOT NULL CHECK (revision > 0),
    state text COLLATE "C" NOT NULL CHECK (state IN ('queued', 'waiting_dependency', 'needs_attention')),
    currency text COLLATE "C" NOT NULL CHECK (octet_length(currency) = 3),
    supply_kind text COLLATE "C" NOT NULL,
    supply_date date NOT NULL,
    envelope_version smallint NOT NULL CHECK (envelope_version > 0),
    comparison_version smallint NOT NULL CHECK (comparison_version > 0),
    normalization_version smallint NOT NULL CHECK (normalization_version > 0),
    serializer_version smallint NOT NULL CHECK (serializer_version > 0),
    wire_version smallint NOT NULL CHECK (wire_version > 0),
    contract_sha256 text COLLATE "C" NOT NULL CHECK (contract_sha256 ~ '^[0-9a-f]{64}$'),
    intent_sha256 text COLLATE "C" NOT NULL CHECK (intent_sha256 ~ '^[0-9a-f]{64}$'),
    body_sha256 text COLLATE "C" NOT NULL CHECK (body_sha256 ~ '^[0-9a-f]{64}$'),
    body_bytes bytea NOT NULL CHECK (octet_length(body_bytes) BETWEEN 2 AND 65536),
    admitted_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (binding_id, id),
    UNIQUE (binding_id, series_id, revision),
    FOREIGN KEY (binding_id, series_id) REFERENCES vat_sdk_durable.series(binding_id, id)
);
ALTER TABLE vat_sdk_durable.series ADD CONSTRAINT sale_anchor_exists
    FOREIGN KEY (binding_id, sale_job_id) REFERENCES vat_sdk_durable.jobs(binding_id, id);
