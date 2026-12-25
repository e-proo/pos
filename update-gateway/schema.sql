PRAGMA foreign_keys = ON;
CREATE TABLE devices (
  id TEXT PRIMARY KEY, customer_id TEXT NOT NULL,
  credential_hash TEXT NOT NULL UNIQUE CHECK(length(credential_hash)=64),
  channel TEXT NOT NULL CHECK(channel IN ('beta','stable')),
  active INTEGER NOT NULL CHECK(active IN (0,1)),
  cohort INTEGER NOT NULL CHECK(cohort BETWEEN 0 AND 9999)
);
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
