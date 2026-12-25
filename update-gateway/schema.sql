PRAGMA foreign_keys = ON;
CREATE TABLE customers (
  id TEXT PRIMARY KEY, active INTEGER NOT NULL CHECK(active IN (0,1)),
  channel TEXT NOT NULL CHECK(channel IN ('beta','stable'))
);
CREATE TABLE support_accounts (
  id TEXT PRIMARY KEY, customer_id TEXT REFERENCES customers(id),
  credential_hash TEXT UNIQUE NOT NULL CHECK(length(credential_hash)=64),
  active INTEGER NOT NULL CHECK(active IN (0,1)), expires INTEGER NOT NULL
);
CREATE TABLE devices (
  id TEXT PRIMARY KEY, customer_id TEXT NOT NULL REFERENCES customers(id),
  credential_hash TEXT NOT NULL UNIQUE CHECK(length(credential_hash)=64),
  channel TEXT NOT NULL CHECK(channel IN ('beta','stable')),
  active INTEGER NOT NULL CHECK(active IN (0,1)),
  cohort INTEGER NOT NULL CHECK(cohort BETWEEN 0 AND 9999),
  created INTEGER NOT NULL, expires INTEGER NOT NULL CHECK(expires>created),
  activation_id TEXT UNIQUE REFERENCES activations(id),
  replaces TEXT UNIQUE REFERENCES devices(id)
);
CREATE TABLE activations (
  id TEXT PRIMARY KEY, code_hash TEXT UNIQUE NOT NULL CHECK(length(code_hash)=64),
  customer_id TEXT NOT NULL REFERENCES customers(id), device_id TEXT UNIQUE NOT NULL,
  channel TEXT NOT NULL CHECK(channel IN ('beta','stable')),
  support_id TEXT NOT NULL REFERENCES support_accounts(id),
  previous_device TEXT REFERENCES devices(id), cohort INTEGER NOT NULL CHECK(cohort BETWEEN 0 AND 9999),
  created INTEGER NOT NULL, expires INTEGER NOT NULL CHECK(expires>created), consumed INTEGER
);
CREATE INDEX activations_expiry ON activations(expires);
CREATE TRIGGER consume_activation AFTER INSERT ON devices WHEN NEW.activation_id IS NOT NULL
BEGIN
  UPDATE activations SET consumed=NEW.created WHERE id=NEW.activation_id AND consumed IS NULL;
  UPDATE devices SET active=0 WHERE id=NEW.replaces AND customer_id=NEW.customer_id;
  INSERT INTO audit(at,kind,actor,release_id) VALUES(NEW.created,'enroll',NEW.id,NULL);
END;

