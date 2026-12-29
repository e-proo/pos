# Supervised private Stable update pilot — engineering, not commercial publication

The old provider-staging gateway stays Beta-only. This separate private-pilot
extension keeps the **exact enrolled Stable device**, credential, original
delivery identity, HTTPS origin, D1 database and R2 bucket. It adds one
deterministic synthetic Beta seat, not a real second customer. There is no
public check/grant/download or owner/customer creation endpoint. Both seats
are private and allow at most one active device per customer. Never copy the
cashier's data into a Beta trial.

## Offline review and one-time operator migration

1. Finish supervised Stable enrollment first; actually verify its private
   check and record the public device reference (not its bearer credential).
   Verify the original signed delivery receipt, exact Stable root and the
   actual dedicated D1/R2/Worker identities via the enrollment runbook.
   This original installation decision **does not authorize publication**.
2. Choose an independent, valid **Beta** root for a disposable owner test
   installation. Obtain its public root only; do not alter the cashier's
   Stable root or use a Beta signing key to sign Stable metadata. Keep
   reviewer and owner public-key pins independent of every root/catalog/
   package key in both roots. The authority verifies all distinct key
   identities on open and PHP verifies the signed root and package on draft.
3. Copy the public enrollment config (format, pilotId, origin,
   stableRootPin, deliveryPin, customerRef, account, accountId, databaseId,
   bucketName). Add mode: "supervised-private-pilot", betaRootPin,
   reviewPin and ownerPin. No provider/role secrets in this JSON.
   Run the **local-only** renderer:

       node update-gateway/provider-private-pilot-cli.mjs render-migration-plan private-pilot.json

   Review the exact output and its existing enrollment marker, dedicated
   resource IDs, private migration schema, second marker, seed statements and
   same Worker origin. Verify the actual current D1 customer/device inventory
   and R2 marker independently. Obtain a separate explicit owner decision to
   enable this pilot on these exact resources, including the isolated Beta
   test seat. Complete a recoverable D1 backup before migration and verify
   the actual Cloudflare D1 atomic batch behavior against a synthetic resource.
   Do **not** run the migration against either existing staging database.
4. The migration schema and the three bound identity/policy/Beta-customer
   statements in the reviewed plan must execute in **one atomic D1 batch**.
   It requires one existing, unexpired active Stable registration, the exact
   enrollment identity and no prior release/publisher/blob/head/grant state.
   Install new guards before removing enrollment-only guards. Never edit,
   overwrite or delete the original enrollment identity, stable customer,
   Stable device or credential. Conditional-create the exact second marker
   in the same private bucket with SHA-256 checksum, independently read it
   back, and compare bytes and checksum. If a response is uncertain inspect
   the actual remote state; never rerun migration or replace either marker
   blindly. No automatic remote migration/deployment is implemented here.
5. Explicitly review and deploy the rendered Worker config using the exact
   reviewed source. The name and origin remain unchanged, so the cashier
   does not register again. The old enrollment Worker fails closed once
   the publication policy is present; the private-pilot Worker fails closed
   without both matching markers and immutable identities. There must be
   no Worker preview routes or public bucket. Verify the device still sees
   "no eligible release", and unauthenticated/wrong-device/public requests
   fail. Actual remote provider acceptance is a separate required step.

## Scoped operator roles and publishing

The existing Stable support role remains scoped to the real Stable customer.
The synthetic Beta customer ID is 'stg-pilot-' plus the first 16 characters
of the pilotId. Provision one independent synthetic support account scoped
to that customer. Provision six independent short-lived publication role
credentials: Beta and Stable each have separate builder, approver and
publisher. Use a fresh cryptographically random 256-bit secret for each;
keep secret only locally in a protected location. The stored digest is
SHA-256 of the **hex text of the bearer**. A local-only plan for a role
accepts a JSON object with actor, channel, digest, expires (Unix UTC seconds)
and role. Actor names are pilot-support-<opaque> or
pilot-<beta|stable>-<builder|approver|publisher>-<opaque>. The plan rejects
a raw token, mismatched channel, invalid actor name and >24-hour TTL.

    node update-gateway/provider-private-pilot-cli.mjs render-role-plan private-pilot.json role-public-plan.json

