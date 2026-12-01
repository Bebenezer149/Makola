-- Rollback for postgres_up.sql: removes the COD schema, four new tables, and migration records.
-- WARNING: deletes COD debt history, handoff-code data, analytics events, reports, shared carts and reviews.
-- This rollback requires no payments with a NULL order_id (COD debt payment audit records).
-- Run: psql "$DATABASE_URL" -f database/sql/postgres_down.sql

BEGIN;

ALTER TABLE "payments"
    ALTER COLUMN "order_id" SET NOT NULL,
    DROP COLUMN "payment_purpose";
DROP INDEX IF EXISTS "payments_vendor_id_payment_purpose_payment_status_index";

DROP TABLE IF EXISTS "cod_debt_transactions";

ALTER TABLE "orders"
    DROP COLUMN "cod_commission_owed",
    DROP COLUMN "cod_amount_due_at_handoff",
    DROP COLUMN "cod_commission_reserved",
    DROP COLUMN "handoff_code_hash",
    DROP COLUMN "handoff_code_encrypted",
    DROP COLUMN "handoff_code_expires_at",
    DROP COLUMN "handoff_code_sms_sent_at",
    DROP COLUMN "cod_completed_at";

ALTER TABLE "users"
    DROP COLUMN "id_verified",
    DROP COLUMN "cod_enabled",
    DROP COLUMN "cod_debt_balance",
    DROP COLUMN "cod_reserved_commission",
    DROP COLUMN "cod_debt_payment_reserved";

DROP TABLE IF EXISTS "store_reviews";
DROP TABLE IF EXISTS "shared_carts";
DROP TABLE IF EXISTS "store_reports";
DROP TABLE IF EXISTS "store_events";

DELETE FROM migrations WHERE migration IN (
    '2026_11_30_000001_create_store_events_table',
    '2026_12_01_000001_create_store_reports_table',
    '2026_12_01_000002_create_shared_carts_table',
    '2026_12_01_000003_create_store_reviews_table',
    '2026_12_01_000003_add_cod_checkout_and_debt_tracking'
);

COMMIT;
