BEGIN;

ALTER TABLE public.orders ADD COLUMN IF NOT EXISTS guest_access_token_hash varchar(64) NULL;

CREATE INDEX IF NOT EXISTS orders_guest_history_lookup_index
    ON public.orders (phone_number, guest_access_token_hash)
    WHERE buyer_id IS NULL;

INSERT INTO public.migrations (migration, batch)
SELECT '2026_12_20_000001_add_guest_order_access',
       (SELECT COALESCE(MAX(batch), 0) + 1 FROM public.migrations)
WHERE NOT EXISTS (
    SELECT 1 FROM public.migrations
    WHERE migration = '2026_12_20_000001_add_guest_order_access'
);

COMMIT;
