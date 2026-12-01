BEGIN;

ALTER TABLE public.orders
    ADD COLUMN IF NOT EXISTS subtotal_amount numeric(10, 2) DEFAULT 0,
    ADD COLUMN IF NOT EXISTS commission_amount numeric(10, 2) DEFAULT 0;

UPDATE public.orders
SET subtotal_amount = COALESCE(total_amount, 0)
WHERE subtotal_amount IS NULL OR subtotal_amount = 0;

UPDATE public.orders
SET commission_amount = 0
WHERE commission_amount IS NULL;

ALTER TABLE public.orders
    ALTER COLUMN subtotal_amount SET DEFAULT 0,
    ALTER COLUMN subtotal_amount SET NOT NULL,
    ALTER COLUMN commission_amount SET DEFAULT 0,
    ALTER COLUMN commission_amount SET NOT NULL;

ALTER TABLE public.payouts
    ADD COLUMN IF NOT EXISTS service_fee numeric(10, 2) DEFAULT 0,
    ADD COLUMN IF NOT EXISTS transfer_amount numeric(10, 2) DEFAULT 0;

UPDATE public.payouts
SET transfer_amount = COALESCE(payout_amount, 0)
WHERE transfer_amount IS NULL OR transfer_amount = 0;

UPDATE public.payouts
SET service_fee = 0
WHERE service_fee IS NULL;

ALTER TABLE public.payouts
    ALTER COLUMN service_fee SET DEFAULT 0,
    ALTER COLUMN service_fee SET NOT NULL,
    ALTER COLUMN transfer_amount SET DEFAULT 0,
    ALTER COLUMN transfer_amount SET NOT NULL;

INSERT INTO public.migrations (migration, batch)
SELECT '2026_11_26_000001_add_commission_amounts_to_orders_and_payouts',
       (SELECT COALESCE(MAX(batch), 0) + 1 FROM public.migrations)
WHERE NOT EXISTS (
    SELECT 1 FROM public.migrations
    WHERE migration = '2026_11_26_000001_add_commission_amounts_to_orders_and_payouts'
);

COMMIT;
