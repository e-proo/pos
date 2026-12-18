#!/usr/bin/env python3
"""Check shift totals of the accepted phase-2 fixture (read-only, loopback)."""
from pathlib import Path
from runpy import run_path

globals().update({k: v for k, v in run_path(str(Path(__file__).with_name('pos-phase1.py'))).items() if not k.startswith('__')})

def run_shift():
    check(urlsplit(base).scheme == "http" and urlsplit(base).hostname in {"localhost", "127.0.0.1"}
          and re.fullmatch(r"\w+", prefix) and re.fullmatch(r"(?:pos|ospos)\w*(?:test|p1|acceptance)\w*", schema)
          and db("SELECT DATABASE()")==[[schema]], "POS-6 isolated loopback and named test database")
    check(sales_count()==5, "POS-6 expected accepted fixture only")
    l=request('login')
    post('login', {'username':os.environ.get('POS_TEST_USERNAME','admin'), 'password':os.environ.get('POS_TEST_PASSWORD','pointofsale')},l)
    sold=sale_rows()[0][-1]
    collected=db('SELECT DISTINCT DATE(received_at) FROM T_customer_collection_receipts')
    check(len(collected)==1 and sold<collected[0][0], 'POS-6 invoice and receipts fall on separate dates')
    received=collected[0][0]
    report_cash=lambda day: money(re.findall(r'<div class="summary_row">([^<]+)</div>',report(day,day)['payment_summary'])[-1])
    check(report_cash(sold)==400 and report_cash(received)==600, 'POS-6 real Daily Sales: original tender 400 on day 1; net 600 on day 2')
    movements=db("""SELECT DATE(COALESCE(r.received_at,s.sale_time)),SUM(p.payment_amount),SUM(p.cash_refund)
                    FROM T_sales_payments p JOIN T_sales s USING (sale_id)
                    LEFT JOIN T_customer_collection_receipts r USING(payment_id)
                    WHERE s.sale_status=0 GROUP BY 1 ORDER BY 1""")
    check(movements==[[sold,'400.0000000000','0.0000000000'],[received,'800.0000000000','200.0000000000']]
          or [(r[0],Decimal(r[1]),Decimal(r[2])) for r in movements]==[(sold,400,0),(received,800,200)],
          'POS-6 cash movements: 400 / 0 then 800 / 200',movements)
    count1={'500':1,'200':2}   # Separately specified synthetic drawer counts.
    count2={'1000':1,'500':1}
    counted=lambda drawer:sum(Decimal(k)*v for k,v in drawer.items())
    check(500+report_cash(sold)==counted(count1)==900 and counted(count1)+report_cash(received)==counted(count2)==1500,
          'POS-6 opening cash 500, simulated counts 900 then 1500, difference zero')
    cid=db('SELECT DISTINCT customer_id FROM T_customer_receivables')
    check(len(cid)==1,'POS-6 one customer account in fixture')
    statement=json.loads(request(f'customers/statement/{int(cid[0][0])}?format=json'))
    raw=db("""SELECT SUM(d.original_due)-(SELECT SUM(amount) FROM T_customer_collection_receipts)
             -(SELECT SUM(amount) FROM T_customer_return_credits) FROM T_customer_receivables d""")
    check(Decimal(statement['outstanding'])==sum(Decimal(r['remaining']) for r in statement['invoices'])==Decimal(raw[0][0])==400,
          'POS-6 actual customer statement and independent ledger totals agree: 400')
    check(stock()=={'2000000000015':16,'2000000000022':9},'POS-6 stock reconciles (A=16, B=9)')
    print('POS-6 shift reconciliation passed',flush=True)

if __name__=='__main__':
    run_shift()
