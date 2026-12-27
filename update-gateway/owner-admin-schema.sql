-- Optional isolated provider-staging owner console; never run this on production.
-- Provision the owner credential offline; no HTTP role-creation endpoint.
CREATE TABLE owner_admin_accounts (
 id TEXT PRIMARY KEY CHECK(id GLOB 'stg-owner-*' AND length(id) BETWEEN 11 AND 100),
 credential_hash TEXT NOT NULL UNIQUE CHECK(length(credential_hash)=64 AND credential_hash NOT GLOB '*[^0-9a-f]*'),
 active INTEGER NOT NULL CHECK(active IN (0,1)), issued_at INTEGER NOT NULL,
 expires INTEGER NOT NULL CHECK(expires>issued_at AND expires-issued_at<=86400)
);
CREATE TABLE owner_admin_credential_history (
 digest TEXT PRIMARY KEY CHECK(length(digest)=64), owner_id TEXT NOT NULL REFERENCES owner_admin_accounts(id)
);
CREATE TRIGGER owner_history_no_update BEFORE UPDATE ON owner_admin_credential_history BEGIN SELECT RAISE(ABORT,'immutable owner credential history'); END;
CREATE TRIGGER owner_history_no_delete BEFORE DELETE ON owner_admin_credential_history BEGIN SELECT RAISE(ABORT,'immutable owner credential history'); END;
CREATE TRIGGER owner_admin_isolated_insert BEFORE INSERT ON owner_admin_accounts
WHEN NOT EXISTS(SELECT 1 FROM provider_staging_identity WHERE id=1)
 OR EXISTS(SELECT 1 FROM owner_admin_credential_history WHERE digest=NEW.credential_hash)
 OR EXISTS(SELECT 1 FROM credential_history WHERE digest=NEW.credential_hash)
 OR EXISTS(SELECT 1 FROM support_accounts WHERE credential_hash=NEW.credential_hash)
 OR EXISTS(SELECT 1 FROM publisher_accounts WHERE credential_hash=NEW.credential_hash)
 OR EXISTS(SELECT 1 FROM activations WHERE code_hash=NEW.credential_hash)
BEGIN SELECT RAISE(ABORT,'owner administration credential must be independent'); END;
CREATE TRIGGER owner_admin_isolated_update BEFORE UPDATE ON owner_admin_accounts
WHEN NEW.id<>OLD.id OR (NEW.credential_hash<>OLD.credential_hash AND EXISTS(SELECT 1 FROM owner_admin_credential_history WHERE digest=NEW.credential_hash)) OR EXISTS(SELECT 1 FROM credential_history WHERE digest=NEW.credential_hash)
 OR EXISTS(SELECT 1 FROM support_accounts WHERE credential_hash=NEW.credential_hash)
 OR EXISTS(SELECT 1 FROM publisher_accounts WHERE credential_hash=NEW.credential_hash)
 OR EXISTS(SELECT 1 FROM activations WHERE code_hash=NEW.credential_hash)
BEGIN SELECT RAISE(ABORT,'owner administration credential must be independent'); END;
CREATE TRIGGER owner_history_register AFTER INSERT ON owner_admin_accounts BEGIN INSERT INTO owner_admin_credential_history VALUES(NEW.credential_hash,NEW.id); END;
CREATE TRIGGER owner_history_rotate AFTER UPDATE OF credential_hash ON owner_admin_accounts WHEN NEW.credential_hash<>OLD.credential_hash BEGIN INSERT INTO owner_admin_credential_history VALUES(NEW.credential_hash,NEW.id); END;
CREATE TRIGGER owner_admin_no_delete BEFORE DELETE ON owner_admin_accounts BEGIN SELECT RAISE(ABORT,'retain owner identity audit'); END;
CREATE TRIGGER owner_support_distinct_insert BEFORE INSERT ON support_accounts WHEN EXISTS(SELECT 1 FROM owner_admin_credential_history WHERE digest=NEW.credential_hash) BEGIN SELECT RAISE(ABORT,'owner credential cannot be support'); END;
CREATE TRIGGER owner_support_distinct_update BEFORE UPDATE OF credential_hash ON support_accounts WHEN EXISTS(SELECT 1 FROM owner_admin_credential_history WHERE digest=NEW.credential_hash) BEGIN SELECT RAISE(ABORT,'owner credential cannot be support'); END;
CREATE TRIGGER owner_publisher_distinct_insert BEFORE INSERT ON publisher_accounts WHEN EXISTS(SELECT 1 FROM owner_admin_credential_history WHERE digest=NEW.credential_hash) BEGIN SELECT RAISE(ABORT,'owner credential cannot be publisher'); END;
CREATE TRIGGER owner_publisher_distinct_update BEFORE UPDATE OF credential_hash ON publisher_accounts WHEN EXISTS(SELECT 1 FROM owner_admin_credential_history WHERE digest=NEW.credential_hash) BEGIN SELECT RAISE(ABORT,'owner credential cannot be publisher'); END;
CREATE TRIGGER owner_device_distinct BEFORE INSERT ON credential_history WHEN EXISTS(SELECT 1 FROM owner_admin_credential_history WHERE digest=NEW.digest) BEGIN SELECT RAISE(ABORT,'owner credential cannot be device'); END;
CREATE TRIGGER owner_activation_distinct BEFORE INSERT ON activations WHEN EXISTS(SELECT 1 FROM owner_admin_credential_history WHERE digest=NEW.code_hash) BEGIN SELECT RAISE(ABORT,'owner credential cannot be activation'); END;
CREATE TABLE owner_customer_audit (
 id INTEGER PRIMARY KEY, at INTEGER NOT NULL, actor TEXT NOT NULL REFERENCES owner_admin_accounts(id),
 customer_id TEXT NOT NULL REFERENCES customers(id),
 action TEXT NOT NULL CHECK(action IN ('create','suspend','enable')),
 previous_active INTEGER CHECK(previous_active IS NULL OR previous_active IN (0,1)),
 new_active INTEGER NOT NULL CHECK(new_active IN (0,1)),
 CHECK((action='create' AND previous_active IS NULL AND new_active=1) OR
 (action='suspend' AND previous_active=1 AND new_active=0) OR
 (action='enable' AND previous_active=0 AND new_active=1))
);
CREATE TRIGGER owner_customer_audit_no_update BEFORE UPDATE ON owner_customer_audit BEGIN SELECT RAISE(ABORT,'immutable customer audit'); END;
CREATE TRIGGER owner_customer_audit_no_delete BEFORE DELETE ON owner_customer_audit BEGIN SELECT RAISE(ABORT,'immutable customer audit'); END;
