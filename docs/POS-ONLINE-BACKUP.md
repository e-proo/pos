# Online encrypted backup and configurable native schedule

**Engineering candidate; not released.** Application and maintenance manager are paired signed
updates. The R7 fixed bootstrap is unchanged: its existing `ScheduleBackup` action transports a
strict schedule specification to the independently verified manager. No trust-root or publication
changes are required.

## Operator experience

The Maintenance Center Backup workspace shows the most recent verified backup, the automation
state, the next Windows-local time, and the last scheduled attempt and outcome. **نسخ الآن** is manual;
**إدارة الجدولة** offers disabled, daily, weekly (one weekday), or custom (multiple weekdays)
with local time and explicit confirmation. Disabling never deletes old backups. The task is
managed only if the exact POS name, root-bound launcher arguments, SYSTEM identity, highest run
level, and supported trigger match; an unknown or active conflicting task is not overwritten.

With a compatible signed application the manual/scheduled backup does not close cash shifts,
stop Apache, reopen services, or alter business records. Sales continue. A conflicting protected
operation or media mutation can defer the attempt; this is shown separately from a failed backup.
A scheduled result of zero alone never asserts a verified backup; only the protected receipt
from SYSTEM for the corresponding run can. A missing receipt is explicitly unconfirmed.
Older applications retain the earlier closed-shift path and the interface identifies its limitation;
do not promise open-shift backup until both signed components are active.

## Consistency and boundaries

- Financial data: MariaDB `--single-transaction --quick --skip-lock-tables`; reject any non-InnoDB
  base table, unexpected runtime grants, persistent routines or scheduled database events.
- Persistent media: the signed app uses a database-specific MariaDB advisory lease spanning the
  file creation, its dependent DB commit/rollback, and failed-upload cleanup. The company logo and
  item pictures are the current persistent writers. Native SafeMedia rejects writes without the
  lease; removing a logo is a DB-only operation. Sales mail/PDF temporary files are outside the
  backup inventory; writable/uploads contains only static import templates in the audited app.
- The signed manager requires the exact protocol marker and contract source files bound to the
  active installed application package, whose envelope SHA was historically observed through the
  protected, independently pinned payload-verification journal. Old metadata expiry alone does
  not authorize new code. Relevant application/config files must not be writable by non-admin/SYSTEM.
- The manager maintains the same media lease and the existing migration lease throughout dump,
  archive, and authentication. It holds the protected native update-operation lock. No application
  source is executed as administrator. Before publication it rechecks the leases, installed
  identity, configuration digest, and transactional table rule. If the guard is lost the archive
  is never published. A media writer may need to retry; ordinary financial requests do not use
  this lease. App/manager builds that change persistent writers must preserve the audited protocol.
- The encryption, authenticated verification, and restore-stage format remain unchanged. Online
  backup streams a bounded private dump, checks disk reserve and conservative archive capacity.
  It cleans its own protected temporary work; any process-killed leftover is private and not a
  verified recovery point. No interruption path restores a live database automatically.
- Update/apply, runtime maintenance, restore and recovery still use their existing closed-shift
  gates. Do not use the online backup authorization for any of those operations.

Legacy CLI HH:mm remains create-only. Explicit `daily:03:00`, `weekly:03:00:Friday`,
`custom:03:00:Monday,Friday`, and `disable` are recognized; arbitrary text, scripts, dates,
or unknown weekdays are rejected. The UI emits only these predefined forms.

## Evidence

- Focused actual PHP 8.4.29 / MariaDB 11.8.9 Linux lab (`tools/acceptance/pos-online-backup.php`):
  11 checks passed, including denial of nontransactional tables, deferral when a media writer
  holds the lease, concurrent committed financial sale/stock pairs while backup owns its lease,
  encrypted verification, open shift preserved, isolated actual restore import, matching financial
  pairs and media, and lock release. The fixture requires an explicitly designated otherwise-empty
  freshly started local DB server and does not read any store data.
- Native Windows acceptance extends `pos-native-manager.ps1` and
  `pos-native-runtime-sale.py`: daily/weekly/custom/disable readback, real sale during online backup,
  scheduled SYSTEM backup with an open shift, and unchanged Apache/MariaDB PIDs. Native Windows
  CI and actual cashier acceptance remain mandatory before signing or claiming complete delivery.
