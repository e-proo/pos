import assert from 'node:assert/strict';
import test from 'node:test';
import * as XLSX from 'xlsx';
import '../../public/js/pos-item-import.js';

const labels = {'Id':'معرف الصنف','Barcode':'الباركود','Item Name':'اسم الصنف','Category':'التصنيف','Unit Price':'سعر البيع','location_مخزن':'الكمية في: مخزن','attribute_اللون':'خاصية: اللون'};
const make = () => posItemImport.template(XLSX, labels);
const bytes = (book) => XLSX.write(book, {type:'array', bookType:'xlsx', compression:true, cellStyles:true});
const fill = (book) => {
    const sheet = book.Sheets[book.SheetNames[0]];
    sheet.B2 = {t:'s',v:'000123456789012345678'};
    sheet.C2 = {t:'s',v:'حليب، كامل "طازج"'};
    sheet.D2 = {t:'s',v:'ألبان'};
    sheet.E2 = {t:'n',v:300};
    sheet.F2 = {t:'n',v:5};
    return sheet;
};

test('Arabic template contains exact schema, RTL and text barcode format', () => {
    const loaded = XLSX.read(bytes(make()), {type:'array', cellNF:true, cellStyles:true});
    const sheet = loaded.Sheets[loaded.SheetNames[0]];
    assert.deepEqual(XLSX.utils.sheet_to_json(sheet,{header:1})[0],Object.values(labels));
    assert.equal(loaded.Workbook.Views[0].RTL,true);
    assert.equal(sheet.B2.z,'@');
    assert.throws(()=>posItemImport.workbookCsv(XLSX,bytes(make()),labels),/format/);
});
test('round trip preserves zero prefixes, quotes, numeric quantity and skipped row numbering', () => {
    const book=make(), sheet=fill(book);
    sheet.C4={t:'s',v:'صنف ثان'};
    const csv=posItemImport.workbookCsv(XLSX,bytes(book),labels);
    assert.match(csv,/000123456789012345678/);
    assert.match(csv,/حليب، كامل ""طازج""/);
    assert.match(csv,/"300","5"/);
    assert.match(csv,/\r\n\r\n""/);
    assert.equal(csv.split('\r\n').length,5);
});
test('rejects wrong or duplicate header, formula, numeric barcode and oversized range', () => {
    let b=make(),s=fill(b);
    s.A1={t:'s',v:'الباركود'};
    assert.throws(()=>posItemImport.workbookCsv(XLSX,bytes(b),labels),/headers/);
    b=make();s=fill(b);s.E2={t:'n',v:300,f:'1+299'};
    assert.throws(()=>posItemImport.workbookCsv(XLSX,bytes(b),labels),/cells/);
    b=make();s=fill(b);s.B2={t:'n',v:123};
    assert.throws(()=>posItemImport.workbookCsv(XLSX,bytes(b),labels),/barcode/);
    b=make();s=fill(b);s['!ref']='A1:G20002';
    assert.throws(()=>posItemImport.workbookCsv(XLSX,bytes(b),labels),/size/);
    assert.throws(()=>posItemImport.workbookCsv(XLSX,new Uint8Array([1,2,3,4]).buffer,labels),/format/);
});

const allLabels = {
    ...labels,
    'Cost Price': 'سعر التكلفة',
    'Supplier ID': 'معرف المورد',
    'Tax 1 Name': 'اسم الضريبة الأولى',
    'Tax 1 Percent': 'نسبة الضريبة الأولى',
    'HSN': 'رمز HSN',
    'location_فرع': 'الكمية في: فرع'
};
const shortColumns = ['Item Name','Category','Cost Price','Unit Price','location_مخزن','location_فرع','Barcode'];
const short = () => posItemImport.template(XLSX, allLabels, 'short');
const shortRow = (book, row = 1, barcode = '') => {
    const sheet = book.Sheets[book.SheetNames[0]];
    const values = ['حليب','ألبان','٢٠٠٫٥٠',300,5,'',barcode];
    values.forEach((v,c) => {
        sheet[XLSX.utils.encode_cell({r:row,c})] = {t:typeof v==='number'?'n':'s',v};
    });
    return sheet;
};
const csvCells = csv => XLSX.utils.sheet_to_json(XLSX.read(csv.replace(/^\uFEFF/,''),{type:'string',raw:true}).Sheets.Sheet1, {header:1,raw:true,defval:''});

