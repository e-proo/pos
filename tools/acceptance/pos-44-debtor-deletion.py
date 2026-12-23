#!/usr/bin/env python3
"""POS-44 F10: guard financial and personal records using a disposable POS-42 fixture."""
import json
import re
from pathlib import Path
from runpy import run_path
from urllib.parse import urlsplit

directory = Path(__file__).parent
preflight = run_path(str(directory / 'pos-phase1.py'))
assert (urlsplit(preflight['base']).hostname in ('127.0.0.1', 'localhost')
        and re.fullmatch(r'pos_f10_[a-z0-9_]+_test|pos_f10_test', preflight['schema'])
        and preflight['db']('SELECT DATABASE()') == [[preflight['schema']]])
f = run_path(str(directory / 'pos-42-reconciliation.py'))
h, cid, full, mixed, opening, collect, checksums, act, drawer = (
    f[k] for k in ('h', 'cid', 'full', 'mixed', 'opening', 'collect', 'checksums', 'act', 'drawer')
)

def delete(*ids):
    page = h.request('customers')
    return json.loads(h.post('customers/delete', {'ids[]': ids}, page))

def customer_state(ids):
    members = ','.join(str(int(x)) for x in ids)
    return h.db(f'SELECT c.person_id,c.deleted,p.first_name,p.last_name,p.email '
                f'FROM T_customers c JOIN T_people p USING(person_id) '
                f'WHERE c.person_id IN ({members}) ORDER BY c.person_id')

clean = int(h.json_ok(h.post('customers/save', dict(f['customer_fields'], first_name='F10Clean',
                      email='fixture@example.invalid'), h.request('customers')), 'create debt-free control')['id'])
before = customer_state([cid, clean])
ledger = checksums()
denied = delete(cid)
h.check(denied['success'] is False and 'رصيد مستحق' in denied['message'], 'single debtor deletion is rejected in Arabic')
h.check(delete(clean, cid)['success'] is False and customer_state([cid, clean]) == before and checksums() == ledger,
        'mixed bulk selection stays unchanged, including the debt-free customer')

config = h.request('config')
settings = h.fdata(config, 'general_config_form')
settings['enforce_privacy'] = 'enforce_privacy'
settings.setdefault('image_allowed_types[]', ['png', 'jpg'])
h.json_ok(h.post('config/saveGeneral', settings, config), 'enable privacy mode on disposable fixture')
h.check(h.db("SELECT value FROM T_app_config WHERE `key`='enforce_privacy'") == [['1']],
        'fixture has privacy enforcement active')
h.check(delete(cid)['success'] is False and customer_state([cid, clean]) == before and checksums() == ledger,
        'privacy-mode deletion cannot anonymize debtor or edit ledgers')

act('open', {'drawer_id': drawer, 'opening_cash': '10000'})
for sale in (full, mixed):
    receipt, _ = collect(f'collections/collect/{sale}', 15000, 'cash')
    h.check('15000.00' in receipt, f'settled invoice {sale}')
h.check(delete(cid)['success'] is False and customer_state([cid, clean]) == before,
        'opening balance alone still protects customer')
receipt, _ = collect(f'collections/opening/{opening}', 15000, 'cash')
h.check('15000.00' in receipt, 'settled outstanding opening balance')
h.check(h.money(json.loads(h.request(f'customers/row/{cid}'))['total']) == 0,
        'customer directory row shows zero after the final collection')

ledger = checksums()
h.check(delete(clean, cid)['success'] is True, 'batch deletion allowed once both accounts are settled')
after = customer_state([cid, clean])
h.check(len(after) == 2 and all(row[1:] == ['1', row[0], row[0], ''] for row in after),
        'privacy mode anonymizes only after settlement')
h.check(checksums() == ledger, 'completed deletion preserves sales, vouchers, returns, cash ledger and inventory')
print('POS-44 F10 acceptance complete.', flush=True)
