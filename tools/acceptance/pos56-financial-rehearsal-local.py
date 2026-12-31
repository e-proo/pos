#!/usr/bin/env python3
"""Local synthetic additive schema / finance rehearsal. Not evidence of Windows update.
Requires an explicitly provisioned empty loopback DB and disposable source copy;
the fixture never runs against a store DB or ordinary tracked source checkout.
"""
import datetime as dt
import os
import re
import subprocess
import sys
from pathlib import Path
from urllib.parse import urlsplit

source=Path(__file__).resolve().parents[2]
requested=os.environ.get('POS56_CONFIRM_DISPOSABLE_SOURCE','')
assert os.name!='nt' and requested and Path(requested).resolve()==source and not (source/'.git').exists()
assert Path.cwd().resolve()==source
schema=os.environ['POS_ACCEPTANCE_DATABASE']
assert re.fullmatch(r'pos_pos56_financial_rehearsal_local_test_[0-9]+',schema)
u=urlsplit(os.environ['POS_URL']);assert u.hostname=='127.0.0.1' and u.scheme=='http'
def db(q):
    assert q.startswith(('SHOW FULL TABLES','CHECKSUM TABLE','SELECT '))
    return subprocess.check_output([os.environ['POS_DB_CLI'],'-N','-B','-e',q],text=True)
assert db('SELECT DATABASE();').strip()==schema
assert db('SELECT COUNT(*) FROM ospos_sales;').strip()=='0'
p=Path(__file__).with_name('pos56-financial-rehearsal.py')
subprocess.run([sys.executable,str(p),'before'],check=True)
def checks():
    names=[v.split('\t')[0] for v in db('SHOW FULL TABLES WHERE Table_type="BASE TABLE";').splitlines()]
    assert all(re.fullmatch(r'ospos_[A-Za-z0-9_]+',name) for name in names)
    return {name:db('CHECKSUM TABLE `'+name+'` EXTENDED;').split('\t')[-1].strip() for name in names if name not in ('ospos_sessions','ospos_migrations')}
before=checks()
assert len(before)>=20
migration_dir=source/'app/Database/Migrations'
source_schema=max(p.name[:14] for p in migration_dir.glob('[0-9]*_*.php') if re.match(r'^\d{14}_',p.name))
current_schema=db('SELECT MAX(version) FROM ospos_migrations;').strip()
assert current_schema==source_schema, 'disposable source and database migration ledgers differ'
target_schema=(dt.datetime.strptime(current_schema,'%Y%m%d%H%M%S')+dt.timedelta(seconds=1)).strftime('%Y%m%d%H%M%S')
assert target_schema>current_schema
migration=migration_dir/(target_schema+'_Pos56LabOnly.php')
assert not migration.exists()
migration.write_text("""<?php
namespace App\\Database\\Migrations;
use CodeIgniter\\Database\\Migration;
class Pos56LabOnly extends Migration
{
    public function up()
    {
        $this->forge->addField(['id'=>['type'=>'INT','constraint'=>11,'auto_increment'=>true],'value'=>['type'=>'VARCHAR','constraint'=>80]]);
        $this->forge->addKey('id',true);
        $this->forge->createTable('pos56_lab_only');
    }
    public function down(){ $this->forge->dropTable('pos56_lab_only',true); }
}
""",encoding='utf-8')
try:
    proc=subprocess.run(['php','spark','migrate','-n','App'],capture_output=True,text=True,check=True)
    assert 'Migrations complete' in proc.stdout,'actual migration completion not confirmed'
    assert db('SELECT COUNT(*) FROM ospos_pos56_lab_only;').strip()=='0'
    after=checks()
    assert all(after.get(k)==v for k,v in before.items())
    print(f'PASS actual local synthetic additive schema migration preserved {len(before)} business tables; not native updater evidence',flush=True)
    subprocess.run([sys.executable,str(p),'after'],check=True)
finally:
    migration.unlink()
