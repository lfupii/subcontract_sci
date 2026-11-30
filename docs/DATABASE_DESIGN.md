# Proposed Database Design

This document began as a proposed design. The currently used relational schema is applied through Laravel migrations to the local SQLite database.

Implementation note: Phases 1–8 currently use local SQLite. In addition to import batches, current orders and size details, immutable snapshots, PRINT requirements/traces, movement ledger, audit logs, and catalogs, the schema now includes vendor-scoped contracts, vendor production records/history, daily plans, and priority interventions. Real MySQL remains a later migration/deployment task.

## Design principles

- MySQL is the operational source of truth after an approved import.
- Preserve each source workbook import as a versioned batch; keep the uploaded artifact reference, file hash, parser version, approval state, actor, timestamps, and row-level errors.
- Keep original order quantities and imported current balances in distinct records. Never infer completion from a missing row.
- Use relational size records and size-level quantities; do not create a column per size.
- Retain source workbook, sheet, row, cell, raw value, and formula/cache metadata where needed to explain imported values.
- Store transaction-like compound movements append-only, using DECIMAL for KG and integers for pairs unless fractional quantities are confirmed.
- Use foreign keys, unique constraints scoped to real stable identifiers, and transactions for applying imports and stock movements.

## Proposed entities

### Identity and reference data

- `users`, `roles`, `permissions`, `role_user`, `permission_role` (or an established Laravel authorization package).
- `vendors`: distinct records for ZHENTAI, WASA, KUMKANG; vendor code unique.
- `components`: OS, FB, ST; link allowable vendor/component combinations via `vendor_components`.
- `subcontract_contracts`: vendor-owned contract code, component, source reference, number/year, and status. Contract code uniqueness is scoped to vendor. The KKI workbook maps to KUMKANG/ST/KK013 (13); MPS rows link by their own `contract_ref` plus resolved vendor.
- `compound_formulas` and `compound_colors`: independent active/archive catalogs for material formula codes and compound colors. They are separate from product color catalogs; imported PRINT values seed new entries when needed.
- `models`, `colors`, `toolings`, `compound_formulas`.
- `size_families`, `sizes`: size labels and family ordering; source-specific aliases retained in mapping metadata.

### Orders and MPS versions

- `import_batches`: import type, file metadata/hash, status (uploaded/validated/preview/approved/applied/rejected), source version/period, user and timestamps.
- `import_rows` or domain snapshot rows: workbook sheet, row number, raw identifier and validation result.
- `orders`: stable internal ID, component, vendor, nullable contract, PSHEET identifier, barcode, tool, style, model, product/color references, RP Week, PSD, process, active/review state. Avoid assuming PSHEET alone is globally unique until confirmed.
- `order_versions`: imported order metadata per MPS import batch, source identifiers, normalized fields, and audit lineage.
- `order_size_quantities`: order version, size, original quantity.
- `order_size_balances`: order version, size, latest balance value plus explicit state (numeric/blank/formula-unavailable/column-missing), source location.

The most recent approved version is the current operational reference. Historical versions remain queryable. Apply must be atomic and must preserve unresolved differences for review.

### Compound reporting and movements

- `compound_report_batches`: vendor, component, reporting period, source file/import batch, status.
- `compound_requirements`: report batch, vendor, nullable contract, component, tooling, formula, model, color, reported pairs, reported required KG, calculation trace.
- Optional `compound_requirement_order_links`: relationship from aggregated report line to one or more source PSHEET/orders, only after mapping rules are confirmed.
- `compound_movements`: append-only movement with movement type (dispatch/receipt/return), vendor, nullable contract, compound identity, report link where known, date, quantity KG, reference, actor, and notes. Do not overwrite a dispatch when actual receipt differs; record separate movement.
- `compound_lots` only if lot/batch traceability is confirmed.

### Production and planning

- `vendor_production_records` and `vendor_production_history`: vendor, contract, component, model/color, current status, planned/actual quantity, dates, notes, updater, and immutable status history.
- `vendor_daily_plans`: contract-scoped today/tomorrow plan separate from actual status.
- `production_priorities`: each planner intervention, original/assigned priority, reason, author, and vendor response/time.
- RP Week and PSD can initially be queried from versioned order data; introduce schedule override tables only if users need separate manual planning values.

### Traceability

- `audit_logs`: user, action, entity, entity ID, old/new values, reason, timestamp.
- `attachments` and `notifications` only as concrete workflows are implemented.

## Important relationships and constraints

- Vendor and component records remain separate; both WASA and KUMKANG may map to ST.
- One vendor may have multiple concurrent contracts. Orders from the combined balance workbook link only through their explicit contract reference and resolved vendor; they are not assigned to KK013 as a group.
- Enforce uniqueness for a size within an order version and for a report line only using an approved composite business key.
- Avoid cascading deletion of imported versions, orders, and movements. Prefer inactive/reversal records.
- Use a transaction when approving/applying an MPS batch or writing related movements.
- Model current balances as imported facts at a version; do not mutate a prior snapshot.

## Decisions required before migrations

Confirm PSHEET identity/splitting, duplicates and add-order semantics, vendor-specific uniqueness, date types, the boundary between current order and balance snapshots, compound line-to-PSHEET traceability, and whether compound lots are tracked. These are listed in `BUSINESS_ANALYSIS.md`.
