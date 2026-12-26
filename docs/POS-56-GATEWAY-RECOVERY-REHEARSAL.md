# POS-56 — gateway recovery rehearsal (synthetic, offline)

The real isolated provider transport session passed, including withdrawal and
device revocation. It did **not** restore D1/R2. GATEWAY-RECOVERY remains open
until an isolated provider recovery acceptance is performed. Do not rewind or
delete the accepted staging resources to perform the recovery test.

## Recovery invariant

A restored historical D1 snapshot may contain still-active credentials,
already-issued grants, and a published head that has since been withdrawn or
superseded. A consistent database and immutable R2 objects alone do not prove
that the state is current. The old snapshot must never be exposed to clients.

- Fence all source writes (including activation, rotation, withdrawal,
  publication and grant issuance) at a controlled recovery checkpoint. Record
  exact source identity, chronological checkpoint sequence, logical metadata
  digest, independently verified content hashes and byte counts in a protected
  external record. Include all authorization state, credential history,
  activation/consumption, publication/approval, audit, and catalog and package
  high-water state; do not export actual credentials or store/customer POS data.
- Retain the authoritative latest checkpoint independently of the restore
  target, protected from rollback. A hash obtained from the candidate itself is
  not approval. If the latest checkpoint or reliable post-checkpoint history is
  missing, **keep the gateway closed**. No claims of zero data loss from a stale
  backup. Re-activation/re-authoring, where necessary, requires a separate
  reviewed recovery procedure, not automatic fallback.
- Restore only to newly dedicated isolated D1/R2 targets. Do not use in-place
  D1 Time Travel on the accepted stage. Export/import metadata and copy
  immutable objects by expected digest; the original stage remains intact.
  Provider identity/bindings for the restored isolated target need a separate
  explicit review before any route can be enabled.
- With the recovery target still fenced, independently compare the complete
  logical metadata and actual object bytes against the authoritative checkpoint.
  Deny reopening if integrity, foreign keys, exact latest digest, missing
  object, checksum or length checks fail. A protected latest checkpoint is
  necessary; it cannot be generated from the stale target alone.
- With synthetic credentials only, test old revoked credential and previous
  range grant, withdrawn release, stale catalog/package sequence, valid
  remaining principal and absence of publication fallback. Only then is a
  separately approved staged route change eligible. Live production recovery
  requires an independent protected checkpoint/replay mechanism and a
  documented owner-controlled write-fence/decision. No automatic DNS change,
  customer key disclosure or changes to the store's local POS are authorized.

## Local evidence

Run from repository root:

```sh
node --test update-gateway/test/gateway.test.mjs tools/acceptance/provider-staging/provider-recovery-rehearsal.test.mjs
```

The new rehearsal snapshots the actual SQLite schema and synthetic R2 fixture
*before* revocation and supersession. It demonstrates that this stale snapshot
can otherwise resurrect a device, grant and published release. A separate
authoritative checkpoint includes higher version 3, revoked device, withdrawn
head, complete metadata and all exact content-addressed blobs. It refuses the
old snapshot with the latest pin, absent pin, wrong pin and missing object.
It restores the exact later snapshot to independent local resources, checks
actual object bytes, confirms HTTP 401/404 for revoked device and old grant,
no fallback for a remaining device, and rejects publishing lower version 2.
The previous seven gateway regressions and the new rehearsal passed locally
(8/8). This is an offline proof and not a deployed recovery gate; the
checkpoint must be supplied from independent trusted authority. Actual
provider export/import, isolated resource identity, and durable recovery
authority are still required before commercial acceptance.
