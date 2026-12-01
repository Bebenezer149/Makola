BEGIN;

ALTER TABLE public.orders
    ADD COLUMN IF NOT EXISTS is_token_expired boolean DEFAULT false;

UPDATE public.orders
SET is_token_expired = false
WHERE is_token_expired IS NULL;

ALTER TABLE public.orders
    ALTER COLUMN is_token_expired SET DEFAULT false;

INSERT INTO public.migrations (migration, batch)
SELECT '2026_11_30_005724_add_is_token_expired_to_orders_table',
       (SELECT COALESCE(MAX(batch), 0) + 1 FROM public.migrations)
WHERE NOT EXISTS (
    SELECT 1 FROM public.migrations
    WHERE migration = '2026_11_30_005724_add_is_token_expired_to_orders_table'
);

COMMIT;
