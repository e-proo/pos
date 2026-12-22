/* Exact PDF line-sequence regression, in addition to the real report PDFs.
 * Both the words with alef-before-lam and the correct lam-alef ligatures matter.
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const {jsPDF} = require('jspdf');
const bidi = require('bidi-js')();
const js = path.join(__dirname, '../../public/js');
const out = process.argv[2];
fs.mkdirSync(out, {recursive: true});
const words = [
    ['سالم مثال', 'ﻝﺎﺜﻣ ﻢﻟﺎﺳ'],
    ['سلام', 'ﻡﻼﺳ'],
    ['بالكامل', 'ﻞﻣﺎﻜﻟﺎﺑ'],
    ['بقالة', 'ﺔﻟﺎﻘﺑ'],
    ['المالية', 'ﺔﻴﻟﺎﻤﻟﺍ'],
    ['آجل بالكامل · POS 8', 'POS 8 · ﻞﻣﺎﻜﻟﺎﺑ ﻞﺟﺁ'],
    ['من تاريخ 2026-12-01 إلى تاريخ 2026-12-23 (YER)', '(YER) 2026-12-23 ﺦﻳﺭﺎﺗ ﻰﻟﺇ 2026-12-01 ﺦﻳﺭﺎﺗ ﻦﻣ'],
    ['دفعة -1,900.00 YER', '-1,900.00 YER ﺔﻌﻓﺩ'],
    ['دفعة -١٬٩٠٠٫٠٠', '-١٬٩٠٠٫٠٠ ﺔﻌﻓﺩ'],
    ['سند #123', '#123 ﺪﻨﺳ'],
    ['صنف A-5 / 10', 'A-5 / 10 ﻒﻨﺻ'],
    ['تاريخ 2026-12-23 01:02:11', '2026-12-23 01:02:11 ﺦﻳﺭﺎﺗ'],
    ['-1,900.00', '-1,900.00']
];
let total=0;
const check=(actual,expected,label)=>{assert.deepEqual(actual,expected,label);total++;console.log('PASS '+label);};
for (const key of ['tajawal','ibm-plex','noto-sans','cairo']) {
    let fonts;
    const ctx={window:{posRegisterPrintFont:(name,value)=>{assert.equal(name,key);fonts=value;}}};
    for (const file of ['print-fonts/'+key+'.js','pos-pdf-text.js']) {
        vm.runInNewContext(fs.readFileSync(path.join(js,file),'utf8'),ctx);
    }
    const doc=new jsPDF({format:'a4',unit:'mm',compress:true});
    for (const [style,content] of Object.entries(fonts)) {
        const file=key+'-'+style+'.ttf';
        doc.addFileToVFS(file,content);
        doc.addFont(file,'POSArabicTest',style);
    }
    doc.setFont('POSArabicTest','normal');
    doc.setFontSize(13);
    const hasAutomatic=d=>Object.values(d.internal.events.getTopics().preProcessText || {}).some(v=>v[0]===d.processArabic);
    check(hasAutomatic(doc),true,key+' stock jsPDF parser exists');
    let untouched=0;
    doc.internal.events.subscribe('preProcessText',()=>untouched++);
    ctx.window.posInstallPdfText(doc,bidi,true);
    // A second install must not duplicate or unsubscribe any other listeners.
    ctx.window.posInstallPdfText(doc,bidi,true);
    check(hasAutomatic(doc),false,key+' automatic second parser removed on current document only');
    check(hasAutomatic(new jsPDF()),true,key+' independent jsPDF instance unchanged');
    let received, measured;
    doc.internal.events.subscribe('preProcessText',payload=>{
        received=Array.from(Array.isArray(payload.text)?payload.text:[payload.text],value=>Array.isArray(value)?value[0]:value);
        for(const visual of received) {
            const font=doc.internal.getFont(), size=doc.internal.getFontSize();
            measured=doc.getStringUnitWidth(visual,{font,fontSize:size,charSpace:0});
            assert.equal(measured,font.metadata.widthOfString(visual,size,0)/size,'measure the exact printed glyph sequence');
        }
        assert.equal(payload.options.isInputVisual,true);
        assert.equal(payload.options.isOutputVisual,true);
    });
    let y=17;
    for (const [logical,visual] of words) {
        doc.text(logical,195,y,{align:'right'});
        check(received,[visual],key+' '+logical);
        y+=11;
    }
    check(untouched,words.length,key+' unrelated preprocessors preserved');
    doc.text(['سالم','بالكامل'],195,y,{align:'right'});
    check(received,['ﻢﻟﺎﺳ','ﻞﻣﺎﻜﻟﺎﺑ'],key+' multiline rows remain distinct');
    doc.addPage();
    const logical='سالم مثال بالكامل بقالة المالية';
    const lines=doc.splitTextToSize(logical,30);
    assert.ok(lines.length>1);
    doc.text(logical,195,15,{align:'right',maxWidth:30});
    check(received.length,lines.length,key+' lines wrapped in logical order before visual processing');
    check(received.every(line=>!line.includes('\u2066')&&!line.includes('\u2069')),true,key+' bidi controls not emitted as glyphs');
    fs.writeFileSync(path.join(out,key+'.pdf'),Buffer.from(doc.output('arraybuffer')));
}
console.log('Arabic text checks: '+total);