CREATE TABLE blobs (
  sha TEXT PRIMARY KEY CHECK(length(sha)=64),
  bytes INTEGER NOT NULL CHECK(bytes BETWEEN 1 AND 1073741824)
);
CREATE TRIGGER blobs_no_update BEFORE UPDATE ON blobs BEGIN SELECT RAISE(ABORT,'immutable blob'); END;
CREATE TRIGGER blobs_no_delete BEFORE DELETE ON blobs BEGIN SELECT RAISE(ABORT,'immutable blob'); END;
CREATE TABLE releases (
  id TEXT PRIMARY KEY, channel TEXT NOT NULL CHECK(channel IN ('beta','stable')),
  visibility TEXT NOT NULL CHECK(visibility IN ('private','public')),
  version INTEGER NOT NULL CHECK(version BETWEEN 1 AND 2147483647),
  state TEXT NOT NULL CHECK(state IN ('draft','approved','published','withdrawn')),
  created_by TEXT NOT NULL, approved_by TEXT, approved_digest TEXT,
  record_digest TEXT NOT NULL CHECK(length(record_digest)=64),
  catalog_sha TEXT NOT NULL REFERENCES blobs(sha),
  expires INTEGER NOT NULL, rollout INTEGER NOT NULL CHECK(rollout BETWEEN 0 AND 10000),
  UNIQUE(channel,version),
  CHECK(visibility='private' OR channel='stable'),
  CHECK((state='draft' AND approved_by IS NULL AND approved_digest IS NULL)
     OR (state<>'draft' AND approved_by IS NOT NULL AND approved_by<>created_by AND approved_digest IS NOT NULL AND approved_digest=record_digest))
);
CREATE TABLE release_files (
  release_id TEXT NOT NULL REFERENCES releases(id),
  name TEXT NOT NULL, sha TEXT NOT NULL REFERENCES blobs(sha),
  PRIMARY KEY(release_id,name)
);
CREATE TRIGGER release_files_insert BEFORE INSERT ON release_files
WHEN (SELECT state FROM releases WHERE id=NEW.release_id)<>'draft'
BEGIN SELECT RAISE(ABORT,'release files frozen'); END;
CREATE TRIGGER release_files_update BEFORE UPDATE ON release_files BEGIN SELECT RAISE(ABORT,'immutable files'); END;
CREATE TRIGGER release_files_delete BEFORE DELETE ON release_files BEGIN SELECT RAISE(ABORT,'immutable files'); END;
CREATE TRIGGER release_insert BEFORE INSERT ON releases WHEN NEW.state<>'draft' BEGIN SELECT RAISE(ABORT,'draft required'); END;
CREATE TRIGGER release_update BEFORE UPDATE ON releases
WHEN NEW.id<>OLD.id OR NEW.channel<>OLD.channel OR NEW.visibility<>OLD.visibility OR NEW.version<>OLD.version
 OR NEW.catalog_sha<>OLD.catalog_sha OR NEW.expires<>OLD.expires OR NEW.record_digest<>OLD.record_digest
 OR NEW.created_by<>OLD.created_by OR NEW.rollout<>OLD.rollout
 OR NOT ((OLD.state='draft' AND NEW.state='approved')
 OR (OLD.state='approved' AND NEW.state='published' AND NEW.approved_by=OLD.approved_by AND NEW.approved_digest=OLD.approved_digest)
 OR (OLD.state='published' AND NEW.state='withdrawn' AND NEW.approved_by=OLD.approved_by AND NEW.approved_digest=OLD.approved_digest))
BEGIN SELECT RAISE(ABORT,'invalid release transition'); END;
CREATE TRIGGER release_no_delete BEFORE DELETE ON releases BEGIN SELECT RAISE(ABORT,'immutable release'); END;
CREATE TABLE channel_heads (
 channel TEXT NOT NULL, visibility TEXT NOT NULL, release_id TEXT NOT NULL REFERENCES releases(id),
 version INTEGER NOT NULL, PRIMARY KEY(channel,visibility)
);
CREATE TRIGGER head_insert BEFORE INSERT ON channel_heads WHEN NOT EXISTS
 (SELECT 1 FROM releases r WHERE r.id=NEW.release_id AND r.channel=NEW.channel AND r.visibility=NEW.visibility AND r.version=NEW.version AND r.state='published')
BEGIN SELECT RAISE(ABORT,'not published'); END;
CREATE TRIGGER head_update BEFORE UPDATE ON channel_heads WHEN NEW.channel<>OLD.channel OR NEW.visibility<>OLD.visibility OR NEW.version<=OLD.version OR NOT EXISTS
 (SELECT 1 FROM releases r WHERE r.id=NEW.release_id AND r.channel=NEW.channel AND r.visibility=NEW.visibility AND r.version=NEW.version AND r.state='published')
