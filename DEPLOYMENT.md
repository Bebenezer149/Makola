# Deployment checklist

What to set and check when deploying **Makola** (backend, Render) and **Blue-space-frontend** (Vercel).
Deploy the backend first: the frontend depends on new API fields and endpoints.

---

## 1. Before you deploy

- [ ] Use PHP 8.4.1 or later for Composer operations; the locked dependencies require it. The Docker image uses the PHP 8.4 FPM series.
- [ ] **Commit `vendor/` removal.** `vendor/` is no longer tracked (it was already in `.gitignore`). The Docker image runs `composer install --no-dev`, so nothing else is needed — the commit will show ~7,500 deleted files under `vendor/`, which is expected.
- [ ] **Run the tests locally**: `composer install && php artisan test` (all should pass).
- [ ] **Build the frontend locally**: `npm run build` in `Blue-space-frontend`.
- [ ] **Check no secrets are committed** — `.env.example` must contain empty values only.

---

## 2. Backend (Render)

### Environment variables

These must exist in Render → Environment. Names with hyphens are intentional (they match the live setup).

| Variable | Required | Notes |
|---|---|---|
| `APP_KEY`, `APP_ENV=production`, `APP_DEBUG=false` | Yes | Already set by `render.yaml`. |
| `APP_URL` | Yes | `https://makola-pzk5.onrender.com` (set in `render.yaml`). |
| `FRONTEND_URL` | Yes | `https://www.bluespace.live` — used in SMS links, password-reset links and payment redirects. |
| `CORS_ALLOWED_ORIGINS` | Yes | `https://bluespace.live,https://www.bluespace.live` (add a Vercel preview domain if you test previews against production). |
| `DB_URL` / `DB_CONNECTION=pgsql` | Yes | PostgreSQL connection URL. For Supabase, include `sslmode=require`. |
| `X-API-PUBKEY` | Yes | Moolre public key (payment links, name validation, status checks). |
| `PRIVATE` | Yes | Moolre private key (transfers, status checks). **Status checks now send this** — without it, payment confirmation fails. |
| `ACCOUNTNUMBER` | Yes | Moolre account number. |
| `MOOLRE_EMAIL` | Yes | Email on the Moolre account. |
| `MOOLRE_API_VASKEY` | Yes | Moolre SMS key (OTP, order SMS). |
| `MOOLRE_CALLBACK_URL` | Optional | Defaults to `https://makola-pzk5.onrender.com/api/moolre/callback`. Set it if the backend host changes. |
| `MOOLRE_BASE_URL` | Optional | Defaults to `https://api.moolre.com`. |
| `MOOLRE_API_USER` | Optional | Defaults to `bluespace0fficial`. |
| `MOOLRE_SENDER_ID` | Optional | SMS sender name, defaults to `BlueSpace`. |
| `RESEND_API_KEY`, `MAIL_FROM_ADDRESS`, `MAIL_MAILER=resend` | Yes | Password-reset and support emails. |
| `SUPPORT_EMAIL` | Optional | Inbox for storefront **Contact support** and **Report abuse** messages. Set it to enable email notifications; if unset, messages are still saved in `store_reports` and a warning is logged. |
| `SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION` = `database` | Yes | Already in `render.yaml`. |

> The old unused names `MOOLRE_URL`, `X-API-USER` and `SENDER_ID` are no longer read. Leave or delete them — they have no effect.

### Database migrations

Laravel migrations run automatically on container start (`.docker/entrypoint.sh`). For an existing Supabase database, execute the SQL files in `supabase/migrations/` through the Supabase SQL Editor in filename order before deploying.

The scripts are safe to re-run and add their corresponding Laravel migration names to `public.migrations` in the same transaction. This prevents startup `php artisan migrate` from trying to apply the same changes again. They assume the existing Laravel schema and `public.migrations` table are present.

- `2026_11_30_000001_create_store_events_table` — storefront analytics (Insights page).
- `2026_12_01_000001_create_store_reports_table` — support requests and abuse reports from storefronts.
- `2026_12_01_000002_create_shared_carts_table` — "Buy for me" shared carts.
- `2026_12_01_000003_create_store_reviews_table` — verified buyer ratings of sellers.
- `2026_12_01_000003_add_cod_checkout_and_debt_tracking` — Pay on Delivery handoff codes, seller debt reservations, and payment audit transactions.

The scripts cover commission totals, storefront analytics, order token expiry, payment methods, user roles, and buyer-account linkage. Existing payment rows are backfilled to `MOMO` before the payment-method constraint is applied.

For Stock Up and business profiles, apply `supabase/migrations/20261214000001_add_stock_up_and_business_profile.sql` through the Supabase SQL Editor before deploying the corresponding application code. It adds Enterprise/Micro Store profile fields, reseller applications and linked listings, and per-order-item settlement snapshots.

