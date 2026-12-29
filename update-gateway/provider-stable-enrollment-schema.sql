-- Enrollment-only pilot. Apply to a NEW dedicated D1 after schema.sql, never to staging.
CREATE TABLE stable_enrollment_identity (
 id INTEGER PRIMARY KEY CHECK(id=1),
 pilot_id TEXT NOT NULL CHECK(length(pilot_id)=64 AND pilot_id NOT GLOB '*[^0-9a-f]*'),
 origin TEXT NOT NULL CHECK(origin LIKE 'https://%'),
 marker_sha TEXT NOT NULL CHECK(length(marker_sha)=64 AND marker_sha NOT GLOB '*[^0-9a-f]*'),
 stable_root_pin TEXT NOT NULL CHECK(length(stable_root_pin)=64 AND stable_root_pin NOT GLOB '*[^0-9a-f]*'),
 delivery_pin TEXT NOT NULL CHECK(length(delivery_pin)=64 AND delivery_pin NOT GLOB '*[^0-9a-f]*'),
 customer_ref TEXT NOT NULL CHECK(length(customer_ref) BETWEEN 1 AND 64 AND customer_ref NOT GLOB '*[^a-z0-9_-]*')
);
CREATE TRIGGER stable_enrollment_identity_empty BEFORE INSERT ON stable_enrollment_identity
WHEN EXISTS(SELECT 1 FROM customers) OR EXISTS(SELECT 1 FROM support_accounts) OR EXISTS(SELECT 1 FROM publisher_accounts)
 OR EXISTS(SELECT 1 FROM releases) OR EXISTS(SELECT 1 FROM devices) OR EXISTS(SELECT 1 FROM activations)
 OR EXISTS(SELECT 1 FROM blobs) OR EXISTS(SELECT 1 FROM grants) OR EXISTS(SELECT 1 FROM audit)
 OR EXISTS(SELECT 1 FROM channel_heads) OR EXISTS(SELECT 1 FROM limits)
 OR EXISTS(SELECT 1 FROM publisher_policy)
BEGIN SELECT RAISE(ABORT,'dedicated empty enrollment database required'); END;
CREATE TRIGGER stable_enrollment_identity_no_update BEFORE UPDATE ON stable_enrollment_identity
BEGIN SELECT RAISE(ABORT,'immutable supervised enrollment identity'); END;
CREATE TRIGGER stable_enrollment_identity_no_delete BEFORE DELETE ON stable_enrollment_identity
BEGIN SELECT RAISE(ABORT,'immutable supervised enrollment identity'); END;
CREATE TRIGGER stable_enrollment_customer BEFORE INSERT ON customers
WHEN NEW.channel<>'stable' OR NOT EXISTS(SELECT 1 FROM stable_enrollment_identity WHERE id=1 AND customer_ref=NEW.id)
BEGIN SELECT RAISE(ABORT,'only the approved Stable customer'); END;
CREATE TRIGGER stable_enrollment_customer_update BEFORE UPDATE ON customers
WHEN NEW.id<>OLD.id OR NEW.channel<>OLD.channel
BEGIN SELECT RAISE(ABORT,'immutable customer identity'); END;
CREATE TRIGGER stable_enrollment_support BEFORE INSERT ON support_accounts
WHEN NEW.id NOT GLOB 'pilot-support-*' OR NEW.customer_id IS NULL
 OR NOT EXISTS(SELECT 1 FROM stable_enrollment_identity WHERE customer_ref=NEW.customer_id)
 OR NEW.credential_hash GLOB '*[^0-9a-f]*'
 OR EXISTS(SELECT 1 FROM credential_history WHERE digest=NEW.credential_hash)
 OR EXISTS(SELECT 1 FROM activations WHERE code_hash=NEW.credential_hash)
BEGIN SELECT RAISE(ABORT,'scoped pilot support required'); END;
CREATE TRIGGER stable_enrollment_support_update BEFORE UPDATE ON support_accounts
WHEN NEW.id<>OLD.id OR NEW.customer_id IS NOT OLD.customer_id
 OR NEW.credential_hash GLOB '*[^0-9a-f]*'
 OR EXISTS(SELECT 1 FROM credential_history WHERE digest=NEW.credential_hash)
 OR EXISTS(SELECT 1 FROM activations WHERE code_hash=NEW.credential_hash)
BEGIN SELECT RAISE(ABORT,'immutable support scope'); END;
CREATE TRIGGER stable_enrollment_activation BEFORE INSERT ON activations
WHEN NEW.channel<>'stable' OR NOT EXISTS(SELECT 1 FROM stable_enrollment_identity WHERE customer_ref=NEW.customer_id)
 OR EXISTS(SELECT 1 FROM devices WHERE customer_id=NEW.customer_id AND active=1 AND expires>NEW.created)
 OR EXISTS(SELECT 1 FROM activations WHERE customer_id=NEW.customer_id AND consumed IS NULL AND expires>NEW.created)
BEGIN SELECT RAISE(ABORT,'only one outstanding or active supervised device'); END;
CREATE TRIGGER stable_enrollment_device BEFORE INSERT ON devices
WHEN NEW.channel<>'stable' OR NEW.activation_id IS NULL
 OR NOT EXISTS(SELECT 1 FROM stable_enrollment_identity WHERE customer_ref=NEW.customer_id)
 OR EXISTS(SELECT 1 FROM devices WHERE customer_id=NEW.customer_id AND active=1 AND expires>NEW.created)
BEGIN SELECT RAISE(ABORT,'only one active supervised device'); END;
CREATE TRIGGER stable_enrollment_device_scope BEFORE UPDATE ON devices
WHEN NEW.id<>OLD.id OR NEW.customer_id<>OLD.customer_id OR NEW.channel<>OLD.channel OR (OLD.active=0 AND NEW.active=1)
BEGIN SELECT RAISE(ABORT,'immutable device scope'); END;
CREATE TRIGGER stable_enrollment_no_publisher BEFORE INSERT ON publisher_accounts
BEGIN SELECT RAISE(ABORT,'publication not authorized'); END;
CREATE TRIGGER stable_enrollment_no_release BEFORE INSERT ON releases
BEGIN SELECT RAISE(ABORT,'publication not authorized'); END;
CREATE TRIGGER stable_enrollment_no_policy BEFORE INSERT ON publisher_policy
BEGIN SELECT RAISE(ABORT,'publication not authorized'); END;
