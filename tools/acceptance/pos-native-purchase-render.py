#!/usr/bin/env python3
import json,os,re,unicodedata
from pathlib import Path
from subprocess import run
root=Path(__file__).resolve().parent
out=Path(os.environ.get('POS_PURCHASE_RENDER_OUTPUT','/tmp/pos-native-purchase-render'));out.mkdir(parents=True,exist_ok=True)
data=json.loads(run([os.environ.get('POS_PHP','php'),str(root/'pos-native-purchase-render.php')],check=True,capture_output=True).stdout)
def render(model,key):
    file=out/(key+'.pdf')
    run(['node',str(root/'pos-print-core-render.cjs'),str(file)],input=json.dumps(model).encode(),check=True)
    raw=run(['pdftotext','-layout',str(file),'-'],check=True,capture_output=True).stdout.decode()
    text=''.join(c for c in unicodedata.normalize('NFKC',raw) if unicodedata.category(c)!='Cf')
    info=run(['pdfinfo',str(file)],check=True,capture_output=True).stdout.decode()
    return text,info
for font in ('tajawal','ibm-plex','noto-sans','cairo'):
    for paper in ('a4','thermal-58','thermal-80'):
        text,info=render({**data,'printFont':font,'paper':paper},font+'-'+paper)
        assert all(word in text for word in ['سالم','مثال','0.12345678','100.1234','413.12345678','41,363.3257','SAR','YER']), (font,paper,text)
        assert not re.search(r'https?://|Herd',text,re.I)
        assert re.search(r'^Pages:\s+1$',info,re.M),(font,paper,info)
        print('PASS',font,paper,'exact 4/8 decimal precision, locked rate, Arabic and no browser chrome',flush=True)
