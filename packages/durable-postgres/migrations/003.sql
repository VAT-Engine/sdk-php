ALTER TABLE vat_sdk_durable.store ADD COLUMN recovery_id uuid;
ALTER TABLE vat_sdk_durable.bindings ADD COLUMN admission_held boolean NOT NULL DEFAULT false;
UPDATE vat_sdk_durable.bindings b SET admission_held=true WHERE EXISTS (
    SELECT FROM vat_sdk_durable.jobs j WHERE j.binding_id=b.id AND j.worker_state='quarantined'
);

CREATE FUNCTION vat_sdk_durable.registration_digest(text,text,text,text) RETURNS text
    LANGUAGE sql IMMUTABLE STRICT SET search_path=pg_catalog
    RETURN encode(sha256(convert_to(jsonb_build_array($1,$2,$3,$4)::text,'UTF8')),'hex');
CREATE FUNCTION vat_sdk_durable.series_identity_digest(text,uuid,text,text,uuid,uuid) RETURNS text
    LANGUAGE sql IMMUTABLE SET search_path=pg_catalog
    RETURN encode(sha256(convert_to(jsonb_build_array($1,$2,$3,$4,$5,$6)::text,'UTF8')),'hex');
ALTER TABLE vat_sdk_durable.series ADD COLUMN registration_sha256 text COLLATE "C",
    ADD COLUMN identity_sha256 text COLLATE "C";
WITH registrations AS (
    SELECT binding_id,id,vat_sdk_durable.registration_digest(source_profile_id::text,order_ref,line_ref,event_ref)
        AS digest FROM vat_sdk_durable.series
)
UPDATE vat_sdk_durable.series s SET registration_sha256=r.digest,
    identity_sha256=vat_sdk_durable.series_identity_digest(
        s.binding_id,s.id,r.digest,s.event_type,s.sale_job_id,s.family_id)
FROM registrations r WHERE (s.binding_id,s.id)=(r.binding_id,r.id);
ALTER TABLE vat_sdk_durable.series ALTER COLUMN registration_sha256 SET NOT NULL,
    ALTER COLUMN identity_sha256 SET NOT NULL,
    ADD UNIQUE (binding_id,registration_sha256);

ALTER TABLE vat_sdk_durable.jobs
    ALTER COLUMN body_bytes DROP NOT NULL,
    DROP CONSTRAINT worker_frozen_shape,
    ADD COLUMN compacted_version smallint CHECK (compacted_version > 0),
    ADD COLUMN compacted_sha256 text COLLATE "C" CHECK (compacted_sha256 ~ '^[0-9a-f]{64}$'),
    ADD COLUMN frozen_format smallint CHECK (frozen_format > 0),
    ADD COLUMN manual_only boolean NOT NULL DEFAULT false,
    ADD COLUMN manual_until timestamptz,
    ADD COLUMN manual_request_sha256 text COLLATE "C" CHECK (manual_request_sha256 ~ '^[0-9a-f]{64}$'),
    ADD COLUMN restore_review boolean NOT NULL DEFAULT false,
    ADD CONSTRAINT compacted_shape CHECK (
        (compacted_version IS NULL AND compacted_sha256 IS NULL AND body_bytes IS NOT NULL
            AND (frozen_bytes IS NULL) = (frozen_sha256 IS NULL))
        OR (compacted_version IS NOT NULL AND compacted_sha256 IS NOT NULL AND body_bytes IS NULL
            AND frozen_bytes IS NULL AND frozen_sha256 IS NOT NULL
            AND worker_state IN ('delivered','quarantined'))
    ),
    ADD CONSTRAINT manual_shape CHECK (
        (manual_until IS NULL) = (manual_request_sha256 IS NULL) AND (manual_until IS NULL OR manual_only)
    );
UPDATE vat_sdk_durable.jobs SET frozen_format=1 WHERE frozen_bytes IS NOT NULL;
ALTER TABLE vat_sdk_durable.jobs ADD CHECK ((frozen_format IS NULL) = (frozen_sha256 IS NULL));
CREATE INDEX restore_review_pending ON vat_sdk_durable.jobs (binding_id, id) WHERE restore_review;

CREATE TABLE vat_sdk_durable.operator_actions (
    id uuid PRIMARY KEY,
    actor_id uuid NOT NULL,
    evidence_id uuid NOT NULL,
    binding_id text COLLATE "C" REFERENCES vat_sdk_durable.bindings(id),
    job_id uuid,
    kind text NOT NULL CHECK (kind IN ('pause','retry','reconcile','quarantine','compact','release_admission',
        'begin_restore','review_restore','complete_restore')),
    command_sha256 text COLLATE "C" NOT NULL CHECK (command_sha256 ~ '^[0-9a-f]{64}$'),
    recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    CHECK (job_id IS NULL OR binding_id IS NOT NULL),
    FOREIGN KEY (binding_id,job_id) REFERENCES vat_sdk_durable.jobs(binding_id,id)
);
UPDATE vat_sdk_durable.store SET schema_version=3, generation=gen_random_uuid()
WHERE singleton AND schema_version=2;
