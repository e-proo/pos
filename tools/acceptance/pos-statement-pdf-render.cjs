/* Render the same local PDF module used by the print dialog. Input: approved report JSON. */
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const {jsPDF} = require('jspdf');
const {applyPlugin} = require('jspdf-autotable');
const bidi = require('bidi-js');
applyPlugin(jsPDF);
const data = JSON.parse(fs.readFileSync(0, 'utf8'));
const key = data.printFont || 'tajawal';
if (!['tajawal', 'ibm-plex', 'noto-sans', 'cairo'].includes(key)) throw new Error('unsupported print font');
let fonts;
const context = {window: {posRegisterPrintFont: (name, value) => {
    if (name !== key) throw new Error('unexpected font');
    fonts = value;
}}, module: {exports: {}}, console};
for (const name of ['print-fonts/' + key + '.js', 'pos-pdf-text.js', 'pos-print-core.js', 'pos-statement-pdf.js']) {
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/js', name), 'utf8'), context);
}
const doc = context.module.exports(new jsPDF({format:'a4', orientation:data.orientation || 'portrait', unit:'mm', compress:true}), data, fonts, bidi);
fs.writeFileSync(process.argv[2], Buffer.from(doc.output('arraybuffer')));
