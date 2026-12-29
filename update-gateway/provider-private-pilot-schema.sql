-- Apply ONLY as a reviewed atomic migration over the exact dedicated
-- enrollment-only DB. No existing device credential or enrollment identity is
-- rewritten. New guards are installed before the old enrollment-only guards
-- are removed. Identity, policy, synthetic customer are inserted only after
-- migration succeeds. The old Worker fails closed once publication starts.
CREATE TABLE private_pilot_identity (
 id INTEGER PRIMARY KEY CHECK(id=1),
 pilot_id TEXT NOT NULL CHECK(length(pilot_id)=64 AND pilot_id NOT GLOB '*[^0-9a-f]*'),
 beta_customer_ref TEXT NOT NULL CHECK(beta_customer_ref='stg-pilot-'||substr(pilot_id,1,16)),
 marker_sha TEXT NOT NULL CHECK(length(marker_sha)=64 AND marker_sha NOT GLOB '*[^0-9a-f]*'),
 beta_root_pin TEXT NOT NULL CHECK(length(beta_root_pin)=64 AND beta_root_pin NOT GLOB '*[^0-9a-f]*'),
 review_pin TEXT NOT NULL CHECK(length(review_pin)=64 AND review_pin NOT GLOB '*[^0-9a-f]*'),
 owner_pin TEXT NOT NULL CHECK(length(owner_pin)=64 AND owner_pin NOT GLOB '*[^0-9a-f]*'),
 CHECK(beta_root_pin<>review_pin AND beta_root_pin<>owner_pin AND review_pin<>owner_pin)
);
CREATE TRIGGER private_pilot_identity_guard BEFORE INSERT ON private_pilot_identity
WHEN NOT EXISTS(SELECT 1 FROM stable_enrollment_identity e WHERE e.id=1 AND e.pilot_id=NEW.pilot_id
  AND e.customer_ref<>NEW.beta_customer_ref AND e.customer_ref NOT GLOB 'stg-*'
  AND e.stable_root_pin NOT IN (NEW.beta_root_pin,NEW.review_pin,NEW.owner_pin)
  AND e.delivery_pin NOT IN (NEW.beta_root_pin,NEW.review_pin,NEW.owner_pin)
  AND e.pilot_id NOT IN (NEW.beta_root_pin,NEW.review_pin,NEW.owner_pin)
  AND (SELECT count(*) FROM customers)=1
  AND EXISTS(SELECT 1 FROM customers WHERE id=e.customer_ref AND channel='stable')
  AND (SELECT count(*) FROM devices WHERE customer_id=e.customer_ref AND channel='stable' AND active=1 AND expires>unixepoch())=1)
 OR EXISTS(SELECT 1 FROM releases) OR EXISTS(SELECT 1 FROM publisher_accounts)
 OR EXISTS(SELECT 1 FROM publisher_policy) OR EXISTS(SELECT 1 FROM blobs)
 OR EXISTS(SELECT 1 FROM channel_heads) OR EXISTS(SELECT 1 FROM grants)
BEGIN SELECT RAISE(ABORT,'exact enrolled private pilot required'); END;
CREATE TRIGGER private_pilot_identity_no_update BEFORE UPDATE ON private_pilot_identity
BEGIN SELECT RAISE(ABORT,'immutable private pilot identity'); END;
CREATE TRIGGER private_pilot_identity_no_delete BEFORE DELETE ON private_pilot_identity
BEGIN SELECT RAISE(ABORT,'immutable private pilot identity'); END;
CREATE TRIGGER private_pilot_customer_insert BEFORE INSERT ON customers
WHEN NOT EXISTS(SELECT 1 FROM stable_enrollment_identity e JOIN private_pilot_identity p ON p.id=e.id
 WHERE (NEW.channel='stable' AND e.customer_ref=NEW.id) OR (NEW.channel='beta' AND p.beta_customer_ref=NEW.id))
BEGIN SELECT RAISE(ABORT,'private pilot customer scope'); END;
CREATE TRIGGER private_pilot_customer_no_delete BEFORE DELETE ON customers
BEGIN SELECT RAISE(ABORT,'immutable pilot customer identity'); END;
CREATE TRIGGER private_pilot_support_insert BEFORE INSERT ON support_accounts
WHEN NEW.customer_id IS NULL OR NEW.id NOT GLOB 'pilot-support-*'
 OR NOT EXISTS(SELECT 1 FROM customers WHERE id=NEW.customer_id)
 OR NEW.credential_hash GLOB '*[^0-9a-f]*'
 OR EXISTS(SELECT 1 FROM credential_history WHERE digest=NEW.credential_hash)
 OR EXISTS(SELECT 1 FROM activations WHERE code_hash=NEW.credential_hash)
BEGIN SELECT RAISE(ABORT,'customer-scoped pilot support required'); END;
CREATE TRIGGER private_pilot_activation BEFORE INSERT ON activations
WHEN NOT EXISTS(SELECT 1 FROM customers WHERE id=NEW.customer_id AND channel=NEW.channel)
 OR NOT EXISTS(SELECT 1 FROM support_accounts WHERE id=NEW.support_id AND customer_id=NEW.customer_id AND active=1 AND expires>NEW.created)
 OR EXISTS(SELECT 1 FROM devices WHERE customer_id=NEW.customer_id AND active=1 AND expires>NEW.created)
 OR EXISTS(SELECT 1 FROM activations WHERE customer_id=NEW.customer_id AND consumed IS NULL AND expires>NEW.created)