BEGIN SELECT RAISE(ABORT,'catalog regression'); END;
CREATE TRIGGER head_delete BEFORE DELETE ON channel_heads BEGIN SELECT RAISE(ABORT,'no catalog reset'); END;
CREATE TABLE grants (
 id TEXT PRIMARY KEY, secret_hash TEXT NOT NULL CHECK(length(secret_hash)=64),
 release_id TEXT NOT NULL, name TEXT NOT NULL, device_id TEXT REFERENCES devices(id),
 credential_hash TEXT, expires INTEGER NOT NULL,
 FOREIGN KEY(release_id,name) REFERENCES release_files(release_id,name),
 CHECK((device_id IS NULL AND credential_hash IS NULL) OR (device_id IS NOT NULL AND credential_hash IS NOT NULL))
);
CREATE INDEX grants_expiry ON grants(expires);
CREATE TABLE limits (scope TEXT NOT NULL, bucket INTEGER NOT NULL, count INTEGER NOT NULL, PRIMARY KEY(scope,bucket));
CREATE TABLE audit (
 id INTEGER PRIMARY KEY, at INTEGER NOT NULL, kind TEXT NOT NULL, actor TEXT NOT NULL, release_id TEXT
);
CREATE INDEX audit_at ON audit(at);
CREATE TRIGGER release_publish_order BEFORE UPDATE ON releases WHEN NEW.state='published'
AND EXISTS (SELECT 1 FROM releases r WHERE r.channel=NEW.channel AND r.state IN ('published','withdrawn') AND r.version>=NEW.version)
BEGIN SELECT RAISE(ABORT,'stale catalog version'); END;
CREATE TABLE credential_history (
  digest TEXT PRIMARY KEY CHECK(length(digest)=64), device_id TEXT NOT NULL REFERENCES devices(id)
);
CREATE TRIGGER register_credential AFTER INSERT ON devices
BEGIN INSERT INTO credential_history(digest,device_id) VALUES(NEW.credential_hash,NEW.id); END;
CREATE TRIGGER rotate_credential AFTER UPDATE OF credential_hash ON devices WHEN NEW.credential_hash<>OLD.credential_hash
BEGIN INSERT INTO credential_history(digest,device_id) VALUES(NEW.credential_hash,NEW.id); END;

-- POS-53 independent protected publisher identities. Never accepted at storefront endpoints.
CREATE TABLE publisher_accounts (
 id TEXT PRIMARY KEY CHECK(length(id) BETWEEN 1 AND 100),
 role TEXT NOT NULL CHECK(role IN ('builder','approver','publisher')),
 credential_hash TEXT NOT NULL UNIQUE CHECK(length(credential_hash)=64),
 active INTEGER NOT NULL CHECK(active IN (0,1)), expires INTEGER NOT NULL
);
-- Independently pinned, provisioned offline once per isolated database; no HTTP mutation path.
CREATE TABLE publisher_policy (
 id INTEGER PRIMARY KEY CHECK(id=1), review_pin TEXT NOT NULL CHECK(length(review_pin)=64),
 owner_pin TEXT NOT NULL CHECK(length(owner_pin)=64), beta_root_pin TEXT NOT NULL CHECK(length(beta_root_pin)=64),
 stable_root_pin TEXT NOT NULL CHECK(length(stable_root_pin)=64),
 CHECK(review_pin<>owner_pin AND beta_root_pin<>stable_root_pin)
);
CREATE TRIGGER publisher_policy_no_update BEFORE UPDATE ON publisher_policy BEGIN SELECT RAISE(ABORT,'immutable pins'); END;
CREATE TRIGGER publisher_policy_no_delete BEFORE DELETE ON publisher_policy BEGIN SELECT RAISE(ABORT,'immutable pins'); END;
CREATE TABLE release_authority (
 release_id TEXT NOT NULL REFERENCES releases(id),
 entry_index INTEGER NOT NULL CHECK(entry_index BETWEEN 0 AND 15),
 package_type TEXT NOT NULL CHECK(package_type IN ('application','runtime','manager','installer')),
 package_release_id TEXT NOT NULL, package_sequence INTEGER NOT NULL CHECK(package_sequence>0),
 archive_sha TEXT NOT NULL REFERENCES blobs(sha), manifest_sha TEXT NOT NULL REFERENCES blobs(sha),
 envelope_sha TEXT NOT NULL REFERENCES blobs(sha),
 ci_sha TEXT NOT NULL REFERENCES blobs(sha), decision_sha TEXT NOT NULL REFERENCES blobs(sha),
 beta_acceptance_sha TEXT REFERENCES blobs(sha), artifact_sha TEXT NOT NULL REFERENCES blobs(sha),
 scope TEXT NOT NULL CHECK(scope IN ('pilot','all')), beta_release TEXT REFERENCES releases(id), beta_accepted_at INTEGER, parent_release TEXT REFERENCES releases(id),
 PRIMARY KEY(release_id,entry_index), UNIQUE(release_id,package_type,package_sequence),
 CHECK((beta_release IS NULL)=(beta_acceptance_sha IS NULL) AND (beta_release IS NULL)=(beta_accepted_at IS NULL))
);
CREATE TRIGGER authority_insert BEFORE INSERT ON release_authority WHEN
 (SELECT state FROM releases WHERE id=NEW.release_id)<>'draft'
 OR ((SELECT channel FROM releases WHERE id=NEW.release_id)='stable')<>(NEW.beta_release IS NOT NULL)
 OR EXISTS(SELECT 1 FROM release_authority a WHERE a.release_id=NEW.release_id AND a.scope<>NEW.scope)
 BEGIN SELECT RAISE(ABORT,'invalid authority'); END;
