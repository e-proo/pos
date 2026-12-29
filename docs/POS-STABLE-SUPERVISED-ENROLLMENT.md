# Stable supervised enrollment — engineering groundwork only

This is a separate, private, one-device enrollment pilot. It does not
authorize a commercial release, upload an application, expose a public
download, or replace the Beta gateway. Existing customer/store databases,
POS installations and staging resources are not part of this change.

The existing provider staging entrypoint, identity and transports deliberately
reject Stable publication. The new entrypoint has independent D1/R2 bindings,
an immutable marker bound to a reviewed delivery record and Stable root pin,
an exact workers.dev pilot origin, a single Stable customer reference,
customer-scoped support and at most one eligible active device. Support can
issue a single-use 15-minute activation, inspect the registered device,
revoke it and the device can rotate credentials. The existing native manager
continues to protect its private device credential. Public, owner-creation,
publisher, grant and download routes are intentionally unavailable until a
separate signed update distribution authority is built and accepted.
A successful check returns no_eligible_release; this is not evidence of an
actual update. No customer sales or credentials are stored in source control.

The local renderer accepts public config only, emits an exact worker config,
identity SQL with bound parameters and a create-only R2 marker.
It makes no Cloudflare calls and does not verify the owner signature by itself.
Before any live deployment independently verify the exact signed one-device
record via pos-stable-delivery-decision.php verify and match its SHA and Stable
root to the pins. Check the account and usage, obtain separate approval for
any paid service, allocate only new dedicated resources and verify they are
empty. Scope support to the one reviewed customer and provision its independent
short-lived credential locally (never chat, GitHub, or the Worker source).
Verify the exact deployed TLS origin, marker/bindings, rejected unauthorized
requests, registration, check, rotation and revocation. No paid plan or
commercial distribution is implied.

The reviewed publication chain still needs a separate Stable private pilot
authority using the exact Beta-tested bytes, independent review and owner
approval, package/catalog signatures and immutable objects. Do not relax
provider-staging constraints or insert a release manually. The enrollment
schema blocks publication by design. This groundwork must not be presented as
a complete production/update service.

Local test: node --test test/provider-stable-enrollment.test.mjs
test/provider-staging.test.mjs test/support-admin.test.mjs test/owner-admin.test.mjs
(from update-gateway, on one line). Uses synthetic real Miniflare D1/R2;
no live Cloudflare I/O. Exact production usage and provider evidence remain
unverified.