test('short workbook only contains approved columns and expands to canonical new-item schema', () => {
    const book = short();
    const loaded = XLSX.read(bytes(book), {type:'array',cellNF:true,cellStyles:true});
    const sheet = loaded.Sheets[loaded.SheetNames[0]];
    assert.deepEqual(XLSX.utils.sheet_to_json(sheet,{header:1})[0],shortColumns.map(k=>allLabels[k]));
    assert.equal(sheet.G2.z,'@');
    assert.equal(loaded.Workbook.Views[0].RTL,true);
    shortRow(book,1);
    shortRow(book,2,'000123');
    const [headers,...rows] = csvCells(posItemImport.workbookCsv(XLSX,bytes(book),allLabels));
    assert.deepEqual(headers,Object.keys(allLabels));
    const first=Object.fromEntries(headers.map((h,i)=>[h,rows[0][i]]));
    assert.deepEqual({Id:first.Id,Barcode:first.Barcode,Cost:first['Cost Price'],Qty:first['location_مخزن'],Other:first['location_فرع'],
        Supplier:first['Supplier ID'],Tax:first['Tax 1 Name'],Attribute:first['attribute_اللون'],HSN:first.HSN},
        {Id:'',Barcode:'',Cost:'200.50',Qty:'5',Other:'',Supplier:'',Tax:'',Attribute:'',HSN:''});
    assert.equal(rows[1][headers.indexOf('Barcode')],'000123');
});
test('short workbook rejects accidental ID column, malformed quantities, missing cost and repeated barcode with row number', () => {
    let b=short(),s=shortRow(b);
    s.H1={t:'s',v:allLabels.Id};s['!ref']='A1:H501';
    assert.throws(()=>posItemImport.workbookCsv(XLSX,bytes(b),allLabels),/headers/);
    b=short();s=shortRow(b);s.C2={t:'s',v:''};
    assert.throws(()=>posItemImport.workbookCsv(XLSX,bytes(b),allLabels),e=>e.message==='required'&&e.row===2);
    b=short();s=shortRow(b);s.E2={t:'s',v:'-1'};
    assert.throws(()=>posItemImport.workbookCsv(XLSX,bytes(b),allLabels),e=>e.message==='number'&&e.row===2);
    b=short();shortRow(b,1,'000123');shortRow(b,3,'000123');
    assert.throws(()=>posItemImport.workbookCsv(XLSX,bytes(b),allLabels),e=>e.message==='duplicate'&&e.row===4);
    b=short();shortRow(b,1,'');shortRow(b,2,'');
    assert.doesNotThrow(()=>posItemImport.workbookCsv(XLSX,bytes(b),allLabels));
});

test('short workbook accepts omitted category and retains entered categories', () => {
    const book = short();
    const sheet = shortRow(book, 1);
    delete sheet.B2;
    shortRow(book, 2);
    const [headers, ...rows] = csvCells(posItemImport.workbookCsv(XLSX, bytes(book), allLabels));
    assert.equal(rows[0][headers.indexOf('Category')], '');
    assert.equal(rows[1][headers.indexOf('Category')], 'ألبان');
});

const extendedLabels={...allLabels,'Cost SAR':'تكلفة سعودي','Cost USD':'تكلفة دولار','Base Unit':'وحدة الأساس','Purchase Unit':'وحدة الشراء'};
for(let i=1;i<=12;i++)for(const field of ['Name','Factor','Price','Barcode'])extendedLabels['Unit '+i+' '+field]='وحدة '+i+' '+field;
function fillCustom(book, fields, values, row=1){
    const sheet=book.Sheets[book.SheetNames[0]];
    fields.forEach((key,index)=>{if(Object.hasOwn(values,key))sheet[XLSX.utils.encode_cell({r:row,c:index})]={t:typeof values[key]==='number'?'n':'s',v:values[key]}});
    const range=XLSX.utils.decode_range(sheet['!ref']);range.e.r=Math.max(range.e.r,row);sheet['!ref']=XLSX.utils.encode_range(range);
    return sheet;
}

