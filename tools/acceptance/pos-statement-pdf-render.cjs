/* Render the same local PDF module used by the print dialog. Input: approved report JSON. */
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const {jsPDF} = require('jspdf');
const {applyPlugin} = require('jspdf-autotable');
const bidi = require('bidi-js');
applyPlugin(jsPDF);
const context = {window: {}, module: {exports: {}}, console};
for (const name of ['pos-export-fonts.js', 'pos-statement-pdf.js']) {
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/js', name), 'utf8'), context);
}
const data = JSON.parse(fs.readFileSync(0, 'utf8'));
const doc = context.module.exports(new jsPDF({format:'a4', unit:'mm', compress:true}), data, context.window.posExportFonts, bidi);
fs.writeFileSync(process.argv[2], Buffer.from(doc.output('arraybuffer')));