BEGIN SELECT RAISE(ABORT,'only one outstanding or active device per pilot seat'); END;
CREATE TRIGGER private_pilot_device BEFORE INSERT ON devices
WHEN NEW.activation_id IS NULL
 OR NOT EXISTS(SELECT 1 FROM activations a WHERE a.id=NEW.activation_id AND a.device_id=NEW.id AND a.customer_id=NEW.customer_id AND a.channel=NEW.channel AND a.cohort=NEW.cohort AND a.previous_device IS NEW.replaces AND a.consumed IS NULL AND a.expires>NEW.created)
 OR NOT EXISTS(SELECT 1 FROM customers WHERE id=NEW.customer_id AND channel=NEW.channel)
 OR EXISTS(SELECT 1 FROM devices WHERE customer_id=NEW.customer_id AND active=1 AND expires>NEW.created)
BEGIN SELECT RAISE(ABORT,'only one active device per pilot seat'); END;
CREATE TRIGGER private_pilot_policy BEFORE INSERT ON publisher_policy
WHEN NOT EXISTS(SELECT 1 FROM stable_enrollment_identity e JOIN private_pilot_identity p ON p.id=e.id
 WHERE NEW.stable_root_pin=e.stable_root_pin AND NEW.beta_root_pin=p.beta_root_pin
 AND NEW.review_pin=p.review_pin AND NEW.owner_pin=p.owner_pin)
BEGIN SELECT RAISE(ABORT,'independently pinned pilot policy required'); END;
CREATE TRIGGER private_pilot_publisher BEFORE INSERT ON publisher_accounts
WHEN NOT EXISTS(SELECT 1 FROM publisher_policy WHERE id=1)
 OR (NEW.id NOT GLOB ('pilot-beta-'||NEW.role||'-*') AND NEW.id NOT GLOB ('pilot-stable-'||NEW.role||'-*'))
 OR NEW.credential_hash GLOB '*[^0-9a-f]*'
BEGIN SELECT RAISE(ABORT,'channel-specific pilot publisher required'); END;
CREATE TRIGGER private_pilot_publisher_update BEFORE UPDATE ON publisher_accounts
WHEN NEW.credential_hash GLOB '*[^0-9a-f]*'
BEGIN SELECT RAISE(ABORT,'invalid pilot publisher credential'); END;
CREATE TRIGGER private_pilot_release BEFORE INSERT ON releases
WHEN NEW.visibility<>'private' OR NEW.created_by NOT GLOB ('pilot-'||NEW.channel||'-builder-*')
 OR NOT EXISTS(SELECT 1 FROM publisher_accounts WHERE id=NEW.created_by AND role='builder')
 OR NOT EXISTS(SELECT 1 FROM publisher_policy WHERE id=1)
BEGIN SELECT RAISE(ABORT,'private scoped release required'); END;
CREATE TRIGGER private_pilot_authority BEFORE INSERT ON release_authority
WHEN NEW.scope<>'pilot' OR NEW.parent_release IS NOT NULL
BEGIN SELECT RAISE(ABORT,'pilot scope cannot expand'); END;
CREATE TRIGGER private_pilot_scope BEFORE INSERT ON release_pilot
WHEN NOT EXISTS(SELECT 1 FROM releases r JOIN customers c ON c.channel=r.channel WHERE r.id=NEW.release_id AND c.id=NEW.customer_id)
BEGIN SELECT RAISE(ABORT,'exact channel pilot seat required'); END;
CREATE TRIGGER private_pilot_review BEFORE UPDATE ON releases
WHEN NEW.state='approved' AND (NEW.approved_by NOT GLOB ('pilot-'||NEW.channel||'-approver-*')
 OR NOT EXISTS(SELECT 1 FROM publisher_accounts WHERE id=NEW.approved_by AND role='approver')
 OR (SELECT count(*) FROM release_pilot WHERE release_id=NEW.id)<>1
 OR NOT EXISTS(SELECT 1 FROM release_authority WHERE release_id=NEW.id AND scope='pilot')
 OR NOT EXISTS(SELECT 1 FROM release_seals WHERE release_id=NEW.id AND record_digest=NEW.record_digest))
BEGIN SELECT RAISE(ABORT,'exact sealed pilot review required'); END;
CREATE TRIGGER private_pilot_publish BEFORE UPDATE ON releases
WHEN NEW.state='published' AND ((SELECT count(*) FROM release_pilot WHERE release_id=NEW.id)<>1
 OR NOT EXISTS(SELECT 1 FROM release_seals WHERE release_id=NEW.id AND record_digest=NEW.record_digest)
 OR NOT EXISTS(SELECT 1 FROM release_authority WHERE release_id=NEW.id AND scope='pilot')
 OR (NEW.channel='stable' AND EXISTS(SELECT 1 FROM release_authority a JOIN releases b ON b.id=a.beta_release WHERE a.release_id=NEW.id AND b.expires<=unixepoch())))
BEGIN SELECT RAISE(ABORT,'exact sealed pilot required'); END;
-- No old scope/update/identity guards are removed unless they must allow the
-- synthetic Beta seat or the reviewed publisher authority. Retain existing
-- immutability, duplicate activation, general promotion and high-water guards.
DROP TRIGGER stable_enrollment_customer;
DROP TRIGGER stable_enrollment_support;
DROP TRIGGER stable_enrollment_activation;
DROP TRIGGER stable_enrollment_device;
DROP TRIGGER stable_enrollment_no_publisher;
DROP TRIGGER stable_enrollment_no_release;
DROP TRIGGER stable_enrollment_no_policy;
