#!/usr/bin/env python3
"""POS-44 F06: due-date boundaries; disposable fixture only."""
import csv
import datetime as dt
import json
from decimal import Decimal as D
from io import StringIO
from pathlib import Path
from runpy import run_path
from urllib.parse import urlencode


f = run_path(str(Path(__file__).with_name('pos-42-reconciliation.py')))
h, cid, today, full, label, opening = (f[k] for k in ('h','cid','today','full','label','opening'))
target = 'customers/receivables'
buckets = ('future', 'today', 'days_1_30', 'days_31_60', 'days_61_90', 'days_91_plus', 'undated')

def endpoint(**query):
    return target + '?' + urlencode(dict(q=label, **query))

def payload(**query):
    return json.loads(h.request(endpoint(format='json', **query)))

def valid(row, bucket, overdue):
    expected = dict.fromkeys(buckets, D(0))
    expected['future'], expected['undated'] = D(15000), D(15000)
    expected[bucket] += D(15000)
    return (D(row['outstanding']) == 45000 and D(row['overdue']) == overdue
            and {k: D(row[k]) for k in buckets} == expected)

# Synthetic fixture dates only. Exercise the public report, not a duplicate of its SQL.
h.check(payload()['today'] == str(today), 'report date matches the Aden fixture date')
for days, bucket in [(-1,'future'),(0,'today'),(1,'days_1_30'),(30,'days_1_30'),
                     (31,'days_31_60'),(60,'days_31_60'),(61,'days_61_90'),
                     (90,'days_61_90'),(91,'days_91_plus'),(None,'undated')]:
    date = 'NULL' if days is None else f"'{today - dt.timedelta(days=days)}'"
    h.db(f'UPDATE T_customer_receivables SET due_date={date} WHERE sale_id={full}')
    due = D(15000) if days is not None and days > 0 else D(0)
    out = payload()
    h.check(out['count']==1 and valid(out['rows'][0], bucket, due)
            and D(out['outstanding'])==45000 and D(out['overdue'])==due,
            f'F06 boundary {days}: {bucket}, balance 45,000, overdue {due}')
    h.check(payload(filter=bucket)['count']==1 and payload(filter='overdue')['count']==int(bool(due)),
            f'F06 filters agree for {days}')
    report = list(csv.reader(StringIO(h.request(endpoint(format='csv')).lstrip('\ufeff'))))
    h.check([D(v) for v in report[-1][5:]]==[D(out['rows'][0][b]) for b in buckets],
            f'F06 CSV buckets equal the screen data for {days}')

h.db(f"UPDATE T_customer_receivables SET due_date='{today}' WHERE sale_id={full}")
h.check(D(json.loads(h.request(f'customers/statement/{cid}?format=json'))['outstanding'])==45000,
        'F06 changing fixture due dates leaves customer financial balance intact')

print('POS-44 F06 acceptance complete.', flush=True)
