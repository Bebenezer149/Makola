-- Makola: new tables added on the seller-tools branch
--   store_events   storefront analytics (Insights page)
--   store_reports  Contact support / Report abuse messages
--   shared_carts   "Buy for me" links
--   store_reviews  verified buyer ratings
--   COD checkout, seller debt, and handoff-code tracking
--
-- Generated from the Laravel migrations in database/migrations (exact statements Laravel runs).
-- You normally don't need this: the Docker entrypoint runs `php artisan migrate` on every deploy.
-- Use it only to apply the schema by hand. It also records the migrations in Laravel's
-- `migrations` table so the next automatic `migrate` doesn't try to create them again.
-- Database: PostgreSQL (production on Render)
-- Run:      psql "$DATABASE_URL" -f database/sql/postgres_up.sql

BEGIN;

-- Stop if any of these migrations were already applied (e.g. by a deploy).
DO $$
BEGIN
  IF EXISTS (SELECT 1 FROM migrations WHERE migration IN (
    '2026_11_30_000001_create_store_events_table',
    '2026_12_01_000001_create_store_reports_table',
    '2026_12_01_000002_create_shared_carts_table',
    '2026_12_01_000003_create_store_reviews_table',
    '2026_12_01_000003_add_cod_checkout_and_debt_tracking'
  )) THEN
    RAISE EXCEPTION 'These migrations are already applied; nothing to do.';
  END IF;
END $$;

-- 2026_11_30_000001_create_store_events_table
create table "store_events" ("id" bigserial not null primary key, "vendor_id" bigint not null, "product_id" bigint null, "event_type" varchar(32) not null, "visitor_id" varchar(64) not null, "source" varchar(32) not null default 'direct', "created_at" timestamp(0) without time zone not null default CURRENT_TIMESTAMP);
create index "store_events_vendor_id_created_at_index" on "store_events" ("vendor_id", "created_at");
create index "store_events_dedupe_idx" on "store_events" ("vendor_id", "event_type", "visitor_id", "created_at");

-- 2026_12_01_000001_create_store_reports_table
create table "store_reports" ("id" bigserial not null primary key, "vendor_id" bigint not null, "product_id" bigint null, "type" varchar(16) not null, "reason" varchar(40) not null, "message" text not null, "contact" varchar(255) null, "status" varchar(16) not null default 'open', "created_at" timestamp(0) without time zone null, "updated_at" timestamp(0) without time zone null);
create index "store_reports_status_created_at_index" on "store_reports" ("status", "created_at");
create index "store_reports_vendor_id_index" on "store_reports" ("vendor_id");

-- 2026_12_01_000002_create_shared_carts_table
create table "shared_carts" ("id" bigserial not null primary key, "token" varchar(40) not null, "vendor_id" bigint not null, "items" json not null, "customer_name" varchar(255) not null, "phone_number" varchar(255) not null, "delivery_to" varchar(255) not null, "additional_notes" text null, "message" varchar(300) null, "payer_name" varchar(255) null, "order_id" bigint null, "expires_at" timestamp(0) without time zone not null, "created_at" timestamp(0) without time zone null, "updated_at" timestamp(0) without time zone null);
create index "shared_carts_vendor_id_index" on "shared_carts" ("vendor_id");
alter table "shared_carts" add constraint "shared_carts_token_unique" unique ("token");

-- 2026_12_01_000003_create_store_reviews_table
create table "store_reviews" ("id" bigserial not null primary key, "vendor_id" bigint not null, "order_id" bigint not null, "rating" smallint not null, "comment" text null, "reviewer_name" varchar(255) not null, "is_hidden" boolean not null default '0', "created_at" timestamp(0) without time zone null, "updated_at" timestamp(0) without time zone null);
create index "store_reviews_vendor_id_is_hidden_created_at_index" on "store_reviews" ("vendor_id", "is_hidden", "created_at");
alter table "store_reviews" add constraint "store_reviews_order_id_unique" unique ("order_id");

-- 2026_12_01_000003_add_cod_checkout_and_debt_tracking
ALTER TABLE "users"
    ADD COLUMN "id_verified" boolean NOT NULL DEFAULT false,
    ADD COLUMN "cod_enabled" boolean NOT NULL DEFAULT false,
    ADD COLUMN "cod_debt_balance" numeric(10, 2) NOT NULL DEFAULT 0,
    ADD COLUMN "cod_reserved_commission" numeric(10, 2) NOT NULL DEFAULT 0,
    ADD COLUMN "cod_debt_payment_reserved" numeric(10, 2) NOT NULL DEFAULT 0;

ALTER TABLE "orders"
    ADD COLUMN "cod_commission_owed" numeric(10, 2) NOT NULL DEFAULT 0,
    ADD COLUMN "cod_amount_due_at_handoff" numeric(10, 2) NOT NULL DEFAULT 0,
    ADD COLUMN "cod_commission_reserved" boolean NOT NULL DEFAULT false,
    ADD COLUMN "handoff_code_hash" varchar(255) NULL,
    ADD COLUMN "handoff_code_encrypted" text NULL,
    ADD COLUMN "handoff_code_expires_at" timestamp NULL,
    ADD COLUMN "handoff_code_sms_sent_at" timestamp NULL,
    ADD COLUMN "cod_completed_at" timestamp NULL;

ALTER TABLE "payments"
    ALTER COLUMN "order_id" DROP NOT NULL,
    ADD COLUMN "payment_purpose" varchar(255) NOT NULL DEFAULT 'ORDER_TOTAL';
CREATE INDEX "payments_vendor_id_payment_purpose_payment_status_index"
    ON "payments" ("vendor_id", "payment_purpose", "payment_status");

CREATE TABLE "cod_debt_transactions" (
    "id" bigserial NOT NULL PRIMARY KEY,
    "vendor_id" bigint NOT NULL REFERENCES "users" ("id") ON DELETE CASCADE,
    "order_id" bigint NULL REFERENCES "orders" ("id") ON DELETE SET NULL,
    "payment_id" bigint NULL REFERENCES "payments" ("id") ON DELETE SET NULL,
    "transaction_type" varchar(255) NOT NULL,
    "amount" numeric(10, 2) NOT NULL,
    "balance_after" numeric(10, 2) NOT NULL,
    "reference" varchar(255) NOT NULL UNIQUE,
    "created_at" timestamp NULL,
    "updated_at" timestamp NULL
);
CREATE INDEX "cod_debt_transactions_vendor_id_created_at_index"
    ON "cod_debt_transactions" ("vendor_id", "created_at");

-- Record them so `php artisan migrate` treats them as done.
INSERT INTO migrations (migration, batch)
SELECT m.name, (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations)
FROM (VALUES
    ('2026_11_30_000001_create_store_events_table'),
    ('2026_12_01_000001_create_store_reports_table'),
    ('2026_12_01_000002_create_shared_carts_table'),
    ('2026_12_01_000003_create_store_reviews_table'),
    ('2026_12_01_000003_add_cod_checkout_and_debt_tracking')
) AS m(name);

COMMIT;
