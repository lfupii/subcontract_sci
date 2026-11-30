# Excel Data Mapping

## Reviewed files

| Workbook | Observed purpose | Key sheets |
|---|---|---|
| `Balance Order Subcontract 1013.xlsx` | MPS, current order and outstanding size balance, supplemental production and estimate views | `SUMMARY`, `OS`, `ST`, `FB`, `OS Add`, `ST Add`, `FB Add`, `Cooking`, `Cooking dummy`, `PL`, estimates |
| `KK013 (2026) SUBCONT ST KKI MPS NOV.xlsx` | KUMKANG strap contract/compound report | `PRINT`, `DOC BEFORE CONTRACT`, `DOC AFTER CONTRACT`, `Total Psheet`, `GRAMASI STD`, `PSHEET` |

## MPS production tabs: OS, ST, FB

| Source location | Meaning observed | Import note |
|---|---|---|
| A | MPS FIX/month or source marker | Values vary (`2026 JUL`, `ADD`). Keep raw value and source sheet. |
| B | PSHEET | Some add rows contain comma-separated identifiers. Needs split/identity decision. |
| C | Barcode | Can be blank. |
| D | Tool number | Preserve as text. |
| E | Style code | Preserve source value. |
| F | Model | Model name. |
| G | Style name | Can be blank. |
| H | Product/color | Component tab dependent. |
| I | OS/ST/FB color | Component-specific color. |
| J | RP Week | Excel date serial in inspected records; preserve raw and normalize only after confirming intended date semantics. |
| K | PSD | Excel date serial in inspected records. |
| L | Process | Mix of process labels and values. |
| M | Current Qty Order | Often formula sum of original sizes; some sheets have direct values. |
| N:AE | Original order size values | Separate from balance. Multirow headers in rows 2–4. |
| AF | Vendor contract reference | KK/vendor contract identifier, varies by row; trailing annotations can mention cancellation. The raw reference is preserved and the normalized code/year is linked to a vendor-specific contract. |
| AG | Compound formula/material | Examples include `150X4`, `150FA`, `160FS`. |
| AH:AY | Balance size values | Separate latest remaining obligation block; same multirow size heading pattern with shifted positions. |
| AZ | Total Balance | Formula total of balance block on observed rows. |
| BA:BE | Operational/update fields | Labels differ between component tabs. Preserve raw columns and do not assume standardized semantics. |
| BF | TODAY() formula | Workbook calculation field, not order date. |

Size headers are not a flat header row. Example: `N3:AC3` labels the M size sequence, row 2 adds C/J families in overlapping positions, and row 4 adds W sizes. The parser stores the position's possible labels together (for example `M4 / C4 / W4`) rather than silently choosing one family; `header_aliases` preserves each source label. Do not assume a universal hardcoded size list.

### Related MPS workbook sheets

- `OS Add`, `ST Add`, `FB Add`: similar layout but add-order semantics and additional columns vary. Need explicit row type/source mapping.
- `SUMMARY`: supplier/tool/model/color aggregation and contract/unbalance formulas; likely a derived view.
- `Cooking` / `Cooking dummy`: PSHEET size-level balance view with a different row/header layout.
- `PL`: PSHEET/color size quantities, with contract lookups to component sheets; source purpose and authority need confirmation.
- `Est OS`, `Est ST`, `Est FB`, `Est ST WS`, `Est ST KKI`: arrival/capacity estimate tables, not core order records.
- `Perizinan`: on-hand order summary by tool/color with order, subcontract, new order, total, and unbalance.

## KKI vendor report

### PRINT

| Column | Field |
|---|---|
| A | Row number |
| B | Tooling |
| C | Formula material |
| D | Model name |
| E | ST color |
| F | Quantity in pairs |
| G | Total KG |

Rows 3 onward link to `DOC BEFORE CONTRACT`; import formula and cached result when available, along with source cell/formula metadata. Do not treat a missing cached formula value as zero.

### DOC BEFORE CONTRACT and Total Psheet

`DOC BEFORE CONTRACT` has tooling, formula material, model, color, pairs, need/actual KG, loss, additional KG, washing material, total KG, and per-pair consumption/waste calculations. Visible logic includes `ROUNDUP(J*4.5%,0)`, an additional amount selected by a pairs threshold (10 or 15), a washing-material amount, and total KG as a sum of components. Some formula cells have cached values; some formulas are absent or unresolved in cached output. The business owner must validate the precise source-of-truth and rounding policy before implementation.

`Total Psheet` groups size totals from `PSHEET` by tooling/part/model/formula/color and uses `GRAMASI STD` references. This provides the current observed lineage from individual PSHEET size quantities to grouped reporting pairs and then PRINT. It does not establish a universal mapping across other vendors/files.

### Formula and value handling

Both files contain formulas and cached calculated values. A reliable importer should retain raw formulas, cached values, cell types, source coordinates, and a parse status. If a required result is unavailable or a formula error is cached, mark the row for review. Recalculate only with a validated compatible calculation engine and compare results against approved workbook examples.

## Mapping status

The mappings above are structural observations, not approved operational rules. The user clarified that the KKI workbook is contract KK013/number 13 and that the balance workbook combines all vendors/contracts. Applied balance rows are linked using the source `contract_ref` plus the importer-resolved vendor; they are not assigned as a single contract.

Implementation status: the local parser stores primary size labels and alternative header aliases, extracts cached formula results, and stages records requiring supplier/PSHEET resolution. In the supplied MPS file, 1,152 rows remain held. Thirty-one vendor-scoped contract records were derived from the 1,104 applied rows' explicit contract references. The KKI PRINT parser stores its reported pairs/KG and formula/value lineage from the linked calculation sheets and links all 33 rows to KUMKANG/ST/KK013.
