BEGIN;

ALTER TABLE public.users
    ADD COLUMN IF NOT EXISTS store_type varchar(255) NOT NULL DEFAULT 'MICRO_STORE',
    ADD COLUMN IF NOT EXISTS business_location varchar(500) NULL,
    ADD COLUMN IF NOT EXISTS business_latitude numeric(10, 7) NULL,
    ADD COLUMN IF NOT EXISTS business_longitude numeric(10, 7) NULL;

ALTER TABLE public.orderitems
    ADD COLUMN IF NOT EXISTS source_vendor_id bigint NULL REFERENCES public.users(id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS wholesale_unit_price numeric(10, 2) NULL,
    ADD COLUMN IF NOT EXISTS reseller_margin numeric(10, 2) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS public.reseller_applications (
    id bigserial PRIMARY KEY,
    enterprise_id bigint NOT NULL REFERENCES public.users(id) ON DELETE CASCADE,
    reseller_id bigint NOT NULL REFERENCES public.users(id) ON DELETE CASCADE,
    status varchar(255) NOT NULL DEFAULT 'PENDING',
    message text NULL,
    created_at timestamp NULL,
    updated_at timestamp NULL,
    CONSTRAINT reseller_applications_enterprise_reseller_unique UNIQUE (enterprise_id, reseller_id)
);
CREATE INDEX IF NOT EXISTS reseller_applications_enterprise_id_status_index
    ON public.reseller_applications (enterprise_id, status);
CREATE INDEX IF NOT EXISTS reseller_applications_reseller_id_status_index
    ON public.reseller_applications (reseller_id, status);

CREATE TABLE IF NOT EXISTS public.reseller_product_listings (
    id bigserial PRIMARY KEY,
    reseller_id bigint NOT NULL REFERENCES public.users(id) ON DELETE CASCADE,
    product_id bigint NOT NULL REFERENCES public.products(id) ON DELETE CASCADE,
    reseller_price numeric(10, 2) NOT NULL,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamp NULL,
    updated_at timestamp NULL,
    CONSTRAINT reseller_product_listings_reseller_product_unique UNIQUE (reseller_id, product_id)
);
CREATE INDEX IF NOT EXISTS reseller_product_listings_product_id_is_active_index
    ON public.reseller_product_listings (product_id, is_active);

INSERT INTO public.migrations (migration, batch)
SELECT '2026_12_14_000001_add_business_profile_fields_to_users',
       (SELECT COALESCE(MAX(batch), 0) + 1 FROM public.migrations)
WHERE NOT EXISTS (SELECT 1 FROM public.migrations WHERE migration = '2026_12_14_000001_add_business_profile_fields_to_users');

INSERT INTO public.migrations (migration, batch)
SELECT '2026_12_14_000002_create_stock_up_tables',
       (SELECT COALESCE(MAX(batch), 0) + 1 FROM public.migrations)
WHERE NOT EXISTS (SELECT 1 FROM public.migrations WHERE migration = '2026_12_14_000002_create_stock_up_tables');

COMMIT;
