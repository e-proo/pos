# POS-56 — isolated provider acceptance session

This workstation-only session is for **synthetic private Beta transport evidence**, not commercial approval, a release candidate, or an installation on a live cashier. The Worker runtime and signing/verification code are unchanged.

Prerequisites: Node 24, PHP CLI compatible with the current project's requirements,
ZIP/OpenSSL/mbstring/intl/bcmath, pinned npm lock, a reviewed dedicated stage
configuration, and short-lived provider credentials scoped to an isolated account
D1 and the exact private R2 bucket. Confirm that no unrelated D1 database is in the
account before issuing the account-level edit token. Never share or commit tokens.

The Windows operator enters provider credentials locally through masked prompts.
The operator bundle pins its dedicated stage configuration hash. A fresh local
synthetic fixture supplies reviewed archive bytes, short-lived public verification
pins, and an independent archive SHA/length; no production publisher keys are used.
The stage must be empty before initialization; the pinned schema is applied in one
primary D1 batch, and the R2 marker is conditionally created/read/verified.
Four distinct role credentials are retained only in the Node process; provider
credentials are removed from its environment before launching PHP subprocesses.

After initialization, the process emits only public stage identity, Beta root
fingerprint, and expiration, then waits for the operator's explicit confirmation
that the matching isolated Worker has been deployed. Its deployment config is
generated from the same pinned identity, with preview URLs disabled. Deployment
is deliberately separate; **do not deploy an uninitialized stage**.

The session independently checks the exact stage, drafts the signed synthetic
bundle using the builder role, confirms the record digest as approver, approves,
checks approval as publisher, and publishes. A single synthetic device is
activated; two authorized range requests reassemble the approved archive SHA,
then the device is revoked and its old grant checked for denial. Only the exact
verified synthetic release is withdrawn afterward; no unrelated resource or
immutable blob is deleted. Failure or an uncertain result stops the session
without blind retry. An initialized stage must never be automatically re-used,
overwritten or deleted. Revoke temporary provider credentials after acceptance.

## Focused tests

```sh
npm ci --prefix update-gateway --omit=dev --ignore-scripts
node tools/acceptance/pos-provider-staging-kit.mjs /tmp/new-staging-fixture --confirm-synthetic-staging
POS_BOOTSTRAP_TEST_KIT=/tmp/new-staging-fixture node --test tools/acceptance/provider-staging/provider-bootstrap-test.mjs
node --test tools/acceptance/provider-staging/provider-staging-session.test.mjs
```

The dedicated synthetic-kit CI workflow runs the new schema/bootstrap checks
against SQLite and mocked provider transport plus operator session checks without
any live provider credential, access, or deployment. Native installation tests
are not repeated just for the isolated workstation harness; complete acceptance
remains required for a reviewed commercial candidate.
