# POS owner administration — isolated Beta only

## What is implemented

- Arabic RTL, responsive support and owner web interfaces at `/admin`, disabled by default.
- Support accounts can view customers/devices/releases only within their existing support scope, generate a single-use activation, and revoke a device with confirmation. No private signing keys or financial data are collected.
- A separate temporary owner credential can create synthetic Beta customers, suspend and enable their update access, and inspect immutable customer-action history. It cannot sign, publish, approve, withdraw, delete customers, or access customer POS data. Suspending access never stops offline sales or changes device registration.
- Browser credentials remain in memory for the open page, not storage or query strings. HTTPS, exact stage origin, ingress and both D1/R2 identity pins, bound SQL, role-specific auth/rate limits, strict CSP, no external resources.
- Owner credential provisioning is local only: `owner-admin-provision.mjs` supports status, create, rotate and disable; mutations require exact stage ID, rotation/disable require observed issuance timestamp. Two-hour token is shown only in an interactive local console; never share the token. Schema and Worker publication are separately gated.
- Existing signing and publication authority are unchanged; customer update channels and local credentials retain independent controls.

## Deployment gates (not executed by source changes)

1. Inspect the exact dedicated staging identity, private R2 bucket and D1 schema; verify existing owner device and release state. Preserve existing resources and data.
2. Review the optional `owner-admin-schema.sql` separately; apply once only to that verified isolated staging D1 after authorization and a schema backup. No migration or resource creation is implicit in the CLI.
3. Verify all expected owner tables and triggers exist. Use local provisioning with limited D1 and R2 credentials. Status is read-only. Do not retry after an uncertain mutation: inspect first.
4. Deploy the exact reviewed Worker on its existing staging route only with `POS_STAGING_ADMIN_UI=enabled` and, when the optional schema is verified, `POS_STAGING_OWNER_UI=enabled`. Default renderer continues to omit both opt-ins. No production, custom domain, new charges, or public releases authorized.
5. Confirm owner/support account isolation, synthetic customer create/suspend/enable, activation/revoke on a separate synthetic device, signed updates and offline sales unchanged. Do not use customer's existing active device for destructive test.
6. Commercial administration requires separate account security and lifecycle, audit/access policy, approved production trust, costs and exact final acceptance.

## Tests

`node --test test/*.test.mjs` runs local SQLite and actual Miniflare Workers/D1/R2 regression, including opt-in, wrong stage/root/ingress, scope, role collision, expiry, atomic customer action/audit, credential lifecycle, provider and publication regressions. Separate disposable browser rehearsal verifies RTL desktop/mobile, create/suspend/enable, activation/revoke, logout and zero external requests or browser storage. Browser rehearsal is not deployed-provider acceptance.

No live Cloudflare resource was changed in this development tranche.
