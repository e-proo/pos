# POS-95 — categorized acceptance for the installed private POS

Routine application changes run the affected regression suites against the
installed target: **PHP 8.4 / MariaDB 11.8.9**, plus changed-file checks.
The native package rehearsal verifies the pinned installed runtime (PHP
8.4.29, Apache 2.4.72, MariaDB 11.8.9, VC++ 14.52.37025.0 or compatible shared
runtime). The 16-combination compatibility matrix stays available for broad,
dependency, runtime, installer, protected security/configuration and unclassified
changes; it is not rerun for every routine screen or feature edit.

The scope planner derives the complete exact Git path inventory rather than
accepting operator-chosen test lists. The exported policy defines these domains:

| Domain | Trigger and focused acceptance |
|---|---|
| Register | Sale modes, checkout, linked returns, sale tender and source cost |
| Inventory | Item CRUD, barcodes, unit conversions, stock and receiving |
| Excel import | Template/workbook, field-specific validation, safe bulk import |
| Exchange and repricing | Original currency, rates, item and package repricing, actual checkout |
| Customer debts | Opening debts, collections, customer statements and journeys |
| Supplier payables | Opening terms, supplier payments, reversals, shift and cash movements |
| Reporting | Report workspace, inventory valuation and currency classification |
| Shared UI | Header, forms, active navigation, visible grants and login/no-access regressions |

A shared model selects all explicitly mapped consumers; a leaf view, label or
asset selects only its mapped domain. Changed known tests remain selected.
Unknown or protected paths fail closed, not as a passing test. CSS-only scope
still runs the relevant browser journeys and static/asset checks, not unrelated
PHP suites.

A routine development push has a distinct `private-dev-*` scope computed from
the exact push base and head; no candidate marker, overlay exclusion, schema
exception or release authority is available to that route. It never signs or
publishes anything.

## Schema and release boundaries

The private release scope starts at the exact last independently accepted
installed application, not merely the previous development commit. The
`private-app-schema` profile is exceptional: a migration must be a **new file**
(status A), ordinary non-executable mode, with a SHA-256 matching an explicitly
reviewed policy entry. This reviewed release requires both exact package-price anchor migrations together; the first alone would alter existing table checksums. Existing migration modification/removal, unreviewed
schema changes, protected inputs, dependency/runtime/configuration changes or
ambiguous history require full acceptance. This planner only establishes the
scope; the independent artifact interpreter, old→new schema rehearsal,
verified backup/rollback, preserved existing financial records, exact
package identity and successful required evidence remain necessary. No path
alone grants migration acceptance.

A candidate with a reviewed policy-only ancestor can use the established
overlay mechanism. Interleaved app and policy history may use an independently
reviewed exact policy commit which is the candidate's single parent; the
candidate itself must change only its marker. The full prior-to-candidate
inventory is partitioned into explicitly reviewed policy files and application
paths, never discarded. The pinned policy and exact changed overlay files must
still be independently verified by the owner-side tool. The classifier itself
cannot authorize release or publication.