If you need to apply them by hand instead (e.g. before the deploy, or on a database Laravel can't reach), use the SQL scripts in `database/sql/`:

- `postgres_up.sql` / `postgres_down.sql`: production (Render Postgres). The up script runs in one transaction and refuses to run if the migrations are already applied.
- `mysql_up.sql` / `mysql_down.sql`: local MySQL/MariaDB.

Both up scripts also record the migrations in Laravel's `migrations` table, so the automatic `migrate` on the next deploy skips them. The down scripts **delete all data** in these four tables.

### Scheduler (new)

The image now runs `php artisan schedule:work` under supervisord (`.docker/supervisor.conf`). It runs:

- `payouts:reconcile` every 5 minutes — settles PENDING payouts with Moolre (released or refunded) and logs any pending for over a day.

Nothing to configure, but note: **Render's free plan sleeps idle services, and the scheduler doesn't run while asleep.** Pending payouts are settled when it wakes. Consider a paid instance (or an external cron hitting the service) if timely reconciliation matters.

### Do NOT run in production

- `php artisan db:seed --class=LocalDemoSeeder` — demo data for local testing only (it refuses to run when `APP_ENV=production`).

---

## 3. Frontend (Vercel)

### Environment variables

| Variable | Required | Notes |
|---|---|---|
| `VITE_API_URL` | Yes | `https://makola-pzk5.onrender.com` (the `/api` suffix is added automatically). |
| `VITE_CLOUDINARY_CLOUD_NAME` | Yes | Product images, store photo and **store banner** uploads. |
| `VITE_CLOUDINARY_UPLOAD_PRESET` | Yes | Must be an **unsigned** upload preset. |
| `VITE_POSTHOG_KEY` / `VITE_POSTHOG_HOST` | Optional | Product analytics; disabled when unset. |

Vite bakes these in at build time — **redeploy after changing them**.

### Clean-ups (optional)

- `api/[...path].js` and `api/proxy.js` proxy to the dead `makola-2.onrender.com` host and are unused (the app calls the API directly). Safe to delete.

---

## 4. After deploying — smoke test

Backend:

- [ ] `https://makola-pzk5.onrender.com/up` returns 200.
- [ ] Render logs show `Running database migrations...` with no errors, and supervisord starting `php-fpm`, `nginx` and `scheduler`.

Payments (**most important** — confirmation now depends on the Moolre status API):

- [ ] Place a small real order on a test store and pay with MoMo.
- [ ] The order appears in the seller's **Orders** page as paid (the Moolre callback re-checks the status with Moolre before marking it paid).
- [ ] If it stays unpaid: check `PRIVATE` / `X-API-PUBKEY` are set, and that Moolre's callback URL points at `makola-pzk5`.

Payouts:

- [ ] Withdraw a small amount. It should end as **RELEASED**, or show "being processed" and settle within ~5 minutes via the scheduler.
- [ ] A pending payout must **not** be refunded while Moolre still reports it as pending (txstatus 0).

Seller features:

- [ ] Upload a **store banner** from Profile and check it shows on the storefront.
- [ ] Visit a storefront from another browser, then check the seller's **Insights** page records the visit.
- [ ] Products and Orders pages: filters, list/grid toggle and pagination work.

Shoppers:

- [ ] Storefront → add to cart → button shows **Added to cart** → change quantity in the cart → checkout form validates the phone number → redirects to MoMo payment.
- [ ] Marketplace product cards link to the right store.
- [ ] **Buy for me:** in the cart, choose *Buy for me*, create a link, open it in another browser and pay. The order should arrive with the requester's delivery details and a note saying who paid.
- [ ] **Ratings:** open a delivered order's confirmation link (`/confirm-order/{token}`), rate the seller, and check the stars appear in the store header, the Reviews section and the seller's Insights page.
- [ ] Storefront footer → **Report this store** sends a report, shows a reference (e.g. `BS-R-00001`), and the email arrives at `SUPPORT_EMAIL`.

---

## 5. Follow-ups worth scheduling

- [ ] **Privacy policy:** mention that anonymous visit statistics (store views, product views, traffic source) are shared with the store owner.
- [ ] **Fix `render.yaml`** `APP_URL` (see above) so a fresh Render deploy points at the right host.
- [ ] Reviews can be hidden by setting `store_reviews.is_hidden = 1` (e.g. abusive content); there is no admin screen for this yet.
- [ ] Reports are only emailed and stored — there is no admin screen yet. Decide who triages them and how (`store_reports.status` is `open` by default).
- [ ] Failed payments leave the order PENDING with its stock still reserved — consider releasing stock when a payment fails.
