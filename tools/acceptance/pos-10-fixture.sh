#!/usr/bin/env bash
# Only for a private loopback MariaDB fixture created by phase 2 acceptance.
set -euo pipefail
: "${POS10_DB_WRITE_CLI:?Set a disposable-database client wrapper first}"
: "${POS_ACCEPTANCE_DATABASE:?Set the name of the isolated acceptance database}"
prefix=${POS_DB_PREFIX:-ospos_}
[[ "$POS_ACCEPTANCE_DATABASE" =~ ^(pos|ospos)[a-z0-9_]*(acceptance|test)[a-z0-9_]*$ && "$prefix" =~ ^[a-zA-Z0-9_]+$ ]]
[[ "${POS_URL:-}" =~ ^http://(127\.0\.0\.1|localhost):[0-9]+/?$ ]]
[[ "$("$POS10_DB_WRITE_CLI" -NBe 'SELECT DATABASE()')" == "$POS_ACCEPTANCE_DATABASE" ]]
# Both markers must exist and the original invoice must be held by its synthetic customer.
markers=$("$POS10_DB_WRITE_CLI" -NBe "
    SELECT COUNT(*) FROM ${prefix}customer_receivables r
    JOIN ${prefix}sales s USING(sale_id)
    JOIN ${prefix}people p ON p.person_id=r.customer_id
    WHERE s.invoice_number IN ('81201','81202') AND UPPER(p.first_name)='TEST-P1'")
[[ "$markers" == 2 ]]
case "$1" in
    backdate-opened)
        [[ "${2:-}" =~ ^[0-9]+$ ]]
        sql="UPDATE ${prefix}customer_receivables r
             JOIN ${prefix}sales s USING(sale_id)
             JOIN ${prefix}people p ON p.person_id=r.customer_id
             SET r.opened_at=DATE_SUB(r.opened_at,INTERVAL 100 DAY)
             WHERE s.sale_id=$2 AND s.invoice_number BETWEEN '91001' AND '91007'
               AND UPPER(p.first_name)='TEST-P10'"
        ;;
    deny-edit|allow-edit|deny-read|allow-read)
        [[ "${POS_TEST_USERNAME:-admin}" == admin ]]
        case "$1" in *-edit) grant=sales_delete ;; *-read) grant=reports_sales ;; esac
        case "$1" in
            deny-*) sql="DELETE FROM ${prefix}grants WHERE permission_id='$grant' AND person_id=1" ;;
            allow-*) sql="INSERT IGNORE INTO ${prefix}grants(permission_id,person_id,menu_group) VALUES('$grant',1,'office')" ;;
        esac
        ;;
    *) exit 2 ;;
esac
exec "$POS10_DB_WRITE_CLI" -NBe "$sql"
