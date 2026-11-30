# System Architecture Proposal

## Current state

Initial discovery found no frontend/backend source, package manifests, environment configuration, migrations, or API definitions in this workspace. The requested stack is now scaffolded locally as Next.js + React + TypeScript + Tailwind and a Laravel REST API with Sanctum. MySQL is not connected; the local app uses SQLite as the user requested.

## Proposed target

```text
Browser
  └── Next.js / React / TypeScript UI
       └── authenticated REST calls (Sanctum)
            └── Laravel API
                 ├── application services (imports, comparison, approval, ledger)
                 ├── authorization and validation
                 ├── MySQL (orders, snapshots, reporting, movements, audit)
                 └── queued import processing for large workbooks
```

The local implementation uses a SQLite database at `backend/database/database.sqlite`; it does not connect to a real MySQL server. MySQL setup and hosting/domain deployment are deferred to the final phase at the user's direction. Use modular feature areas within Laravel rather than microservices. Workbook-specific parsers live behind an import service, and frontend import preview and approval are separate steps.

## Import flow

Upload and secure the file → identify workbook/import type and sheets → parse into a non-operational staging batch → validate source structure, row identifiers, sizes, formulas and cached values → produce a difference report against the latest approved version → require authorized approval → apply in a transaction → retain batch, raw-source lineage and errors. Large files may be queued after the preview workflow is established.

For formulas, retain formula text and cached values. Required missing or error cached values become validation issues; they are not zero. Use workbook recalculation only after validating its compatibility with the supplied formulas.

## Security and operations

Use Sanctum authentication, policy-based authorization, server-side validation, upload type/size checks, storage outside the public web root, rate limiting, audit records, and vendor scoping on every vendor-visible query. Use database transactions for imports and movements. Do not expose vendor records across tenants. Deployment, secrets, backup, queue and mail configuration remain undecided because no runtime target or infrastructure details were present.

Current API access is limited to authenticated internal roles. Vendor portal access and vendor-scoped views are not implemented in Phases 1–4.

## Proposed module boundaries

1. Identity and access
2. Master data (vendors, components, models, colors, sizes, formulas, toolings)
3. MPS and balance orders
4. Workbook import, staging, comparison, approval, history
5. Compound reporting and requirement calculations
6. Compound warehouse movements
7. Vendor production plans and updates
8. RP Week / PSD monitoring and alerts
9. Reports and exports
10. Audit and system settings

## Architecture decisions for Phase 1

Before writing the foundation, confirm the code repository location (the current directory contains only workbooks/docs), target deployment environment and supported PHP/Node/MySQL versions. Then scaffold/configure the agreed stack without assuming undocumented hosting, authentication provider, or existing database. See `DEVELOPMENT_ROADMAP.md` for the proposed sequence.
