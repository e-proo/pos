/* Render the generic versioned document with the same local JavaScript as the UI. */
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('node:assert/strict');
const {jsPDF} = require('jspdf');
const {applyPlugin} = require('jspdf-autotable');
const bidi = require('bidi-js');
applyPlugin(jsPDF);
const data = JSON.parse(fs.readFileSync(0, 'utf8'));
let fonts;
const context = {window: {posRegisterPrintFont: (name, value) => { fonts = value; }}, module: {exports: {}}, console};
for (const name of ['print-fonts/' + data.printFont + '.js', 'pos-pdf-text.js', 'pos-print-core.js']) {
    vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../public/js', name), 'utf8'), context);
}
const core = context.module.exports;
const valid = core.create(jsPDF, data, fonts, bidi);
fs.writeFileSync(process.argv[2], Buffer.from(valid.output('arraybuffer')));
for (const invalid of [
    {...data, version: 2}, {...data, paper: 'unknown'}, {...data, paper: 'thermal-58', paperHeight: 999},
    {...data, sections: [{type: 'table', columns: ['x'], rows: [['x', 'y']]}]},
    {...data, sections: [{type: 'table', columns: ['x'], rows: [['x']], weights: [0]}]},
    {...data, sections: [{type: 'table', columns: ['x'], rows: [['x']], numeric: [1]}]},
    {...data, sections: [{type: 'summary', values: [['x', {html:'<b>bad</b>'}]]}]},
    {...data, sections: [{type: 'table', columns: ['x'], rows: Array.from({length:10001}, () => ['x'])}]},
]) assert.throws(() => core.create(jsPDF, invalid, fonts, bidi));
