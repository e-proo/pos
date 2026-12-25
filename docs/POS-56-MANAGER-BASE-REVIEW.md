# POS-56: independently verified manager baseline (preflight only)

A maintainer can verify the exact previous **approved installed** manager
before building/testing a new candidate. This matters even for manager
sequence 1 originally provisioned by an installer. A version marker appended
to the current source does not constitute a previous approved release.

The preflight takes the exact four-file delivery, an independently pinned
currently valid signed root/domain, the signed currently valid catalog and
package, and two distinct offline review signatures. No customer data or
private signing keys are accepted by the preflight. The reviewer and owner
must also be distinct from all update root/catalog/package keys. The
reviewer's fresh evidence records native/foundation successful run IDs,
exact source/version/sequence, full manifest/archive/root/catalog/envelope
and package approval SHA-256 digests, and explicit previously approved
installed baseline checks. The owner approval is scoped to exactly that CI
evidence and the requested candidate source/version/sequence. For initial
manager 1, the evidence must come from the approved real initial installer,
not the disposable same-source lab fixture.

The caller must obtain the root/review/owner pins independently from the
trusted publishing environment. Do not use a root or public key pin selected
by the delivery itself. The reviewer must independently verify exact prior
approved artifacts, publication/initial-installer identity and actual native
acceptance before signing a pos-manager-base-ci record; do not use
synthetic records. A current valid catalog is required; an expired catalog
must not be accepted by altering system time or bypassing expiry.

    php tools/deployment/pos-manager-base-review.php BASE_DELIVERY ROOT ROOT_PIN DOMAIN BASE_CI BASE_OWNER REVIEW_PUBLIC REVIEW_PIN OWNER_PUBLIC OWNER_PIN CANDIDATE_COMMIT CANDIDATE_VERSION CANDIDATE_SEQUENCE

Output verified_base_input / native_candidate_accepted=false is only
permission to start an isolated candidate test. It checks no live machine
and does not sign, stage or publish anything. The actual native candidate
workflow must use the exact approved base archive and manifest, build the
candidate once from the exact checked-out commit, sign only ephemeral lab
envelopes, install the previous bytes in a disposable protected Windows
instance, execute the fixed launcher and record independently measured
runtime/schema, exact prior and candidate digests, preservation and recovery
checks. It must emit candidate acceptance only after all checks and
foundation CI succeed. The native fixture base_origin=lab_fixture never
qualifies. A commercial initial base and production trust keys are not
available in the current engineering lab.

The baseline approval is not a publication decision. The candidate still
requires independent exact native CI review, owner release decision, signing
and private pilot acceptance; Stable promotion still binds exact Beta bytes.

The subsequent candidate acceptance record must include the verified
baseline preflight's base_commit, base_ci_sha256, base_owner_sha256,
base_root_sha256, base_catalog_sha256 and base_envelope_sha256 in addition
to its existing exact base manifest/archive hashes. The publisher refuses
missing provenance or reuse of the candidate commit as its prior base,
even with new CI and owner signatures. Local synthetic tests prove the
workflow contract, not commercial acceptance of any actual baseline.

Once the trusted previous base is supplied, the controlled Windows CI
entrypoint below verifies both signatures again, checks exact development
checkout HEAD, requires all allowlisted files be tracked and unmodified,
requires a newly empty workspace under RUNNER_TEMP, and builds the
candidate once. Prior signed manager bytes are copied exactly without
rebuilding them. The base and target receive separate **ephemeral lab**
catalogs and package envelopes under a new disposable root. Only the
new public root and signed metadata are persisted; no private signing keys
are written. The target can advance only from the verified preceding
manager's exact version and sequence. The lab bootstrap permits installing
that exact prior manager sequence on the disposable instance, not upgrading
a commercial device. Outputs are marked commercial=false and
native_candidate_accepted=false, and must not be promoted directly.

    php tools/acceptance/pos-native-manager-candidate-input.php BASE_FOLDER ROOT ROOT_PIN DOMAIN BASE_CI BASE_OWNER REVIEW_PUBLIC REVIEW_PIN OWNER_PUBLIC OWNER_PIN VERSION SEQUENCE CHECKOUT OUTPUT RUNTIME_JSON SCHEMA

This prepares the verified base-delivery, candidate-delivery and
lab-root.json. The next controlled native stage must perform the actual
fresh install of the prior approved bytes, corruption/interruption/replay
and real target activation, application dependency and preservation checks,
then independent CI review. The entrypoint is restricted to hosted Windows
and exact pos/development branch. The future native job and collection of
actual prior-approved artifacts/pins remain separate from this preflight.


## Controlled native candidate and previous fixed bootstrap

A separately reviewed archive of the **actual previous installed fixed
bootstrap**, not the new source's bootstrap, is mandatory. Base CI receipt
must bind bootstrap_sha256 (canonical native runtime-tree digest),
bootstrap_archive_sha256 (exact ZIP bytes), and fixed_bootstrap_verified=true.
The candidate reviewer rejects a changed bootstrap digest even with new CI
and owner signatures. If ordinary manager-only update is incompatible with
the prior bootstrap, fail closed and prepare a separately reviewed bootstrap
upgrade; a new launcher must never quietly replace the prior one in the test.

A manually initiated native workflow can consume an explicitly approved
GitHub artifact in e-proo/pos. Its outer ZIP must contain exactly the four
base-delivery files, root.json, base-ci.json, base-owner.json, reviewer.pem,
owner.pem, and bootstrap.zip with the exact fixed allowlist. All public pins
and the outer ZIP SHA are supplied independently by the reviewing maintainer.
No private signing keys or client data are accepted. Do not select any input
from the artifact itself as an independent pin. The manual workflow does not
run this path on ordinary pushes. It verifies the approved receipt again,
extracts only allowlisted bounded entries, installs a new isolated legacy app,
copies the **prior** bootstrap bytes into that isolated installation, measures
schema/runtime, re-verifies the approved input and builds the candidate once.

The lab input signs one aggregate catalog containing exact manager bytes and
a separate disposable application probe that requires that candidate manager,
using the same ephemeral root. The previous manager cannot authorize that
application. Native tests attempt corrupt update and interruption, prior
pointer recovery, exact candidate activation through the old fixed launcher,
both replay denials, actual logical DB/grants/runtime/app/LAN/service PIDs and
unchanged fixed bootstrap, then verified import and actual application update.
Only successful actual execution and cleanup may emit the exact unsigned
three-file manager review candidate; the independent collector must still
verify native AND foundation acceptance. Commercial signing/publication and
field acceptance remain separate. The workflow cannot be run with the
same-source fixture and is not yet accepted natively, since no authentic
prior approved commercial manager/bootstrap input is available.
