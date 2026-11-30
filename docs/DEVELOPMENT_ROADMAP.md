# Development Roadmap

## Phase 0 — Project discovery and business analysis

**Complete.** Inspected the supplied MPS/balance and KKI PRINT workbooks and documented their known mappings and unresolved business rules.

## Phase 1 — Foundation

**Implemented locally.** Next.js UI, Laravel API, SQLite schema, Sanctum authentication, role checks, vendor/component/model/color catalogs, navigation, and database-backed dashboard. Real MySQL and hosting/domain are deferred as requested.

## Phase 2 — MPS and balance import

**Implemented locally with explicit review holds.** Preview/comparison/apply, original versus balance quantities by dynamic size, order details, and immutable snapshots. Existing workbook rows link to vendor-scoped contracts through the source contract reference. The combined workbook is not assigned to one contract.

## Phase 3 — Compound requirement

**Implemented for the supplied KKI PRINT workbook.** Imported 33 PRINT rows for KUMKANG/ST, preserving KG and formula/value lineage. The report is linked to contract KK013 (contract number 13). KG calculation policy remains a business validation item.

## Phase 4 — Delivery and warehouse

**Implemented locally.** Append-only dispatch, receipt, and return movements; optional contract association; quantity validation; vendor/component/contract checks; movement summaries; audit history. No demonstration movement was entered.

## Phase 5 — Vendor production monitoring

**Implemented locally.** Vendor-linked user accounts; vendor-isolated reads and writes; production statuses and history; today's/tomorrow's plans; searchable-from-master model/color choices; contract association; planner priority interventions and vendor responses. Duplicate active production records for the same vendor/contract/component/model/color are rejected.

## Phase 6 — RP Week and PSD

**Implemented locally.** Internal RP Week and export PSD views, outstanding balance totals, due-date buckets, and contract-level compound readiness. Readiness compares matched contract/vendor/component/model/color requirements against received KG net of confirmed returns. It does not infer readiness when mapping evidence is missing.

## Phase 7 — Analytics and reports

**Implemented locally.** Expanded executive KPI cards and CSV and native XLSX exports for order/MPS, size balance, outstanding PSHEETs, RP Week, PSD, compound requirements/movements/returns, vendor production/plans, priorities, and import history. PDF export and chart-based analytics remain deferred.

## Phase 8 — Quality and deployment readiness

**Local verification completed; production deployment remains deferred.** Laravel feature tests cover vendor data isolation, PHP syntax checks passed, Next.js production build/TypeScript/ESLint passed, authenticated endpoint and CSV/XLSX export smoke checks passed against SQLite, and login rate limiting was added. No MySQL, backup automation, hosting, domain, or production deployment was attempted.

## Remaining business validation

1. Confirm the compound KG calculation and rounding policy against approved workbook examples.
2. Confirm interpretation of overlapping M/C/J/W size aliases and combined/duplicate PSHEETs.
3. Confirm whether `contract_ref` normalization for exceptional source references needs a manual alias mechanism.
4. Validate readiness matching for orders where PRINT aggregates several PSHEETs.
5. Validate all role workflows with real IP Planner, compound, warehouse, and vendor users before deployment.
