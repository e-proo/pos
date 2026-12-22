/* Exercise the actual table export adapter's PDF creation hook for each local font. */
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const {jsPDF} = require('jspdf');
const {applyPlugin} = require('jspdf-autotable');
const bidiFactory = require('bidi-js');
applyPlugin(jsPDF);
const key = process.argv[2];
const jsDir=path.join(__dirname,'../../public/js');
let fonts, output;
const root = {posRegisterPrintFont: (name, obj) => { if (name !== key) throw Error('Wrong font'); fonts = obj; }};
vm.runInNewContext(fs.readFileSync(path.join(jsDir,'print-fonts',key+'.js'),'utf8'),{window:root});
root.posPrintFonts=fonts;
vm.runInNewContext(fs.readFileSync(path.join(jsDir,'pos-pdf-text.js'),'utf8'),{window:root});
function $() {}
$.extend = (_, target, settings) => JSON.parse(JSON.stringify(settings));
$.fn = {tableExport: function(settings) {
    const doc=new jsPDF({format:'a4',unit:'mm'});
    settings.jspdf.onDocCreated(doc);
    if(doc.getFont().fontName!=='POSPrintFont') throw Error('Selected font not registered');
    const columns=[{key:0},{key:1}], entries=[['المبلغ','الرصيد الختامي'],['-1,900.00','4,600.00'],['سالم مثال','بالكامل'],['بقالة','المالية']];
    const options={tableExport:{teCells:{}}};
    settings.jspdf.autotable.tableExport.onBeforeAutotable(null,columns,entries,options);
    doc.autoTable({body:entries,styles:{font:doc.getFont().fontName,fontSize:11}});
    output=Buffer.from(doc.output('arraybuffer'));
    return this;
}};
vm.runInNewContext(fs.readFileSync(path.join(jsDir,'pos-table-export.js'),'utf8'),{
    window:root, jQuery:$, bidi_js:bidiFactory, posExportFonts:fonts,
    getComputedStyle:()=>({direction:'rtl'})
});
$.fn.tableExport.call([{textContent:'كشف حساب العميل'}],{type:'pdf'});
if(!output) throw Error('PDF not generated');
fs.writeFileSync(process.argv[3],output);
