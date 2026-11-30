# Subcontract Production & Compound Management

Local development workspace using a Next.js UI and Laravel API. **The app uses only local SQLite** at `backend/database/database.sqlite`. No production MySQL connection, hosting, or domain is configured.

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

Open http://127.0.0.1:3000. Local-only development login: `admin@local.test` / `password`. Replace/remove this seed account before any shared or hosted use.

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
