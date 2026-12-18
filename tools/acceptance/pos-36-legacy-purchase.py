#!/usr/bin/env python3
"""Build one ordinary YER legacy receipt through the app before POS-36 upgrade."""
import os
import re
from pathlib import Path
from runpy import run_path

fx = run_path(str(Path(__file__).with_name('pos-phase1.py')))
base, schema, db, request, post, check, json_ok, stock = (
    fx[k] for k in ('base', 'schema', 'db', 'request', 'post', 'check', 'json_ok', 'stock')
)
assert (fx['urlsplit'](base).hostname in {'127.0.0.1', 'localhost'}
        and re.fullmatch(r'pos[a-z0-9_]*acceptance[a-z0-9_]*', schema)
        and db('SELECT DATABASE()') == [[schema]] and db('SELECT COUNT(*) FROM T_receivings') == [['0']])
post('login', {'username': os.environ.get('POS_TEST_USERNAME', 'admin'),
               'password': os.environ.get('POS_TEST_PASSWORD', 'pointofsale')}, request('login'))
fields = dict.fromkeys(('email', 'phone_number', 'address_1', 'address_2', 'city', 'state', 'zip', 'country',
                        'comments', 'gender', 'agency_name', 'category', 'account_number', 'tax_id'), '')
fields.update(first_name='Legacy', last_name='Supplier', company_name='POS36 Legacy Supplier')
supplier = int(json_ok(post('suppliers/save', fields, request('suppliers')), 'POS-36 legacy supplier fixture')['id'])
before = stock()
page = post('receivings/changeMode', {'mode':'receive'}, request('receivings'))
page = post('receivings/selectSupplier', {'supplier':supplier}, page)
page = post('receivings/add', {'item':'2000000000015'}, page)
key = re.search(r'name="receiving_request_key" value="([a-f0-9]{32})"', page)[1]
receipt = post('receivings/complete', {'receiving_request_key':key, 'payment_type':'Cash'}, page)
check('RECV 1' in receipt and db('SELECT COUNT(*) FROM T_receivings') == [['1']]
      and stock()['2000000000015'] == before['2000000000015']+1,
      'POS-36 ordinary legacy receipt added to populated upgrade fixture')
