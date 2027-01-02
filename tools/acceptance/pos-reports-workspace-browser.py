from playwright.sync_api import sync_playwright,expect
from urllib.parse import urlsplit
import os, re, zipfile, json
assert os.environ.get('POS_REPORTS_TEST_LAB') == 'disposable', 'Only run against a disposable seeded local POS lab'
base=os.environ.get('POS_URL','http://127.0.0.1:8227').rstrip('/')
out=os.environ.get('POS_REPORTS_WORKSPACE_OUTPUT','/tmp/pos-reports-actual')
os.makedirs(out,exist_ok=True)
with sync_playwright() as p:
 b=p.chromium.launch(executable_path=os.environ.get('POS_CHROMIUM_EXECUTABLE'),args=['--no-sandbox','--no-zygote','--disable-dev-shm-usage','--disable-background-networking'])
 page=b.new_page(viewport={'width':1440,'height':940},accept_downloads=True)
 errors=[]; outside=[]
 page.on('pageerror',lambda e: errors.append(str(e)))
 page.on('request',lambda r: outside.append(r.url) if not r.url.startswith((base,'data:','blob:')) else None)
 page.goto(base+'/login');page.fill('#input-username',os.environ['POS_TEST_USERNAME']);page.fill('[name=password]',os.environ['POS_TEST_PASSWORD']);page.click('#submit-button');page.wait_for_url('**/home')
 def goto(path):
  before=len(errors)
  r=page.goto(path if path.startswith('http') else base+path);expect(page.locator('#reportWorkspace')).to_be_visible()
  page.wait_for_timeout(120)
  assert r.status==200,(path,r.status)
  assert len(errors)==before,(path,errors[before:])
  assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'),(path,page.evaluate('document.documentElement.scrollWidth'))
 def shot(name): page.screenshot(path=f'{out}/{name}.png')
 goto('/reports');shot('overview')
 links=page.locator('.rw-nav-link').all()
 groupUrls=[l.get_attribute('href') for l in links if 'group=' in (l.get_attribute('href') or '')]
 assert len(groupUrls)==5
 reportLinks={}
 for g in groupUrls:
  goto(g)
  cards=page.locator('.rw-report-card').all()
  for card in cards:
   url=card.get_attribute('href'); parts=urlsplit(url).path.strip('/').split('/')
   if parts[0]=='purchase-supplier-reports':
    supplierReport=url
    continue
   key=parts[1];reportLinks[key]=url
  if 'group=sales' in g: shot('directory')
 assert len(reportLinks)==20,reportLinks.keys()
 assert 'supplierReport' in locals()
 response=page.goto(supplierReport); assert response.ok
 expect(page.locator('#recv-report-title')).to_be_visible()
 assert page.evaluate('document.documentElement.scrollWidth <= innerWidth')
 print('PASS all five groups and 20 report entrances',flush=True)
 count=0
 snapshots={}
 for key,url in reportLinks.items():
  goto(url)
  if key.startswith('specific_'):
   if page.locator('#rw-entity').count():
    opts=page.locator('#rw-entity option').evaluate_all('(els)=>els.filter(e=>e.value).map(e=>e.value)')
    assert opts,key
    page.select_option('#rw-entity',opts[0])
   page.locator('.rw-primary').click();page.wait_for_load_state('networkidle')
   expect(page.locator('.rw-result')).to_be_visible()
  expect(page.locator('.rw-result')).to_be_visible()
  expect(page.locator('#table')).to_be_visible()
  assert page.evaluate('document.documentElement.scrollWidth <= innerWidth'),key
  assert not errors,(key,errors)
  snapshots[page.url]=page.locator('#financial-tabular-model').text_content()
  count+=1; print('PASS table',key,flush=True)
  if key in ('summary_sales','detailed_sales','inventory_summary','specific_customers','detailed_item_sales'):shot(key)
  if page.locator('[data-rw-mode=chart]').count():
   previous=page.locator('#rw-start').input_value()
   page.locator('[data-rw-mode=chart]').click();page.wait_for_load_state('networkidle')
   expect(page.locator('.rw-chart-grid')).to_be_visible()
   assert page.locator('#rw-start').input_value()==previous,key
   assert not errors,(key,errors)
   snapshots[page.url]=page.locator('#graphical-export-model').text_content()
   count+=1;print('PASS chart',key,flush=True)
   if key=='summary_sales':shot('chart')
 assert count==31,count
 with open(out+'/snapshots.json','w') as f: json.dump(snapshots,f,ensure_ascii=False)
 goto(reportLinks['summary_payments'])
 page.select_option('#rw-sale','sales')
 page.locator('.rw-primary').click();page.wait_for_load_state('networkidle')
 assert page.locator('#rw-sale').input_value()=='sales'
 page.locator('[data-rw-mode=chart]').click();page.wait_for_load_state('networkidle')
 assert page.locator('#rw-sale').input_value()=='sales'
 page.locator('[data-rw-mode=table]').click();page.wait_for_load_state('networkidle')
 assert page.locator('#rw-sale').input_value()=='sales'
 print('PASS payment scope retained between both modes',flush=True)
 goto(reportLinks['summary_sales'])
 page.locator('.rw-periods [data-start]').first.click()
 page.locator('.rw-primary').click();page.wait_for_load_state('networkidle')
 assert '/complete/all' in page.url
 from datetime import date, timedelta
 page.locator('#rw-start').fill(date.today().isoformat());page.locator('#rw-end').fill((date.today()-timedelta(days=1)).isoformat())
 page.locator('.rw-primary').click()
 assert not page.locator('#rw-end').evaluate('(el)=>el.validity.valid')
 goto(reportLinks['summary_sales'])
 expect(page.locator('#toggleCostProfitButton')).to_be_visible()
 page.locator('#toggleCostProfitButton').click()
 assert page.locator('[data-rw-summary=cost]').is_hidden()
 page.locator('#toggleCostProfitButton').click()
 assert page.locator('[data-rw-summary=cost]').is_visible()
 expect(page.locator('.fixed-table-toolbar .search input')).to_be_visible()
 page.locator('.fixed-table-toolbar .search input').press_sequentially('no-such-report-row')
 expect(page.locator('#table tbody .no-records-found')).to_be_visible(timeout=5000)
 page.locator('.fixed-table-toolbar .search input').press('Control+a')
 page.locator('.fixed-table-toolbar .search input').press('Backspace')
 expect(page.locator('#table tbody .no-records-found')).to_have_count(0,timeout=5000)
 with page.expect_download(timeout=20000) as d:
  page.locator('.rw-top-actions .rw-excel').click()
 download=d.value; download.save_as(out+'/summary.xlsx')
 assert zipfile.is_zipfile(out+'/summary.xlsx')
 print('PASS actual XLSX export',flush=True)
 if page.locator('#financial-tabular-print-dialog').is_visible(): page.locator('#financial-tabular-print-close').click()
 page.locator('#financial-tabular-print-launch').click()
 expect(page.locator('#financial-tabular-print-dialog')).to_be_visible()
 shot('print-dialog')
 page.locator('#financial-tabular-print-generate').click()
 expect(page.locator('#financial-tabular-print-download')).to_be_visible(timeout=30000)
 with page.expect_download(timeout=15000) as pdf:
  page.locator('#financial-tabular-print-download').click()
 pdf.value.save_as(out+'/summary.pdf')
 assert open(out+'/summary.pdf','rb').read(5)==b'%PDF-'
 page.locator('#financial-tabular-print-close').click()
 print('PASS actual PDF generated and downloaded',flush=True)
 goto(reportLinks['detailed_sales'])
 assert page.locator('#table tbody tr[data-index]').count()>0
 page.locator('#table tbody tr[data-index] .detail-icon').first.click()
 expect(page.locator('#rw-detail-dialog')).to_be_visible()
 expect(page.locator('#rw-detail-content table:visible').first).to_be_visible()
 shot('detail-expanded')
 page.locator('#rw-detail-done').click()
 print('PASS actual expanded transaction details',flush=True)
 for width in [320,390,768,1267,1440]:
  page.set_viewport_size({'width':width,'height':900 if width>768 else 844})
  goto('/reports');assert page.evaluate('document.documentElement.scrollWidth<=innerWidth')
  if width==390:
   shot('mobile-overview');page.locator('#rw-menu').click();expect(page.locator('#rw-sidebar')).to_be_visible();shot('mobile-nav');page.keyboard.press('Escape')
  goto(reportLinks['summary_sales']);assert page.evaluate('document.documentElement.scrollWidth<=innerWidth')
  if width<=640:
   assert page.locator('#table').evaluate('(el)=>$(el).bootstrapTable("getOptions").cardView')
   if width==390:
    shot('mobile-report')
    page.locator('.fixed-table-body').scroll_into_view_if_needed();shot('mobile-table')
    goto(reportLinks['detailed_sales'])
    page.locator('#table tbody tr[data-index]').first.click()
    expect(page.locator('#rw-detail-dialog')).to_be_visible()
    shot('mobile-detail');page.locator('#rw-detail-done').click()
  print('PASS width',width,flush=True)
 assert not errors,errors
 assert not outside,outside
 print('PASS 31 actual modes, filters, cards, exports, detail, offline local assets',flush=True)
 b.close()
