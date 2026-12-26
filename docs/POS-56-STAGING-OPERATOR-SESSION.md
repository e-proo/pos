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

## Live isolated-provider acceptance — 2026-12-26

**PASS (synthetic private Beta transport only).** The owner ran the operator
session from a physical Windows development workstation, Node 24.24.0 and PHP
8.5.13 CLI. Source commit `d8048c14216d446a085456b98b66a79eb74ea9ce`;
[focused CI 51989026063](https://github.com/e-proo/pos/actions/runs/51989026063)
passed before deployment. The reviewed operator archive SHA-256 was
`e1438f60272284b9b4b8aac7877cf2c22940201d3128f8354f7270a63f565a96`.

- All eight provider credential/resource probes passed (D1 primary and empty,
  private R2 empty, conditional create, SHA-256, duplicate rejection, cleanup).
- Windows preflight initially lacked direct `php.exe` resolution and a configured
  OpenSSL configuration. Resolve the PHP binary from `PHP_BINARY`, temporarily
  prepend its directory to the current shell PATH, and set `OPENSSL_CONF` to
  the existing vendor `extras/ssl/openssl.cnf` when needed. No global configuration
  or cryptographic strength change is required. Run the local fixture without
  provider credentials first and check its exit code and public pins. All 27
  application-package and 13 publisher-review checks then passed on the workstation.
  The maintainer independently checked D1 was empty and the R2 identity object
  absent before allowing the retry.
- Exact dedicated stage initialized: 70 schema statements and four roles.
  D1 identity and R2 marker bytes/hash independently matched before the Worker
  was deployed. HTTPS rejected unauthenticated private support with 401 and the
  public route with 404. Only the isolated workers.dev hostname was enabled.
- Real signed synthetic release: separate draft, approval and publication;
  device activation and two resumed range downloads, exact SHA-256 and 24,882
  byte archive verified, device revoked, previously issued grant denied, exact
  release withdrawn. Independent read-only D1 checks confirmed one draft,
  approval, publish, withdrawal and revocation; two download audit records;
  distinct approver, zero active devices and zero published releases. An
  independent R2 object read also matched the approved SHA-256 and byte count.
- No production domain, customer information, commercial installer, permanent
  signing key, or Stable release was involved. The test stage remains isolated
  and withdrawn; it must not be reused automatically. Revoke temporary D1/R2
  credentials after this acceptance; retain audit evidence; stage resource
  removal is a separately authorized operation.

This closes live synthetic provider transport acceptance, **not** physical
cashier installation acceptance, production key custody, or first commercial
release approval. Exact final commercial candidate acceptance remains mandatory.
