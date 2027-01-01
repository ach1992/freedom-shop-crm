# Freedom Shop CRM

A PHP and MariaDB companion for the latest Stable [Freedom Shop](https://github.com/ach1992/freedom-shop) installations. Manage multiple configured instances through a shared CRM database without duplicating the Native product's domain engine.

## Current capabilities

- Lifecycle snapshots, audience and customer analysis, commercial facts, analytical datasets, and decision intelligence with [retention review](docs/INSTALL.md#retention-review).
- Planning, economic scenarios, protected allocations, campaign measurement, journeys, and longitudinal value.
- [Trial offers](docs/INSTALL.md#trial-offers), round-specific reminders, acknowledged group delivery filters and observed conversions alongside experiment outcomes.
- Source-aware Native campaign, condition and service reward authoring, commercial quote exposure and retained reward evidence; explicit reward cost assumptions remain separate from actual credits.
- Authenticated API and CLI with capability discovery, scoped principals, Native coordination and explicit authorization. Native retains ownership of its data, transactions, delivery and eligibility.
- Independent CRM-owned records and reporting; source coverage, uncertainty and freshness remain explicit.

The current CLI/API application (API 3.6.0) supports durable prepared operations and typed multi-step plans, recoverable local registry imports, CRM-only schema migration and offline Stable package construction. The optional Owner workspace brings together Overview, Customers, Campaigns, Analytics, Opportunities, Operations, Plans, History, Capability Catalog, API Console and Settings. Task-focused forms, evidence-first charts, exact tables and source-scoped results share the API dispatcher; exact JSON remains available for complex requests. The gate-capable updater includes official Stable discovery, package verification, one-time adoption, durable detached activation with progress readback, CRM-only migration and compatible recovery. See the [installation and operation guide](docs/INSTALL.md#managed-update-and-recovery) for the actual published-to-published upgrade and recovery qualification references. The one-time legacy bootstrap preserves the verified predecessor and uses the same migration and managed-file primitives. Official Stable packages are available from [Releases](https://github.com/ach1992/freedom-shop-crm/releases). Publication and acceptance of an individual deployed installation are separate facts. A Native preview or analytical result is not itself authorization to execute a commercial operation.

## Getting started

Download the managed runtime ZIP, manifest and SHA256SUMS from an [official Stable release](https://github.com/ach1992/freedom-shop-crm/releases/latest); do not deploy GitHub's automatic source archive as the managed package. Use PHP 8.2+ with mysqli/mysqlnd and MariaDB, plus a trusted compatible Native installation. See [installation and operation](docs/INSTALL.md) for configuration, schema initialization, HTTP deployment, CLI and API contracts, backup and recovery, and manual qualification. The example JSON files are synthetic templates, not live records. Release manifests record the exact qualified Native commits; see the [qualification and reproduction steps](docs/INSTALL.md#reproduce-the-qualified-baseline). These are evidence, not mandatory runtime version locks.

Managed releases compare Native report dependencies automatically with the qualified Stable source. See [release preparation](docs/INSTALL.md#build-release-assets-developmentmaintainer).

See the [product specification](docs/PROJECT-SPEC.md) for architectural boundaries and planned development, and [contributor guidance](AGENTS.md) for qualification and release preparation.

## Development and roadmap

Start with [AGENTS.md](AGENTS.md), the [product specification](docs/PROJECT-SPEC.md) and the current [Issues](https://github.com/ach1992/freedom-shop-crm/issues). The governing work packages are:

- [Durable operations and Owner control panel](https://github.com/ach1992/freedom-shop-crm/issues/1)
- [Stable releases, updater and CRM-only migrations](https://github.com/ach1992/freedom-shop-crm/issues/2)
- [Selected Native commercial capability integration](https://github.com/ach1992/freedom-shop-crm/issues/3)
- [Owner workspace UI/UX refinement](https://github.com/ach1992/freedom-shop-crm/issues/7)
- [Updater reliability and evidence-first Owner workflows](https://github.com/ach1992/freedom-shop-crm/issues/18)
- [Owner workspace decision clarity and guided workflow corrections](https://github.com/ach1992/freedom-shop-crm/issues/20)
- [Analytical decision quality and Owner comparisons](https://github.com/ach1992/freedom-shop-crm/issues/25)

Evolve the shared operation lifecycle and schema/release contracts together; integrate actual approved Native capabilities as their released contracts become available. The owning issues track readiness, acceptance and Owner decisions; their existence is not implementation or deployment approval. This repository does not track private campaigns, live credentials or installed-instance evidence. Consult [Releases](https://github.com/ach1992/freedom-shop-crm/releases) for published versioned artifacts; main source and an installed version are not interchangeable.

## License

AGPL-3.0; see [LICENSE](LICENSE) and [dependency notices](THIRD-PARTY-NOTICES.md). Freedom Shop is a separate dependency, not bundled with this CRM.
