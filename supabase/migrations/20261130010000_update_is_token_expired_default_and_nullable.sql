BEGIN;

UPDATE public.orders
SET is_token_expired = false
WHERE is_token_expired IS NULL;

ALTER TABLE public.orders
    ALTER COLUMN is_token_expired SET DEFAULT false,
    ALTER COLUMN is_token_expired DROP NOT NULL;

INSERT INTO public.migrations (migration, batch)
SELECT '2026_11_30_010000_update_is_token_expired_default_and_nullable',
       (SELECT COALESCE(MAX(batch), 0) + 1 FROM public.migrations)
WHERE NOT EXISTS (
    SELECT 1 FROM public.migrations
    WHERE migration = '2026_11_30_010000_update_is_token_expired_default_and_nullable'
);

COMMIT;
