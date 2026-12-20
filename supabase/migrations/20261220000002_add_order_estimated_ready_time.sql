BEGIN;

ALTER TABLE public.orders ADD COLUMN IF NOT EXISTS estimated_ready_time varchar(120) NULL;

INSERT INTO public.migrations (migration, batch)
SELECT '2026_12_20_000002_add_order_estimated_ready_time',
       (SELECT COALESCE(MAX(batch), 0) + 1 FROM public.migrations)
WHERE NOT EXISTS (
    SELECT 1 FROM public.migrations
    WHERE migration = '2026_12_20_000002_add_order_estimated_ready_time'
);

COMMIT;