After independently verifying the exact resource and role, execute only the
bound statement through the approved local operator path; inspect its exact
result. Existing credentials may not be reused across roles. Never expose
role secrets in chat, URLs, Worker vars, logs, source or Git. The application
gateway will not accept publisher-role secrets as device/support credentials.

The workstation authority reads only four public files from a dedicated
folder (review.pem, owner.pem, beta-root.json, stable-root.json). For
provider calls use account-scoped D1 token and bucket-scoped R2 access key/
secret in transient process environment variables POS_PRIVATE_PILOT_D1_TOKEN,
POS_PRIVATE_PILOT_R2_ACCESS_KEY, POS_PRIVATE_PILOT_R2_SECRET_KEY. The six role
bearers are supplied separately using names such as
POS_PRIVATE_PILOT_BETA_BUILDER_TOKEN and POS_PRIVATE_PILOT_STABLE_PUBLISHER_TOKEN.
Do not set unrelated provider credentials or private signing keys.

    node update-gateway/provider-private-pilot-cli.mjs private-pilot.json public-keys preflight
    node update-gateway/provider-private-pilot-cli.mjs private-pilot.json public-keys draft beta beta-reviewed-bundle --confirm-private-pilot
    node update-gateway/provider-private-pilot-cli.mjs private-pilot.json public-keys approve beta RELEASE_ID RECORD_DIGEST --confirm-private-pilot
    node update-gateway/provider-private-pilot-cli.mjs private-pilot.json public-keys publish beta RELEASE_ID --confirm-private-pilot

No automatic approval/publish follows a draft. Every operation re-verifies
both provider bindings, independent public key pins, correct role and
channel. A reviewed bundle contains catalog.json and folders p0..p15
with exact individual CI, decision, artifact ZIP, package envelope,
manifest and archive, and role-specific review files (build-evidence +
SBOM for application, manager-acceptance for manager, runtime-acceptance
for runtime), as in the POS-53 review format. Stable additionally requires
beta-proof.json in **every** entry. No scope expansion is permitted.
Each signed Beta owner decision must scope to exactly the synthetic customer,
each signed Stable owner decision to exactly the real enrolled customer.
Public/all-scope and extra customer identities fail closed.

Test the actual exact Beta artifact on the disposable isolated owner test
device using a fresh scoped activation code, never the real cashier or its
database. Use the genuine review/CI artifacts and signed acceptance proof
from that physical run (not fixture evidence). The Stable artifact archive,
manifest, CI and downloaded artifact must be the identical accepted Beta
bytes; construct a fresh separately reviewed Stable decision and sign the
package/catalog with independent Stable keys. This is a separate
cryptographic authorization, not a conversion of a Beta signature.
Inspect current installed catalog/package sequences: each new catalog must
be strictly higher than the observed client version and package sequences
must match the actual supported current app/manager/runtime source.
The existing review and authoritative-publish transaction requires the
exact corresponding published, current, private Beta build, signed Beta
acceptance and approved Stable sealed inventory at the time of promotion.
Expired or withdrawn Beta cannot be newly promoted in this pilot.

Use the above three separate commands with channel stable and its own
signed bundle and independent role tokens. Review exact state with
status CHANNEL RELEASE_ID ROLE or status-catalog CHANNEL CATALOG_SHA ROLE,
and withdraw CHANNEL RELEASE_ID --confirm-private-pilot if explicitly
approved for the exact release. Never manually insert a release or bypass
the signature verifier, authority records or current publication head.
Verify Stable check, normal signed native update download/verification
and maintenance/rollback acceptance independently; no public/commercial
publication or general rollout follows.

## Engineering evidence and limits

Local tests exercise actual PHP reviewed/threshold-signed Beta and Stable
bundles, actual SQLite transactional authority and mocked provider REST/S3
transports, plus Miniflare D1/R2 Worker bindings and atomic migration.
These are synthetic fixtures, not customer acceptance, actual provider API
behavior, authorized signing, live enrollment, publication or a successful
cashier update. The existing provider-staging source/gates remain Beta-only.
