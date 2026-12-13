# Freedom Shop CRM

A PHP and MariaDB companion for compatible [Freedom Shop](https://github.com/ach1992/freedom-shop) installations. Manage multiple configured instances through a shared CRM database without duplicating the Native product's domain engine.

## Current capabilities

- Lifecycle snapshots, audience and customer analysis, commercial facts, analytical datasets, and decision intelligence.
- Planning, economic scenarios, protected allocations, campaign measurement, journeys, and longitudinal value.
- Authenticated API and CLI with capability discovery, scoped principals, Native coordination and explicit authorization. Native retains ownership of its data, transactions, delivery and eligibility.
- Independent CRM-owned records and reporting; source coverage, uncertainty and freshness remain explicit.

The current baseline is a CLI/API application (API 3.4.0), not a completed web panel or automatic updater. A Native preview or analytical result is not itself authorization to execute a commercial operation.

## Getting started

Use PHP 8.2+ with mysqli/mysqlnd and MariaDB, plus a trusted compatible Native installation. See [installation and operation](docs/INSTALL.md) for configuration, schema initialization, HTTP deployment, CLI and API contracts, backup and recovery, and manual qualification. The example JSON files are synthetic templates, not live records. The installation guide records the exact [qualified Native baseline and reproduction steps](docs/INSTALL.md#reproduce-the-qualified-baseline); this is not a mandatory runtime version lock.

See the [product specification](docs/PROJECT-SPEC.md) for architectural boundaries and planned development, and [contributor guidance](AGENTS.md) for qualification and release preparation.

## License

AGPL-3.0; see [LICENSE](LICENSE) and [dependency notices](THIRD-PARTY-NOTICES.md). Freedom Shop is a separate dependency, not bundled with this CRM.
