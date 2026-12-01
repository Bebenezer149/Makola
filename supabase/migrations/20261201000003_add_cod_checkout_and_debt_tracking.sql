BEGIN;

ALTER TABLE public.users
    ADD COLUMN IF NOT EXISTS id_verified boolean NOT NULL DEFAULT false,
    ADD COLUMN IF NOT EXISTS cod_enabled boolean NOT NULL DEFAULT false,
    ADD COLUMN IF NOT EXISTS cod_debt_balance numeric(10, 2) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS cod_reserved_commission numeric(10, 2) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS cod_debt_payment_reserved numeric(10, 2) NOT NULL DEFAULT 0;

ALTER TABLE public.orders
    ADD COLUMN IF NOT EXISTS cod_commission_owed numeric(10, 2) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS cod_amount_due_at_handoff numeric(10, 2) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS cod_commission_reserved boolean NOT NULL DEFAULT false,
    ADD COLUMN IF NOT EXISTS handoff_code_hash varchar(255) NULL,
    ADD COLUMN IF NOT EXISTS handoff_code_encrypted text NULL,
    ADD COLUMN IF NOT EXISTS handoff_code_expires_at timestamp NULL,
    ADD COLUMN IF NOT EXISTS handoff_code_sms_sent_at timestamp NULL,
    ADD COLUMN IF NOT EXISTS cod_completed_at timestamp NULL;

ALTER TABLE public.payments
    ALTER COLUMN order_id DROP NOT NULL,
    ADD COLUMN IF NOT EXISTS payment_purpose varchar(255) NOT NULL DEFAULT 'ORDER_TOTAL';

CREATE INDEX IF NOT EXISTS payments_vendor_id_payment_purpose_payment_status_index
    ON public.payments (vendor_id, payment_purpose, payment_status);

CREATE TABLE IF NOT EXISTS public.cod_debt_transactions (
    id bigserial PRIMARY KEY,
    vendor_id bigint NOT NULL REFERENCES public.users(id) ON DELETE CASCADE,
    order_id bigint NULL REFERENCES public.orders(id) ON DELETE SET NULL,
    payment_id bigint NULL REFERENCES public.payments(id) ON DELETE SET NULL,
    transaction_type varchar(255) NOT NULL,
    amount numeric(10, 2) NOT NULL,
    balance_after numeric(10, 2) NOT NULL,
    reference varchar(255) NOT NULL UNIQUE,
    created_at timestamp NULL,
    updated_at timestamp NULL
);

CREATE INDEX IF NOT EXISTS cod_debt_transactions_vendor_created_at_index
    ON public.cod_debt_transactions (vendor_id, created_at);

INSERT INTO public.migrations (migration, batch)
SELECT '2026_12_01_000003_add_cod_checkout_and_debt_tracking',
       (SELECT COALESCE(MAX(batch), 0) + 1 FROM public.migrations)
WHERE NOT EXISTS (
    SELECT 1 FROM public.migrations
    WHERE migration = '2026_12_01_000003_add_cod_checkout_and_debt_tracking'
);

COMMIT;
