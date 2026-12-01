-- Rollback for postgres_up.sql: drops the four new tables and their migration records.
-- WARNING: deletes all analytics events, reports, shared carts and reviews.
-- Run: psql "$DATABASE_URL" -f database/sql/postgres_down.sql

BEGIN;

DROP TABLE IF EXISTS "store_reviews";
DROP TABLE IF EXISTS "shared_carts";
DROP TABLE IF EXISTS "store_reports";
DROP TABLE IF EXISTS "store_events";

DELETE FROM migrations WHERE migration IN (
    '2026_11_30_000001_create_store_events_table',
    '2026_12_01_000001_create_store_reports_table',
    '2026_12_01_000002_create_shared_carts_table',
    '2026_12_01_000003_create_store_reviews_table'
);

COMMIT;
