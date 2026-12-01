BEGIN;

ALTER TABLE public.users
    ADD COLUMN IF NOT EXISTS role varchar(255) DEFAULT 'SELLER';

UPDATE public.users
SET role = 'SELLER'
WHERE role IS NULL;

ALTER TABLE public.users
    ALTER COLUMN role SET DEFAULT 'SELLER',
    ALTER COLUMN role SET NOT NULL;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'users_role_check'
          AND conrelid = 'public.users'::regclass
    ) THEN
        ALTER TABLE public.users
            ADD CONSTRAINT users_role_check
            CHECK (role IN ('SELLER', 'BUYER'));
    END IF;
END
$$;

INSERT INTO public.migrations (migration, batch)
SELECT '2026_11_30_230612_add_role_to_users_table',
       (SELECT COALESCE(MAX(batch), 0) + 1 FROM public.migrations)
WHERE NOT EXISTS (
    SELECT 1 FROM public.migrations
    WHERE migration = '2026_11_30_230612_add_role_to_users_table'
);

COMMIT;
