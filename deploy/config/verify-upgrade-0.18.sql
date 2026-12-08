-- One-off upgrade for databases created before 20-verify.sql matched Inji Verify v0.18.x
-- (see upstream db_upgrade_script 0.17.0_to_0.18.0). Idempotent.
-- Apply: scripts/compose.sh exec -T database psql -U postgres -d inji_verify < deploy/config/verify-upgrade-0.18.sql
ALTER TABLE verify.vp_submission
    ADD COLUMN IF NOT EXISTS response_code character varying(200),
    ADD COLUMN IF NOT EXISTS response_code_expiry_at TIMESTAMP WITH TIME ZONE,
    ADD COLUMN IF NOT EXISTS response_code_used boolean DEFAULT false,
    ALTER COLUMN vp_token DROP NOT NULL,
    ALTER COLUMN presentation_submission DROP NOT NULL;
DO $$ BEGIN
    ALTER TABLE verify.vp_submission ADD CONSTRAINT uq_vp_submission_response_code UNIQUE (response_code);
EXCEPTION WHEN duplicate_object OR duplicate_table THEN NULL; END $$;
CREATE INDEX IF NOT EXISTS idx_vp_submission_response_code ON verify.vp_submission (response_code);
