# POS authentication hardening

Base: `pos/development` at `4c4938ca7c7e2f4e09b0e3315263fe83ed1af5aa`.
Scope: credential guessing, administrative reauthentication, server-side session lifetimes and credential input boundaries. For general guidance see the [OWASP Authentication Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html) and [NIST SP 800-63B-4](https://pages.nist.gov/800-63-4/sp800-63b.html). This implements practical safeguards for a single-server offline POS, not a claim of certification or an Internet-facing deployment.

## Findings and changes

1. The previous CI cache throttler used the same small capacity for every account and the source IP, including successful logins; default cache backup could be a dummy handler. Its username key used case conversion only. The new limiter stores short-lived HMAC-keyed counters under nonpublic `writable/login-security`; an exclusive local file lock and atomic state replacement ensure concurrent PHP workers cannot independently admit guesses. It fails closed with a friendly 503 if the security store cannot be read or written. Expired counters are pruned, state size is bounded, and repeating a refused request does not extend the lock, consume unrelated budgets, or amplify disk writes/logs. No raw password, username, or IP is stored by the limiter.
2. The account lookup uses the same active employee table/collation as authentication. Equivalent names for an existing account receive the same counter; unknown identities are folded and rate-limited too. The default is five admitted attempts per account per 60-second window and 30 per source per 60 seconds, so a single targeted account normally cannot monopolize the shop's shared-network allowance. A correct login clears the account's budget, not the source budget. The login and migration endpoints share a budget; current-password guesses in the authenticated change-password form have a separate scoped budget. Limits are temporary, not permanent account suspension. Unknown/disabled accounts use a dummy password verification to reduce timing distinctions; error messages remain generic.
3. Rate-limited normal logins show a local responsive page with remaining wait time; AJAX/migration/password-change paths receive HTTP 429 with `Retry-After` and JSON. No external CAPTCHA dependency was added.
4. Migration required valid credentials previously but did not verify administrator status. Both migration entry points now require administrator credentials on an existing installation and clear any transient authentication identity, including on exceptions. Missing/empty migration history no longer implies an empty database if other tables exist; public first installation is available only on an otherwise empty DB and rechecked under the migration lock. Actual migration errors stay in server logs rather than raw client responses.
5. The session ID is still regenerated upon authentication and existing credential proof checks continue to revoke sessions when passwords change or accounts are disabled. Add server-side idle (2 hours) and absolute (24 hours) authentication deadlines, independently of garbage collection. Existing proof-valid sessions acquire timestamps lazily on the first subsequent request; there is no global forced logout just to upgrade. Malformed or expired timestamps fail closed. After expiration the normal login workflow applies; the operator should suspend unfinished sales before leaving the workstation.
6. Treat non-string/oversized/malformed credential fields safely; reject new passwords over the current bcrypt 72-byte boundary rather than silently truncating them. Existing passwords are not rewritten. Legacy short current passwords can still be replaced through the password-change form; the minimum for new passwords remains eight characters.

## Default policy, configurable in .env

```ini
# Existing secret, provisioned with php spark env:provision
# throttle.key = ''
# Separate budgets; account cap and shared IP cap
throttle.capacity = 5
throttle.ipCapacity = 30
throttle.seconds = 60
# Server-side session timeouts
auth.idleSeconds = 7200
auth.absoluteSeconds = 86400
```

Invalid/nonpositive values fall back to safe defaults, not unlimited access. If `throttle.ipCapacity` is omitted, its default is max(30, six times the account capacity), bounded by the implementation. State and lock are ignored by Git, and the write directory must be available to the PHP process. Keep this state on the local server filesystem. A future horizontally scaled deployment would require a shared atomic rate-limiter store; no such deployment is assumed. Limit resets on successful login only for the account, not the IP. No new schema migration and no changes to existing employees, cash, inventory, or other live data.

## Acceptance

- Unit/feature coverage: account vs source limits, case equivalence, invalid configuration, durable state, expiry without extension, unavailable store, explicit route protection, credential proof and server-enforced session timestamps.
- HTTP: real local MariaDB/PHP workers; six synthetic employee accounts; cross-session aliases, concurrent admission, usable cooldown HTML, correct login resetting account allowance, invalid input, non-admin migration denial, shared-network isolation, authenticated password-change rate limit, and missing migration-history denial.
- Separate real HTTP session lifetime scenario uses deliberately shortened fixture-only settings to exercise both idle and absolute expiration, including continuing activity.
- Fresh database initialization and previous CSRF, session revocation, routes/permissions and cash-shift scenarios are retested with disposable databases.

### Results

PHP 8.4.29 / CodeIgniter 4.7.7 / isolated MariaDB 11.8.9:

| Scenario | Successful checks |
|---|---:|
| Login hardening HTTP (including parallel workers, migration and password change) | 52 |
| Idle and absolute session expiration via actual HTTP | 7 |
| Fresh installation and first login | 7 |
| Existing multi-device password/account session revocation | 36 |
| Existing CSRF regression suite | 55 |
| Explicit route and permission matrix | 191 |
| Cash shift and sale/expense reconciliation | 72 |
| **Total** | **420** |

Full PHPUnit run on the hardening candidate: **8,210 tests, 13,552 assertions, zero errors or failures**, one existing PHPUnit deprecation notice. After reducing repeated blocked-request writes/logging and adding exception-safe identity cleanup for migration, retested the affected final classes: **131 tests, 1,982 assertions, zero errors or failures**. The final HTTP acceptance matrix above exercised the updated code. Both fresh public initialization and rejection of a missing migration journal on an existing database were proven on disposable schemas. Normal Windows/Herd deployment has not been physically tested.

Runtime limiter state and file-backed sessions are excluded from Git. No real data, production configuration, external messages or deployed database migrations were changed.
