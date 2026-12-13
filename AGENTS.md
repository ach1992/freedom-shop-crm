# Contributor guidance

Read README.md, docs/PROJECT-SPEC.md and docs/INSTALL.md before changing the product. Keep the command registry, actual behavior, documentation, packaging allowlist and tests aligned. Use the established PHP and MariaDB architecture and the Native domain owners. Do not introduce parallel application engines, arbitrary restrictions or unnecessary dependencies.

Use only synthetic test data. Keep actual configuration, credentials, customer identifiers, private business evidence, campaign records and generated operational artifacts out of Git and public releases. Review source, examples, fixtures, documentation and generated archives for sensitive data and licensing obligations. Do not assume the runtime allowlist alone establishes publication safety.

Run local qualification with a trusted, pinned compatible Native checkout and disposable database fixtures. From the CRM root:

    python3 tests/validate.py --full --native /path/to/native --run

Use --scale for broad scale coverage when appropriate. For changes after a qualified baseline, use --base with the qualified revision and account for any Native dependency change. Plan mode omits --run. See the validator help and record the actual candidate, dependency revision and outcomes; do not claim success for skipped or pending checks.

Independent Review is required for code and behavior changes. Obtain applicable approval before integration, release and deployment. Obtain Owner approval before implementing new user-visible UI/UX design or adding/tightening usage restrictions. Keep project records current and avoid duplicate work items. Use isolated test resources; no Production mutations or real campaigns in qualification.
