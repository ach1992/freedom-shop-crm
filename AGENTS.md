# Contributor guidance

## Recover and route work

1. Read README.md, the current target revision and the relevant open [product issue](https://github.com/ach1992/freedom-shop-crm/issues). Use docs/PROJECT-SPEC.md for durable product intent and the relevant sections of docs/INSTALL.md, actual code and tests for implemented contracts. Recover active assignments, exact candidate, dependencies, review and delivery evidence from GitHub, not an old chat or a dated snapshot.
2. Coordinate shared operation lifecycle and release/migration design before implementing either package. For Native integration, use actual approved upstream designs and compatible source; do not invent undelivered capabilities or modify a related repository merely because it is linked.
3. This repository owns product source, synthetic qualification, generic requirements and releases. Installation-specific operations, customer/experiment data, campaign approvals, production access and actual installed evidence belong to their authorized private operational records. Do not add them here, copy private issue text, or infer permission for external effects. A source merge is not a release or deployed upgrade.

## Implementation and verification

Keep the command registry, actual behavior, documentation, runtime allowlist and tests aligned. Reuse established PHP/MariaDB architecture and Native domain owners. Preserve supported workflows; avoid parallel application engines, arbitrary restrictions and unnecessary dependencies.

Use only synthetic test data. Keep actual configuration, credentials, customer identities, private business evidence, campaign records and generated operational artifacts out of Git and public releases. Inspect the complete changed tree, examples, fixtures, documentation and generated archives for sensitive data and applicable license notices. The runtime allowlist alone is not proof of publication safety.

Use a trusted compatible Native checkout and disposable database fixtures. See the exact reproducible baseline and dependency history in docs/INSTALL.md. For a new or broad qualification, from the CRM root:

    python3 tests/validate.py --full --native /path/to/native --run

Use --scale when appropriate. For changes after a qualified baseline, use --base with the actual qualified CRM revision and account for Native dependency changes. Plan mode omits --run. Record exact candidate/tree, dependency identity and terminal outcomes in the owning work item or PR. Do not claim success for skipped or pending checks.

Independent Review is required for code and behavior changes unless explicitly waived by the Owner. Obtain applicable approval before integration, release and deployment. Obtain Owner approval before implementing new user-visible UI/UX design or adding/tightening usage restrictions. Keep records current, reuse suitable work items and clean up verified task-owned resources. Use isolated test resources; no Production mutations or real campaigns in qualification.
