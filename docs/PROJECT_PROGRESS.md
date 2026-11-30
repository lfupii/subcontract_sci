# Project Progress

## Current phase

Phases 0–8 have a local implementation/verification pass. The project remains on SQLite and local development servers. Real MySQL, hosting, and domain setup remain deferred to the final phase as requested.

## Completed phases

- **Phase 0:** inspected the two source workbooks and documented mappings, rules, and open business questions.
- **Phase 1:** Laravel API, Next.js UI, SQLite, Sanctum login, internal roles, master catalogs, and live dashboard.
- **Phase 2:** MPS/balance preview, comparison, approved apply, original/balance size rows, dynamic sizes, and order snapshots.
- **Phase 3:** PRINT compound requirements and source formula/value trace; imported contract KK013.
- **Phase 4:** contract-aware append-only dispatch, receiving, and return ledger.
- **Phase 5:** vendor accounts scoped to one vendor, production status/history, daily/next-day plans, priorities, and vendor responses.
- **Phase 6:** RP Week and PSD views, due buckets, outstanding balances, and evidence-based compound readiness.
- **Phase 7:** expanded database-backed KPI dashboard and CSV report exports.
- **Phase 8:** PHP syntax, Next.js production build, Laravel feature tests, API/export smoke checks, and local run documentation.
- Compound formula/color masters are separate from product colors, preloaded from imported values, and connected to warehouse movement forms. CRUD includes edit, soft archive, and restore with audit history.

## Contract model and imported local data

The user's clarification is now represented in the schema: each contract belongs to one vendor and component; vendors can have multiple concurrent contracts. The KKI PRINT workbook is KUMKANG/ST contract **KK013**, number **13**. The MPS balance workbook is an aggregate across vendors/contracts, so each applied order is linked using its own parsed `contract_ref` and resolved vendor, never wholesale-assigned to KK013.

The backfill produced 31 vendor-scoped contract records and linked all 1,104 already-applied order rows. The 33 KKI PRINT requirement rows link to KK013. No operational movements, production plans, vendor accounts, or user-entered sample data were added during verification.

## Current import results

- `Balance Order Subcontract 1013.xlsx`: 2,256 rows parsed; 1,104 applied locally; 1,152 held for supplier/PSHEET review.
- `KK013 (2026) SUBCONT ST KKI MPS NOV.xlsx`: 33 PRINT rows applied for KUMKANG/ST/KK013; all retain source calculation trace.
- Compound catalogs currently contain 8 formula codes and 23 PRINT color values. New values from approved reports are captured automatically.
- No blank/missing PSHEET is considered fulfilled. Missing rows remain review conditions.

## Implemented features

- Admin creates internal and vendor user accounts. Vendor account queries and writes are restricted to the linked vendor.
- Contract codes are unique within a vendor, not across all vendors.
- Production plans remain separate from actual status records; actual status changes have history.
- Planner/admin priority intervention requires a reason and stores the vendor response.
- RP Week is labeled as the company's internal assembly target.
- PSD deadline buckets use outstanding balances and do not treat a deadline as proof of completion.
- Compound readiness is shown only when a contract/vendor/component/model/color match exists. Received KG is net of recorded returns.
- Compound formulas and colors can be added or archived from Master Data; archiving preserves historical movement/report values.
- CSV reports cover MPS/orders, size balances, outstanding orders, RP Week, PSD, compound requirements/movements/returns, production, plans, priority history, and imports.

## Known limitations and business validation

- 1,152 MPS rows remain held because of unresolved supplier mapping and ambiguous/combined PSHEET identity.
- Source size headers overlap M/C/J/W families. The importer preserves aliases; the business owner must confirm interpretation for reporting.
- Formula results depend on workbook cached values. Missing or erroneous formula values stay in review.
- KKI reported KG is preserved and traceable. The calculation/rounding policy needs owner validation before it is treated as certified.
- Compound PRINT lines aggregate PSHEETs. Readiness matching can identify contract/model/color, but cannot safely apportion one report line's KG to each individual PSHEET.
- PDF export is not implemented. Chart-based analytics, production backup automation, and high-volume queue processing remain for later hardening.
- Vendor workflow endpoints are isolated and implemented, but only the local admin account exists in the current database. Create real user accounts when ready to trial with named staff/vendors.
- The current local admin is `admin@local.test` / `password`; replace these before any shared deployment.

## Database changes

Added `subcontract_contracts`, vendor production records/history, daily plans, production priorities, `compound_formulas`, and `compound_colors`. Orders, compound requirements, and compound movements may link to a contract. Source contract references were backfilled without discarding their raw value. Existing imports, order versions, size balances, compound traces, and audit rows remain intact.

## Verification results

- PHP syntax checks passed for application, routes, migrations, and tests.
- Laravel feature suite: 5 tests, 24 assertions passed; includes vendor order/contract isolation and compound-master create/update/archive/restore permissions.
- Next.js production build, TypeScript checks, and ESLint passed. The existing dynamic API-row page retains scoped lint suppressions for `any`/HTML apostrophes and the intentional client-session/page-fetch effects.
- Local API health returned HTTP 200 and `database: sqlite`.
- Authenticated contracts and planning endpoints returned HTTP 200; 1,104 orders reported with 0 rows lacking a matched contract among applied rows.
- PSD, size-balance, and import CSV exports returned HTTP 200.
- Local frontend returned HTTP 200 at `http://127.0.0.1:3000`.
- No real MySQL, hosting, domain, deployment, or backup service was used.

## Recommended next steps

1. Review the 1,152 held MPS rows and ambiguous size families.
2. Validate compound KG calculations and contract-level readiness with approved examples.
3. Trial production/plan/priority and return workflows with staff accounts created from User Management.
4. Add PDF exports where operationally useful and rehearse backup/restore before any deployment phase.
