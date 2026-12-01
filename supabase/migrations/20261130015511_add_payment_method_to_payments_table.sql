BEGIN;

ALTER TABLE public.payments
    ADD COLUMN IF NOT EXISTS payment_method varchar(255);

UPDATE public.payments
SET payment_method = 'MOMO'
WHERE payment_method IS NULL;

ALTER TABLE public.payments
    ALTER COLUMN payment_method SET DEFAULT 'MOMO',
    ALTER COLUMN payment_method SET NOT NULL;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'payments_payment_method_check'
          AND conrelid = 'public.payments'::regclass
    ) THEN
        ALTER TABLE public.payments
            ADD CONSTRAINT payments_payment_method_check
            CHECK (payment_method IN ('CASH', 'MOMO'));
    END IF;
END
$$;

INSERT INTO public.migrations (migration, batch)
SELECT '2026_11_30_015511_add_payment_method_to_payments_table',
       (SELECT COALESCE(MAX(batch), 0) + 1 FROM public.migrations)
WHERE NOT EXISTS (
    SELECT 1 FROM public.migrations
    WHERE migration = '2026_11_30_015511_add_payment_method_to_payments_table'
);

COMMIT;