CREATE TRIGGER authority_no_update BEFORE UPDATE ON release_authority BEGIN SELECT RAISE(ABORT,'immutable authority'); END;
CREATE TRIGGER authority_no_delete BEFORE DELETE ON release_authority BEGIN SELECT RAISE(ABORT,'immutable authority'); END;
CREATE TABLE release_pilot (
 release_id TEXT NOT NULL REFERENCES releases(id),
 customer_id TEXT NOT NULL REFERENCES customers(id), PRIMARY KEY(release_id,customer_id)
);
CREATE TRIGGER pilot_insert BEFORE INSERT ON release_pilot WHEN
 (SELECT state FROM releases WHERE id=NEW.release_id)<>'draft'
 OR NOT EXISTS(SELECT 1 FROM release_authority WHERE release_id=NEW.release_id AND scope='pilot')
 BEGIN SELECT RAISE(ABORT,'pilot frozen'); END;
CREATE TRIGGER pilot_no_update BEFORE UPDATE ON release_pilot BEGIN SELECT RAISE(ABORT,'pilot frozen'); END;
CREATE TRIGGER pilot_no_delete BEFORE DELETE ON release_pilot BEGIN SELECT RAISE(ABORT,'pilot frozen'); END;
-- Require published, nonwithdrawn Beta with the exact same reviewed build at promotion.
CREATE TRIGGER authoritative_publish BEFORE UPDATE ON releases WHEN NEW.state='published' AND EXISTS(SELECT 1 FROM release_authority WHERE release_id=NEW.id)
BEGIN
 SELECT RAISE(ABORT,'invalid pilot scope') WHERE NOT EXISTS(SELECT 1 FROM release_authority a WHERE a.release_id=NEW.id AND
 ((a.scope='all' AND NOT EXISTS(SELECT 1 FROM release_pilot p WHERE p.release_id=a.release_id)) OR
 (a.scope='pilot' AND NEW.visibility='private' AND EXISTS(SELECT 1 FROM release_pilot p WHERE p.release_id=a.release_id))));
 -- Every signed catalog entry must have its exact immutable file triple.
 SELECT RAISE(ABORT,'incomplete authority inventory') WHERE
 (SELECT COUNT(*) FROM release_files WHERE release_id=NEW.id)<>1+3*(SELECT COUNT(*) FROM release_authority WHERE release_id=NEW.id)
 OR NOT EXISTS(SELECT 1 FROM release_files WHERE release_id=NEW.id AND name='catalog.json' AND sha=NEW.catalog_sha)
 OR EXISTS(SELECT 1 FROM release_authority a WHERE a.release_id=NEW.id AND
  (a.entry_index >= (SELECT COUNT(*) FROM release_authority WHERE release_id=NEW.id)
  OR NOT EXISTS(SELECT 1 FROM release_files f WHERE f.release_id=NEW.id AND f.name='p'||a.entry_index||'.package.json' AND f.sha=a.envelope_sha)
  OR NOT EXISTS(SELECT 1 FROM release_files f WHERE f.release_id=NEW.id AND f.name='p'||a.entry_index||'.manifest.json' AND f.sha=a.manifest_sha)
  OR NOT EXISTS(SELECT 1 FROM release_files f WHERE f.release_id=NEW.id AND f.name='p'||a.entry_index||'.zip' AND f.sha=a.archive_sha)));
 SELECT RAISE(ABORT,'beta not published for exact build') WHERE NEW.channel='stable' AND EXISTS(
 SELECT 1 FROM release_authority a WHERE a.release_id=NEW.id AND NOT EXISTS(
 SELECT 1 FROM release_authority b JOIN releases r ON r.id=b.release_id JOIN channel_heads h ON h.release_id=r.id
 WHERE b.release_id=a.beta_release AND r.channel='beta' AND r.state='published' AND r.visibility='private'
 AND a.package_type=b.package_type AND a.package_release_id=b.package_release_id AND a.package_sequence=b.package_sequence
 AND a.archive_sha=b.archive_sha AND a.manifest_sha=b.manifest_sha AND a.ci_sha=b.ci_sha AND a.artifact_sha=b.artifact_sha
 AND EXISTS(SELECT 1 FROM audit l WHERE l.release_id=b.release_id AND l.kind='authority_publish' AND l.at<=a.beta_accepted_at)));
 -- The package high-water belongs to its role, not to the catalog. Exact
 -- lower-sequence entries can be carried continuously from the current
 -- head for sequential upgrades; a withdrawn or dropped package cannot
 -- be resurrected merely by signing a new catalog with old contents.
 SELECT RAISE(ABORT,'package sequence regression or changed envelope') WHERE EXISTS(
 SELECT 1 FROM release_authority a JOIN release_authority b ON a.release_id=NEW.id AND a.package_type=b.package_type
 JOIN releases r ON r.id=b.release_id WHERE r.channel=NEW.channel AND r.state IN ('published','withdrawn')
 AND ((a.package_sequence=b.package_sequence AND
 (a.archive_sha<>b.archive_sha OR a.manifest_sha<>b.manifest_sha OR a.package_release_id<>b.package_release_id OR a.envelope_sha<>b.envelope_sha))
 OR (a.package_sequence<=b.package_sequence AND NOT EXISTS(
 SELECT 1 FROM release_authority c JOIN releases x ON x.id=c.release_id JOIN channel_heads h ON h.release_id=x.id
 WHERE x.channel=NEW.channel AND x.visibility=NEW.visibility AND x.state='published'
 AND a.package_type=c.package_type AND a.package_sequence=c.package_sequence AND a.envelope_sha=c.envelope_sha))));
 SELECT RAISE(ABORT,'scope expansion requires current exact pilot') WHERE EXISTS(
 SELECT 1 FROM release_authority a WHERE a.release_id=NEW.id AND a.parent_release IS NOT NULL AND NOT EXISTS(
 SELECT 1 FROM release_authority p JOIN releases r ON r.id=p.release_id JOIN channel_heads h ON h.release_id=r.id
 WHERE p.release_id=a.parent_release AND a.scope='all' AND p.scope='pilot' AND r.state='published' AND r.channel=NEW.channel AND r.visibility=NEW.visibility
 AND a.package_type=p.package_type AND a.package_sequence=p.package_sequence AND a.package_release_id=p.package_release_id AND a.archive_sha=p.archive_sha AND a.manifest_sha=p.manifest_sha
 AND a.ci_sha=p.ci_sha AND a.artifact_sha=p.artifact_sha AND a.envelope_sha=p.envelope_sha));

