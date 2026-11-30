# Business Analysis

## Scope and evidence

Phase 0 reviewed the two workbooks present in this workspace:

- `Balance Order Subcontract 1013.xlsx`
- `KK013 (2026) SUBCONT ST KKI MPS NOV.xlsx`

At initial discovery, the workspace contained no application source, dependency manifests, database configuration, or project documentation; it was also outside the Git repository discovered at `/Users/luthfifadhlurrohman`, and no adjacent project was modified. Findings below come from workbook sheet names, visible cell values, formulas, cached formula results, and workbook relationships. Phases 1–4 have since added the local application here.

## Business workflow understood

MPS FIX establishes the order reference and dates. PSHEET rows and size quantities describe the order. Current size-level balances represent remaining obligations and must stay separate from historical original quantities. Vendor PRINT reports group work by tooling, compound formula, model, and color and provide pairs and KG. Compound then moves through dispatch, vendor receipt, production, and return transactions. RP Week is the company's internal assembly target; PSD is the finished-goods export target.

The application should treat imported workbooks as versioned source evidence, not as the operational database. Imports should be previewed and compared before applying a transaction. Missing rows or cells must remain review conditions, not implied completion.

### Contract identity clarification from the user

`KK013 (2026) SUBCONT ST KKI MPS NOV.xlsx` represents work contract number 13 (`KK013`) for KUMKANG/ST. `Balance Order Subcontract 1013.xlsx` is a combined balance source across multiple contracts and vendors. A vendor can have several contracts running concurrently. Therefore:

- Contract is a separate entity owned by a vendor and component; contract codes are scoped to the vendor.
- Each applied MPS row is linked through its own `contract_ref` and the vendor resolved by the MPS import. The combined balance workbook is never assigned wholesale to KK013.
- Each PRINT import can be linked to the contract named by its report file, with KK013 parsed as the contract code and number.
- Production plans, statuses, priorities, compound requirements, and movements can retain a contract link.
- A source contract code can appear under different vendors without merging their records.

## Workbook findings

### MPS and balance workbook

The workbook contains `SUMMARY`, `OS`, `ST`, `FB`, `OS Add`, `ST Add`, `FB Add`, `Est OS`, `Est ST`, `Est FB`, `Est ST WS`, `Est ST KKI`, `Perizinan`, `Cooking`, `Cooking dummy`, `PL`, and additional sheets. The production sheets do not share identical dimensions or all the same data populations.

`OS`, `ST`, and `FB` have the following metadata in columns A:M: MPS FIX/month, PSHEET, barcode, tooling, style code, model, style name, product color, component color, RP Week, PSD, process, and current order quantity. The `* Add` tabs have the same broad production layout but include add-on records and variable extra fields. Treating the add tabs as ordinary rows without a source-type marker would lose meaning.

The size structure is a multirow header. In the inspected OS/ST/FB sheets:

- Original order sizes are in `N:AE`.
- The latest balance-size block is in `AH:AY`.
- `AF` carries a contract/reference value and `AG` a compound formula/material value.
- `AZ` is total balance; `BA:BE` contain scan, update/status, schedule or balance annotations (labels vary by component sheet); `BF` contains a TODAY formula.
- Size labels are distributed across rows 2–4 and combine size families such as M, C, J, and W. The same column positions can have layered family headers, so parsing must preserve the header context and determine which size applies to a record.
- Original total order is formula-derived from the original-size block; total balance is formula-derived from the separate balance block.

Observed values include blank cells, explicit zeros, formulas, and cells with cached formula results. These must be distinguished during import. Some current order and update fields are formulas, so formula caches alone are not sufficient evidence of business meaning.

`SUMMARY` aggregates supplier, tooling, model, product color, contract quantities, and unbalance. `Cooking` and `Cooking dummy` contain PSHEET-level balance matrices with their own multirow size headings. `PL` contains PSHEET/color production quantities by size, with contract lookups. They appear operationally related but their reconciliation rules should be confirmed before making them authoritative inputs.

