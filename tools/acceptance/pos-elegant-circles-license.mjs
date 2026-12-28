// The build copies the exact npm minified SVG files to renamed module assets.
// Verify both shipped assets and the included editable originals/license.
import fs from 'node:fs';
import assert from 'node:assert/strict';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = p => fs.readFileSync(path.join(root, p));
const directory = 'public/license/elegant-circles';
const notice = read(directory + '/NOTICE.md').toString();
const lock = JSON.parse(read('package-lock.json'));
assert.match(lock.packages['node_modules/elegant-circles'].resolved, /#9d28a52613671a0db8f32a888fde00654a1fdc67$/);
assert.deepEqual(read(directory + '/LICENSE'), read('node_modules/elegant-circles/LICENSE'));
const rows = notice.split('\n').filter(l => l.startsWith('| source/')).map(l => l.split('|').slice(1, 3).map(p => p.trim()));
assert.equal(rows.length, 20);
assert.equal(new Set(rows.map(row => row[0])).size, 19);
assert.equal(new Set(rows.map(row => row[1])).size, 20);
for (const [source, shipped] of rows) {
    assert.match(source, /^source\/[a-z-]+\.svg$/);
    assert.match(shipped, /^public\/images\/menubar\/[a-z_]+\.svg$/);
    assert.match(read(directory + '/' + source).toString(), /<svg\b/);
    assert.deepEqual(read(shipped), read('node_modules/elegant-circles/svg/full-color/' + path.basename(source)));
}
console.log('PASS: 20 exact distributed icon files, 19 editable sources and GPL license');