END;
CREATE TABLE release_seals (
 release_id TEXT PRIMARY KEY REFERENCES releases(id), record_digest TEXT NOT NULL CHECK(length(record_digest)=64)
);
CREATE TRIGGER seal_no_update BEFORE UPDATE ON release_seals BEGIN SELECT RAISE(ABORT,'immutable release seal'); END;
CREATE TRIGGER seal_no_delete BEFORE DELETE ON release_seals BEGIN SELECT RAISE(ABORT,'immutable release seal'); END;
CREATE TRIGGER sealed_authority_insert BEFORE INSERT ON release_authority WHEN EXISTS(SELECT 1 FROM release_seals WHERE release_id=NEW.release_id) BEGIN SELECT RAISE(ABORT,'sealed authority inventory'); END;
CREATE TRIGGER sealed_files_insert BEFORE INSERT ON release_files WHEN EXISTS(SELECT 1 FROM release_seals WHERE release_id=NEW.release_id) BEGIN SELECT RAISE(ABORT,'sealed release files'); END;
CREATE TRIGGER sealed_pilot_insert BEFORE INSERT ON release_pilot WHEN EXISTS(SELECT 1 FROM release_seals WHERE release_id=NEW.release_id) BEGIN SELECT RAISE(ABORT,'sealed pilot scope'); END;
CREATE TRIGGER sealed_approve BEFORE UPDATE ON releases WHEN NEW.state='approved'
 AND EXISTS(SELECT 1 FROM release_authority WHERE release_id=NEW.id)
 AND NOT EXISTS(SELECT 1 FROM release_seals WHERE release_id=NEW.id AND record_digest=NEW.record_digest)
 BEGIN SELECT RAISE(ABORT,'release not sealed'); END;
