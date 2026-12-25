-- Apply ONLY to a newly-created dedicated staging D1 database, after schema.sql.
-- No existing customer, support, publisher or release records may be reused.
CREATE TABLE provider_staging_identity (
 id INTEGER PRIMARY KEY CHECK(id=1),
 stage_id TEXT NOT NULL CHECK(length(stage_id)=64 AND stage_id NOT GLOB '*[^0-9a-f]*'),
 origin TEXT NOT NULL CHECK(origin LIKE 'https://%'),
 marker_sha TEXT NOT NULL CHECK(length(marker_sha)=64 AND marker_sha NOT GLOB '*[^0-9a-f]*'),
 beta_root_pin TEXT NOT NULL CHECK(length(beta_root_pin)=64 AND beta_root_pin NOT GLOB '*[^0-9a-f]*')
);
CREATE TRIGGER provider_staging_identity_empty BEFORE INSERT ON provider_staging_identity
WHEN EXISTS(SELECT 1 FROM customers) OR EXISTS(SELECT 1 FROM support_accounts)
 OR EXISTS(SELECT 1 FROM publisher_accounts) OR EXISTS(SELECT 1 FROM releases)
 OR EXISTS(SELECT 1 FROM devices) OR EXISTS(SELECT 1 FROM activations)
 OR EXISTS(SELECT 1 FROM blobs) OR EXISTS(SELECT 1 FROM grants) OR EXISTS(SELECT 1 FROM audit)
 OR EXISTS(SELECT 1 FROM channel_heads) OR EXISTS(SELECT 1 FROM limits)
 OR NOT EXISTS(SELECT 1 FROM publisher_policy p WHERE p.id=1 AND p.beta_root_pin=NEW.beta_root_pin)
BEGIN SELECT RAISE(ABORT,'dedicated empty staging database with pinned policy required'); END;
CREATE TRIGGER provider_staging_identity_no_change BEFORE UPDATE ON provider_staging_identity
BEGIN SELECT RAISE(ABORT,'immutable staging identity'); END;
CREATE TRIGGER provider_staging_identity_no_delete BEFORE DELETE ON provider_staging_identity
BEGIN SELECT RAISE(ABORT,'immutable staging identity'); END;
CREATE TRIGGER provider_staging_customer_insert BEFORE INSERT ON customers
WHEN NEW.id NOT GLOB 'stg-*' OR NEW.channel<>'beta' OR NOT EXISTS(SELECT 1 FROM provider_staging_identity WHERE id=1)
BEGIN SELECT RAISE(ABORT,'staging Beta synthetic customer required'); END;
CREATE TRIGGER provider_staging_customer_update BEFORE UPDATE ON customers
WHEN NEW.id<>OLD.id OR NEW.channel<>'beta'
BEGIN SELECT RAISE(ABORT,'staging customer identity immutable'); END;
CREATE TRIGGER provider_staging_support_insert BEFORE INSERT ON support_accounts
WHEN NEW.id NOT GLOB 'stg-*' OR (NEW.customer_id IS NOT NULL AND NEW.customer_id NOT GLOB 'stg-*')
 OR NOT EXISTS(SELECT 1 FROM provider_staging_identity WHERE id=1)
BEGIN SELECT RAISE(ABORT,'staging support account required'); END;
CREATE TRIGGER provider_staging_support_update BEFORE UPDATE ON support_accounts
WHEN NEW.id<>OLD.id OR (NEW.customer_id IS NOT NULL AND NEW.customer_id NOT GLOB 'stg-*')
BEGIN SELECT RAISE(ABORT,'staging support scope required'); END;
CREATE TRIGGER provider_staging_publisher_insert BEFORE INSERT ON publisher_accounts
WHEN NEW.id NOT GLOB 'stg-*' OR NOT EXISTS(SELECT 1 FROM provider_staging_identity WHERE id=1)
BEGIN SELECT RAISE(ABORT,'staging publisher account required'); END;
CREATE TRIGGER provider_staging_publisher_update BEFORE UPDATE ON publisher_accounts
WHEN NEW.id<>OLD.id OR NEW.role<>OLD.role
BEGIN SELECT RAISE(ABORT,'staging publisher role immutable'); END;
CREATE TRIGGER provider_staging_release_insert BEFORE INSERT ON releases
WHEN NEW.channel<>'beta' OR NEW.visibility<>'private' OR NEW.created_by NOT GLOB 'stg-*'
 OR NOT EXISTS(SELECT 1 FROM provider_staging_identity WHERE id=1)
BEGIN SELECT RAISE(ABORT,'private staging Beta release required'); END;
CREATE TRIGGER provider_staging_release_approve BEFORE UPDATE ON releases
WHEN NEW.state='approved' AND NEW.approved_by NOT GLOB 'stg-*'
BEGIN SELECT RAISE(ABORT,'staging release approver required'); END;
