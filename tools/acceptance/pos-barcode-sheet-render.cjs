/* Standalone acceptance: production renderer, locally installed Arabic font, vector labels. */
const fs = require('fs'), path = require('path'), vm = require('vm'), assert = require('node:assert/strict');
const {jsPDF} = require('jspdf'), bidi = require('bidi-js');
let fonts;
const context = {window:{posRegisterPrintFont:(_name,value)=>{fonts=value;}},module:{exports:{}},console};
for(const name of ['print-fonts/tajawal.js','pos-pdf-text.js','pos-print-core.js','pos-barcode-sheet.js']){
    vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../../public/js',name),'utf8'),context);
}
const core = context.window.posPrintCore, render = context.module.exports;
const sheet = JSON.parse(fs.readFileSync(0,'utf8'));
const label = sheet.labels[0];
const data={version:1,sections:[],title:'ملصقات الباركود',storeName:'بقالة هلا',rtl:true,printFont:'tajawal',paper:'a4',receiptStyle:true,
    sheet:{...sheet,labels:Array.from({length:40},()=>label)}};
const build = model=>core.create(jsPDF,model,fonts,bidi,render);
const doc=build(data);
assert.ok(doc.getNumberOfPages()>1);
assert.ok(Math.abs(doc.internal.pageSize.getWidth()-210)<.1);
assert.throws(()=>build({...data,incompleteSelection:true}));
assert.throws(()=>build({...data,sheet:{...data.sheet,columns:20}}));
assert.throws(()=>build({...data,sheet:{...data.sheet,widthPx:3}}));
assert.throws(()=>build({...data,sheet:{...data.sheet,errors:['invalid']}}));
fs.writeFileSync(process.argv[2],Buffer.from(doc.output('arraybuffer')));
console.log('Barcode sheet: multipage A4, physical geometry, invalid or incomplete selection rejection passed');