CREATE TRIGGER publisher_distinct_insert BEFORE INSERT ON publisher_accounts WHEN
 EXISTS(SELECT 1 FROM credential_history WHERE digest=NEW.credential_hash) OR EXISTS(SELECT 1 FROM support_accounts WHERE credential_hash=NEW.credential_hash)
 OR EXISTS(SELECT 1 FROM activations WHERE code_hash=NEW.credential_hash)
 BEGIN SELECT RAISE(ABORT,'credential role collision'); END;
CREATE TRIGGER publisher_distinct_update BEFORE UPDATE ON publisher_accounts WHEN
 NEW.id<>OLD.id OR NEW.role<>OLD.role OR EXISTS(SELECT 1 FROM credential_history WHERE digest=NEW.credential_hash)
 OR EXISTS(SELECT 1 FROM support_accounts WHERE credential_hash=NEW.credential_hash) OR EXISTS(SELECT 1 FROM activations WHERE code_hash=NEW.credential_hash)
 BEGIN SELECT RAISE(ABORT,'credential role collision'); END;
CREATE TRIGGER support_distinct_publisher_insert BEFORE INSERT ON support_accounts WHEN EXISTS(SELECT 1 FROM publisher_accounts WHERE credential_hash=NEW.credential_hash)
 BEGIN SELECT RAISE(ABORT,'credential role collision'); END;
CREATE TRIGGER support_distinct_publisher_update BEFORE UPDATE ON support_accounts WHEN EXISTS(SELECT 1 FROM publisher_accounts WHERE credential_hash=NEW.credential_hash)
 BEGIN SELECT RAISE(ABORT,'credential role collision'); END;
CREATE TRIGGER device_distinct_publisher_insert BEFORE INSERT ON devices WHEN EXISTS(SELECT 1 FROM publisher_accounts WHERE credential_hash=NEW.credential_hash)
 BEGIN SELECT RAISE(ABORT,'credential role collision'); END;
CREATE TRIGGER device_distinct_publisher_update BEFORE UPDATE ON devices WHEN EXISTS(SELECT 1 FROM publisher_accounts WHERE credential_hash=NEW.credential_hash)
 BEGIN SELECT RAISE(ABORT,'credential role collision'); END;

CREATE TRIGGER policy_requires_empty_release_store BEFORE INSERT ON publisher_policy WHEN EXISTS(SELECT 1 FROM releases)
 BEGIN SELECT RAISE(ABORT,'publisher pins require empty release store'); END;
CREATE TRIGGER authoritative_only_publish BEFORE UPDATE ON releases WHEN NEW.state='published' AND EXISTS(SELECT 1 FROM publisher_policy)
 AND NOT EXISTS(SELECT 1 FROM release_authority a JOIN release_seals s ON s.release_id=a.release_id WHERE a.release_id=NEW.id AND s.record_digest=NEW.record_digest)
 BEGIN SELECT RAISE(ABORT,'authoritative release required'); END;
