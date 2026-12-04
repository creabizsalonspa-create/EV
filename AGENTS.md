# EV Charging Platform agent instructions

The [4 December 2026 owner directive](docs/OWNER_EXECUTION_FINAL.md) governs active development and supersedes older execution and ownership instructions. The canonical branch is `development/fullstack-continuation`. [Historical agent instructions](docs/development/history/AGENTS-before-final-owner-directive-20261204.md) are retained for reference.

## Start of every execution session

1. Read the active owner directive, then refresh the canonical branch and its CI and pull request state. Treat recorded commit IDs and counts as dated checkpoints.
2. Read the [original requirement inventory](docs/evidence/requirements/inventory.json), the [development queue](docs/development/FINAL_COMPLETION_QUEUE.json), and your [agent checkpoint](docs/development/checkpoints/).
3. Resume the next executable owned task in an isolated branch or worktree. Reuse existing implementations and open candidates. Develop and fix your own work, run the required tests, and perform authorized independent work while a verified-source candidate awaits CI.
4. Record exact source, verification, integration status, blockers, and the next action at natural boundaries. Use supported and authorized continuation when available.

## Ownership and integration

| Agent | Primary development |
| --- | --- |
| 1 | Charging infrastructure and charger operations |
| 2 | OCPI, roaming, and networks |
| 3 | Finance, commercial, and enterprise |
| 4 | Customer and Vendor applications |
| 5 | Super Admin, security, and infrastructure |

Agent 5 also serializes protected canonical integration and queue updates. Each agent supports implementation, defect correction, and testing in their own workstream. Do not bypass checks or force-push shared branches. Keep one primary developer per unfinished original requirement and coordinate shared-file changes before implementation.

The [PRD](PRODUCT_REQUIREMENTS.md), [architecture](docs/ARCHITECTURE.md), [acceptance tests](docs/ACCEPTANCE_TESTS.md), and [feasibility reference](reference/CreaBiz_UAE_EV_Feasibility_Plan.pdf) establish the full product scope. Preserve the 42-category, 312-requirement inventory and the evidence weighting in the [coverage report](docs/REQUIREMENT_COVERAGE.md). Only current applicable evidence can advance an implementation, test, integration, or production acceptance stage.

## Platform and safety boundaries

- Customer and Vendor require responsive web plus canonical Flutter Android and iOS applications. Super Admin uses the web workspace. Keep country, currency, tax, time zone, language, and provider settings independently configurable.
- Keep CitrineOS and its datastore separate from Laravel. Laravel owns business identity, tenancy, reservations, catalogs, pricing, finance, and audit workflows. Preserve licensed sources, existing financial invariants and the OCPI eMSP/CPO interoperability boundary.
- Apply least privilege, tenant separation, explicit charger command authority, idempotency, input validation, secure secret handling, and auditable financial reconciliation. Commit example configurations only and protect private records.
- Keep simulator, sandbox, discovery-only, verified, and real status distinct. Live payments, physical chargers, partner activation, regulated changes, existing production environments, app signing and publication require specific authorization and applicable evidence.
- Release acceptance requires authorized infrastructure, dependency and security review, real device and operational acceptance, and verified migration, backup, restoration, and rollback procedures.
