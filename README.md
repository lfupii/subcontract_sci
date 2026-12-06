# Subcontract Production & Compound Management

Subcontract Production & Compound Management uses a Next.js UI and Laravel API. Local development uses SQLite at `backend/database/database.sqlite`; production deploys through GitHub Actions to cPanel and uses the configured MySQL database.

## Start locally

Run once after checkout:

```bash
cd backend
composer install
php artisan migrate --seed
```

Terminal 1:

```bash
cd backend
php artisan serve --host=127.0.0.1 --port=8000
```

Terminal 2 (Node.js 20.9+; this workspace uses Node 22):

```bash
cd frontend
npm install
npm run dev -- --hostname 127.0.0.1 --port 3000
```

Open http://127.0.0.1:3000. The local development seeder creates `admin@local.test` / `password`; never use that local account on the hosted site. New signups wait for admin approval before they can view any data. Once approved, admins assign `read`, `write`, or `admin`. Admin accounts are provisioned from the `INITIAL_ADMIN_NAME`, `INITIAL_ADMIN_EMAIL`, and `INITIAL_ADMIN_PASSWORD` deployment secrets; change those GitHub Actions secrets and deploy again if the admin login needs recovery. An admin can assign `read`, `write`, or `admin`, and reset passwords to unlock accounts.

## Implemented locally

- Separate ZHENTAI, WASA, KUMKANG vendor records and OS/FB/ST component masters, with model/color catalogs populated from approved imports.
- MPS and balance workbook preview, comparison, approval, size-level current data and historical snapshots.
- KKI PRINT import with source formula/value trace from PRINT, DOC BEFORE CONTRACT, Total Psheet and GRAMASI STD.
- Vendor-scoped contract masters. The supplied KKI report is contract KK013/number 13 for KUMKANG/ST; the balance workbook remains combined and each imported row links through its own vendor/contract reference.
- Append-only dispatch, receipt and return ledger entries with contract association, validation and audit logging.
- Vendor production statuses and history, daily/next-day plans, internal priority interventions, and vendor responses.
- RP Week and PSD monitoring with outstanding balances and contract-level compound readiness checks.
- CSV and XLSX report exports plus role-scoped vendor accounts.
- Ambiguous MPS lines stay in review and are excluded from operational records.

See [project progress](docs/PROJECT_PROGRESS.md) and [data mapping](docs/EXCEL_DATA_MAPPING.md).
