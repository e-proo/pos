/* Standalone native chart export test (no server or database). */
const fs=require('node:fs'), path=require('node:path'), vm=require('node:vm'), assert=require('node:assert/strict');
const {jsPDF}=require('jspdf'), {applyPlugin}=require('jspdf-autotable'), bidi=require('bidi-js');
applyPlugin(jsPDF);
let fonts;
const context={window:{posRegisterPrintFont:(_,value)=>fonts=value},module:{exports:{}},console};
for(const name of ['print-fonts/tajawal.js','pos-pdf-text.js','pos-print-core.js','pos-graphical-export.js']){
    vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../../public/js',name),'utf8'),context);
}
const core=context.window.posPrintCore, graph=context.module.exports;
const base={document:{version:1,paper:'a4',rtl:true,title:'تقرير المبيعات',storeName:'بقالة هلا',subtitle:'ديسمبر 2026',printFont:'tajawal',page:'صفحة',currency:'YER'},columns:['الصنف','الإجمالي'],labels:{details:'التفاصيل',summary:'الملخص',index:'الرقم',empty:'لا توجد بيانات',chart:'رسم بياني',limit:'الحد الأقصى'},summary:[['الإجمالي','250','250 ر.ي','total'],['الربح','10','10 ر.ي','profit']]};
for(const [kind,values] of [['pie',[20,30,200]],['pie',[20,-30,200]],['bar',[0,1,-5]],['hbar',Array.from({length:42},(_,i)=>i-9)],['line',Array.from({length:30},(_,i)=>i)],['pie',[]],['line',[0]]]){
    const payload={...base,kind,points:values.map((v,i)=>[i===0?'صنف سالم <script>':`صنف ${i}`,String(v),`${v} ر.ي`])};
    const model=graph.documentModel(payload,key=>key!=='profit',true);
    assert.equal(model.sections[0].rows.length,values.length);
    assert.equal(model.sections[1].values.length,1);
    assert.equal(model.graph.points.length,values.length);
    if(values.length)assert.equal(model.sections[0].rows[0][1],'صنف سالم <script>');
    const raw=graph.documentModel(payload,()=>true,false);
    assert.equal(raw.sections[1].values.length,2);
    if(values.length)assert.equal(raw.sections[0].rows[0][2],String(values[0]));
    const pdf=core.create(jsPDF,model,fonts,bidi,graph.render);
    assert.ok(pdf.getNumberOfPages()>=1);
    assert.ok(pdf.output('arraybuffer').byteLength>10000);
    if(process.argv[2] && kind==='hbar')fs.writeFileSync(process.argv[2],Buffer.from(pdf.output('arraybuffer')));
}
assert.throws(()=>graph.documentModel({...base,points:Array(5001).fill(['a','0','0'])},()=>true,true),/limit/);
console.log('PASS: 7 native graphical document cases; summary visibility, raw values, RTL, row limit');