### Vendor compound reporting workbook

The workbook includes `PRINT`, `DOC BEFORE CONTRACT`, `DOC AFTER CONTRACT`, `Total Psheet`, `GRAMASI STD`, `PSHEET`, and supporting conversion, material, and calculation sheets.

`PRINT` is a compact report with one row per tooling/formula/model/color: tooling, formula material, model, strap color, pairs, and total KG. Its data cells link to `DOC BEFORE CONTRACT` and contain cached results. This is direct evidence that PRINT is the source report view, while the detailed calculation and pair aggregation live in linked sheets.

`DOC BEFORE CONTRACT` carries pairs and compound calculation fields including need/actual KG, 4.5% loss, an additional 10–15 KG, washing materials, and total KG. The visible formulas use thresholds and rounding, and examples show the total is not a simple fixed KG-per-pair conversion. `Total Psheet` aggregates PSHEET quantities by tooling, part, model, formula, and color; size quantities are summed from the PSHEET sheet. It also references `GRAMASI STD` to obtain weight/reference data. Formula results are cached in the workbook, but formula cache correctness and workbook recalculation behavior still need validation with the owner.

The present KKI file is a strap report for KUMKANG. It does not establish that all vendor reporting templates or component types share this layout.

## Proposed business entities

Use versioned import batches and snapshots; normalized vendor, component, model, color, size, PSHEET/order, size-level order quantity, and size-level balance records; compound reporting batches and requirement lines; and append-only compound movement records for dispatch, receiving, and return. Preserve raw source identifiers and row/sheet coordinates for traceability. Production plans and actual status history should remain separate. Details and constraints are in `DATABASE_DESIGN.md`.

## Unresolved business rules

1. Confirm the stable PSHEET identity when a row has multiple PSHEETs in one cell, a blank PSHEET, or an add-order row. Is each comma-separated PSHEET a separate order record?
2. Confirm the correct treatment of duplicate PSHEETs across base and `* Add` sheets and whether add rows modify existing orders or always create separate obligations.
3. Confirm which date/quantity fields are authoritative when a workbook includes formulas, manual overrides, comments, or update columns. Confirm how week-like RP values are represented and whether they need a year.
4. Confirm whether `AH:AY` is always the authoritative latest balance block for OS/ST/FB and how component-specific header differences should be interpreted.
5. Confirm the intended semantics of blank balance cells versus zero, formulas returning empty strings, and missing size columns. Application rule will be: unknown stays unknown pending approval, never silently zero.
6. Confirm if `Cooking`, `Cooking dummy`, or `PL` are supplemental reports or authoritative balance/production inputs, and how to reconcile differences with the main component tabs.
7. Confirm compound KG calculation and rounding policy, including the 4.5% loss, 10/15 KG additional amount, washing material, `GRAMASI STD`, formula overrides, and any user edits. Validate against representative approved examples.
8. Confirm how reporting lines map to PSHEETs and orders where the report aggregates several PSHEETs into a model/color/tooling/formula group.
9. Confirm dispatch, vendor receipt, return, and inventory quantity units, partial receipt/return rules, and whether compound identity requires batch/lot tracking.
10. Confirm the division of responsibility for vendor plans, production updates, receiving confirmation, and compound returns. Local vendor roles are now vendor-scoped; user workflow trials remain pending.

## Phase 1 proposal

Phases 1–4 have since been implemented in this workspace using Next.js, Laravel, and local SQLite, as directed by the user. The provided MPS import applied only unambiguous rows; unresolved rows remain staged. Compound report rows preserve the workbook's reported KG and formula lineage without asserting that the business calculation policy is fully validated. No real MySQL connection or hosting/domain deployment was made. See `DEVELOPMENT_ROADMAP.md` and `PROJECT_PROGRESS.md`.
