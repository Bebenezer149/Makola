BEGIN;

ALTER TABLE public.users
    ALTER COLUMN business_name DROP NOT NULL,
    ALTER COLUMN link DROP NOT NULL,
    ALTER COLUMN email DROP NOT NULL;

ALTER TABLE public.orders
    ADD COLUMN IF NOT EXISTS buyer_id bigint NULL;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'orders_buyer_id_foreign'
          AND conrelid = 'public.orders'::regclass
    ) THEN
        ALTER TABLE public.orders
            ADD CONSTRAINT orders_buyer_id_foreign
            FOREIGN KEY (buyer_id) REFERENCES public.users(id) ON DELETE SET NULL;
    END IF;
END
$$;

CREATE INDEX IF NOT EXISTS orders_buyer_id_index
    ON public.orders (buyer_id);

INSERT INTO public.migrations (migration, batch)
SELECT '2026_11_30_233500_enable_buyer_accounts_and_orders',
       (SELECT COALESCE(MAX(batch), 0) + 1 FROM public.migrations)
WHERE NOT EXISTS (
    SELECT 1 FROM public.migrations
    WHERE migration = '2026_11_30_233500_enable_buyer_accounts_and_orders'
);

COMMIT;
