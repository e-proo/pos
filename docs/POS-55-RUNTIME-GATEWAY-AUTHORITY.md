# Runtime catalog admission (isolated publisher acceptance)

The client checks a single signed catalog, but application and runtime
packages have **independent sequence counters**. Publishing a PHP update must
not displace the application update, and an application update must not
displace a pending runtime chain. This is an isolated authority implementation,
not approval or deployment to a commercial gateway.

- A catalog with up to 16 ordered package entries is admitted only after
  independently checking every entry against pinned root, reviewer and owner
  keys, review artifacts, archive/manifest hashes, package role, compatibility
  policy and the exact common signed catalog. No unsigned extra is eligible.
- At this stage, all entries in one catalog must have the same channel,
  visibility and authorized pilot customer set (or all-scope). Mixed scopes
  fail closed. This is a deliberate initial operational constraint until
  separate signed scope-specific feeds are designed. Pilot expansion requires
  independent exact owner expansion proofs for all entries originally pilot.
- Publication remains a three-distinct-account draft/approve/publish operation.
  All entry authority records, pilot identities and file triples are immutable
  after sealing. SQL verifies that all signed entries have their exact file
  triple and that Stable has a current, actually published exact Beta package
  per entry. Withdrawal invalidates grants and cannot resurrect old sequences.
- Sequence high-water is per package type. Exact lower runtime sequences may
  remain in the current catalog for devices requiring a sequential upgrade;
  a changed envelope at the same sequence or a dropped/withdrawn lower sequence
  is rejected. A new live catalog cannot silently omit another available role,
  drop a live runtime step, or narrow an existing all-scope audience. Retirement
  requires explicit audited withdrawal, or expiry followed by a new review.
- No production migration is applied by these tests. The schema is the
  disposable SQLite and emulated D1/R2 schema. Runtime fixture bytes and keys
  are synthetic; native Windows vendor acceptance remains separate.

Tests: `node --test test/publisher-authority.test.mjs test/publisher-aggregate.test.mjs`
with `POS_TEST_PHP` pointing to the project-supported PHP. The tests create
separate disposable stores, verify real RSA signatures using PHP, test equal
sequence app and runtime, missing/reordered/duplicate/tampered entries, differing
pilot audiences, current Beta evidence per entry, independent scope expansion,
protected download grants, role omission, and withdrawal. No keys or real
store/customer data are used or published.
