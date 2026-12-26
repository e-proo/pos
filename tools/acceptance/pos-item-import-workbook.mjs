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