test('custom Excel selects exactly the fields, supports multiple units, preserves both barcodes',()=>{
    const cols=['Item Name','Cost SAR','Unit Price','Barcode','Base Unit','Unit 1 Name','Unit 1 Factor','Unit 1 Barcode','Unit 2 Name','Unit 2 Factor','Unit 2 Price','Unit 2 Barcode','HSN'];
    const b=posItemImport.template(XLSX,extendedLabels,'custom',cols);
    const loaded=XLSX.read(bytes(b),{type:'array',cellNF:true,cellStyles:true});
    const sh=loaded.Sheets[loaded.SheetNames[0]];
    assert.deepEqual(XLSX.utils.sheet_to_json(sh,{header:1})[0],cols.map(k=>extendedLabels[k]));
    for(const value of ['Barcode','Unit 1 Barcode','Unit 2 Barcode'])assert.equal(sh[XLSX.utils.encode_cell({r:1,c:cols.indexOf(value)})].z,'@');
    fillCustom(b,cols,{'Item Name':'ماء','Cost SAR':'٢','Unit Price':'100','Barcode':'0001','Base Unit':'حبة','Unit 1 Name':'باكيت','Unit 1 Factor':'10','Unit 1 Barcode':'0002','Unit 2 Name':'كرتون','Unit 2 Factor':'100','Unit 2 Price':'9500','Unit 2 Barcode':'0003','HSN':'0102'});
    const imported=posItemImport.workbookImport(XLSX,bytes(b),extendedLabels);
    assert.equal(imported.schema,'extended-v1');
    const [headers,...rows]=csvCells(imported.csv);
    assert.deepEqual(headers,cols);
    assert.equal(rows[0][headers.indexOf('Cost SAR')],'2');
    assert.equal(rows[0][headers.indexOf('Unit 2 Barcode')],'0003');
    assert.equal(rows[0][headers.indexOf('HSN')],'0102');
});
test('new short and full include units; legacy templates remain importable',()=>{
    const short=posItemImport.template(XLSX,extendedLabels,'short');
    const full=posItemImport.template(XLSX,extendedLabels,'full');
    assert.ok(posItemImport.shortKeys(extendedLabels).includes('Unit 1 Barcode'));
    assert.ok(posItemImport.shortKeys(extendedLabels).includes('Cost SAR'));
    assert.ok(!posItemImport.shortKeys(extendedLabels).includes('Unit 2 Barcode'));
    assert.ok(XLSX.utils.sheet_to_json(full.Sheets[full.SheetNames[0]],{header:1})[0].includes(extendedLabels['Unit 12 Barcode']));
    const old=posItemImport.template(XLSX,allLabels,'short');shortRow(old,1,'00001');
    assert.equal(posItemImport.workbookImport(XLSX,bytes(old),extendedLabels).schema,'');
    fillCustom(short,posItemImport.shortKeys(extendedLabels),{'Item Name':'ماء','Cost SAR':'2','Unit Price':'100','Unit 1 Name':'كرتون','Unit 1 Factor':'10'});
    assert.equal(posItemImport.workbookImport(XLSX,bytes(short),extendedLabels).schema,'extended-v1');
});
test('custom updates accept ID-only identity, rejects unknown fields and bad unit combinations',()=>{
    const cols=['Id','Unit Price'];
    const b=posItemImport.template(XLSX,extendedLabels,'custom',cols);
    fillCustom(b,cols,{'Id':'10','Unit Price':'250'});
    assert.equal(posItemImport.workbookImport(XLSX,bytes(b),extendedLabels).schema,'extended-v1');
    assert.throws(()=>posItemImport.template(XLSX,extendedLabels,'custom',['Item Name','Unknown']),/headers/);
    assert.throws(()=>posItemImport.template(XLSX,extendedLabels,'custom',['Item Name','Unit 1 Barcode']),/headers/);
    const packcols=['Item Name','Cost Price','Unit Price','Barcode','Unit 1 Name','Unit 1 Factor','Unit 1 Barcode'];
    let pack=posItemImport.template(XLSX,extendedLabels,'custom',packcols);
    fillCustom(pack,packcols,{'Item Name':'A','Cost Price':'10','Unit Price':'20','Barcode':'0001','Unit 1 Name':'Carton','Unit 1 Factor':'10','Unit 1 Barcode':'0001'});
    assert.throws(()=>posItemImport.workbookImport(XLSX,bytes(pack),extendedLabels),/duplicate/);
    pack=posItemImport.template(XLSX,extendedLabels,'custom',packcols);
    fillCustom(pack,packcols,{'Item Name':'A','Cost Price':'10','Unit Price':'20','Unit 1 Name':'Carton'});
    assert.throws(()=>posItemImport.workbookImport(XLSX,bytes(pack),extendedLabels),/unit_fields/);
});

test('review collects all local row errors and preserves original line positions for server conflicts', () => {
    const b=short();
    const s=shortRow(b,1,'000123');
    s.C2={t:'s',v:''};
    shortRow(b,2,'000456');
    s.G3={t:'n',v:456};
    shortRow(b,4,'000777');
    shortRow(b,5,'000777');
    const r=posItemImport.reviewWorkbook(XLSX,bytes(b),allLabels);
    assert.equal(r.total,4);
    assert.equal(r.valid,2);
    assert.deepEqual(r.issues.map(i=>[i.row,i.key,i.field]),[[2,'required','Cost Price'],[3,'barcode','Barcode']]);
    assert.equal(r.csv.split('\r\n')[4].includes('000777'),true);
    assert.equal(r.csv.split('\r\n')[5].includes('000777'),true);
});
