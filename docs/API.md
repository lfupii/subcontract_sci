# Local API

Base URL: `http://127.0.0.1:8000/api`. Except `GET /health` and `POST /login`, endpoints require a Sanctum bearer token. Login is limited to five attempts per minute. Admin, planner, compound, and warehouse roles operate across the internal workspace. Vendor users are restricted to their linked vendor's orders, contract list, compound data, production data, and exports.

## Authentication and accounts

- `POST /login` — JSON `{ "email": "...", "password": "..." }`; returns a bearer token.
- `POST /logout` — revokes the current token.
- `GET /user` — current account.
- `GET /users`, `POST /users` — admin-only account list and creation. Vendor accounts require a linked `vendor_code`.

## Master data and contracts

- `GET /reference` — vendor/component assignments and model/color dropdown catalogs. Vendor role gets only its own catalog.
- `GET /compound-masters/formulas` and `GET /compound-masters/colors` — active and archived compound master values.
- `POST /compound-masters/formulas` — `{ "formula_code": "150FA", "name": "optional", "notes": "optional" }`.
- `POST /compound-masters/colors` — `{ "name": "BLACK2", "notes": "optional" }`.
- `PUT /compound-masters/{formulas|colors}/{id}` — updates a formula or color.
- `DELETE /compound-masters/{formulas|colors}/{id}` — archives a value; historical movements and imported reports are retained.
- `POST /compound-masters/{formulas|colors}/{id}/restore` — reactivates an archived value. Admin and Compound Division can manage these catalogs.
- `GET /contracts` — vendor-scoped contracts.
- `POST /contracts` — admin-only; creates a contract for one vendor/component. The code is unique within the vendor, allowing different vendors to use the same code.

Contract identity is vendor-specific and separate from PSHEET identity. MPS `contract_ref` values are normalized into contract code/year while preserving the original reference. A report filename such as `KK013 (2026) ...xlsx` maps to contract `KK013`, number 13, for KUMKANG/ST. Orders in the combined balance workbook link only through their own source contract reference and resolved vendor.

## Orders and imports

- `GET /orders?search=...` — paginated PSHEET records; vendor users see only their own rows.
- `GET /orders/{id}/sizes` — dynamic size-level original quantity and latest balance.
- `GET /orders/{id}/versions` — immutable imported snapshots.
- `GET /imports` — import batch history (internal roles).
- `POST /imports` — multipart `file` (`.xlsx`/`.xlsm`, max 20 MB), `kind` (`mps` or `compound`), and vendor/component fields for compound reports. Returns staged preview/comparison.
- `POST /imports/{id}/apply` — applies only validated records in a database transaction. Held rows remain attached to the batch; missing source rows are not deleted.

## Compound and warehouse

- `GET /compound-requirements` — report rows, including linked contract and source trace.
- `GET /movements` — append-only dispatch, receipt, and return ledger plus summary by vendor, contract and compound identity.
- `POST /movements` — JSON `vendor_code`, `component_code`, optional `contract_id`, `movement_type`, positive `quantity_kg`, `movement_date`; tooling/formula/model/color/reference/notes are optional. Receiving and returns are limited by their prior movement quantities. Vendor accounts may create returns for their own vendor only.

The movement form uses the compound formula/color catalogs. New formulas and colors found in an approved PRINT import are added to the corresponding master. Compound colors are separate from product colors.

## Vendor production and planning

- `GET /production`, `POST /production` — current production status and actual quantity. Updates append `vendor_production_history` and audit rows. Statuses: Waiting, Preparing, Production, Completed, Hold.
- `GET /production-plans`, `POST /production-plans` — separate today/tomorrow plans, planned quantity, priority, and notes.
- `POST /production-plans/{id}/priority` — planner/admin intervention with priority and reason.
- `POST /production-plans/{id}/response` — vendor response on its own plan's latest intervention.
- `GET /planning` — RP Week and PSD targets, outstanding quantity, deadline buckets, contract mapping and compound readiness. RP Week remains an internal assembly target.

Compound readiness is shown only when order and PRINT data can be matched on contract, vendor, component, model, and color. It compares received less returns against that contract's reported KG; it is not an assembly-completion claim.

## Reports

`GET /reports/{type}/export` returns CSV or native XLSX (`?format=csv|xlsx`; CSV opens in Excel). Supported types: `orders`, `balances-by-size`, `outstanding`, `rp-week`, `psd`, `requirements`, `movements`, `returns`, `production`, `plans`, `priority-history`, and `imports`. Internal roles may pass `vendor`, `from`, and `to` query filters. Vendor accounts are always scoped to their own vendor. PDF export remains deferred.

## Local storage

The local database is SQLite in `backend/database/database.sqlite`. Uploads remain in local Laravel storage. No MySQL server, hosting, or domain is configured.
