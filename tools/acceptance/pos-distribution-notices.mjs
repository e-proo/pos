// Verify staged or extracted product notices without modifying source or payload.
// Run after staging root LICENSE and building assets, and on the extracted ZIP.
import fs from 'node:fs';
import path from 'node:path';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { execFileSync } from 'node:child_process';

const source = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const root = process.argv[2] ? path.resolve(process.argv[2]) : source;
const read = (relative) => fs.readFileSync(path.join(root, relative));
const notice = fs.readFileSync(path.join(source, 'tools/deployment/epro-distribution-notice.txt'));
assert.deepEqual(read('LICENSE'), notice, 'installed root LICENSE must be the exact neutral notice');
assert.deepEqual(read('public/license/LICENSE'), notice, 'public LICENSE must be the exact neutral notice');
assert.match(notice.toString(), /^epro POS\nSoftware distribution notice\n/);

const composer = JSON.parse(read('public/license/composer.LICENSES'));
assert.deepEqual(Object.keys(composer), ['dependencies']);
assert.ok(composer.dependencies && typeof composer.dependencies === 'object' && !Array.isArray(composer.dependencies));
assert.ok(Object.keys(composer.dependencies).length > 0 && composer.dependencies['codeigniter4/framework']);
if (root === source) {
    const completeReport = JSON.parse(execFileSync('composer', ['licenses', '--format=json', '--no-dev', '--locked'], { cwd: source, encoding: 'utf8' }));
    assert.deepEqual(composer.dependencies, completeReport.dependencies, 'each Composer dependency record must be preserved');
} else {
    assert.deepEqual(read('public/license/composer.LICENSES'), fs.readFileSync(path.join(source, 'public/license/composer.LICENSES')));
}
for (const file of ['npm-prod.LICENSES', 'npm-dev.LICENSES']) {
    const licenses = JSON.parse(read('public/license/' + file));
    assert.ok(Array.isArray(licenses) && licenses.length > 0);
    if (root !== source) assert.deepEqual(read('public/license/' + file), fs.readFileSync(path.join(source, 'public/license/' + file)));
}
const icons = 'public/license/elegant-circles';
assert.deepEqual(read(icons + '/LICENSE'), fs.readFileSync(path.join(source, icons + '/LICENSE')));
assert.deepEqual(read(icons + '/NOTICE.md'), fs.readFileSync(path.join(source, icons + '/NOTICE.md')));
for (const file of fs.readdirSync(path.join(source, icons, 'source'))) {
    assert.deepEqual(read(icons + '/source/' + file), fs.readFileSync(path.join(source, icons, 'source', file)));
}
assert.equal(fs.readdirSync(path.join(root, icons, 'source')).length, 19);
for (const slug of ['lato', 'news-cycle', 'open-sans', 'raleway', 'roboto', 'source-sans-pro', 'ubuntu']) {
    assert.ok(read('public/resources/theme-fonts/' + slug + '/LICENSE.txt').length > 0);
}
for (const slug of ['tajawal', 'ibm-plex', 'noto-sans', 'cairo']) {
    assert.ok(read('public/fonts/pos-print/' + slug + '-OFL.txt').length > 0);
}
console.log('PASS exact product distribution notices, Composer/npm dependencies, icon source/GPL, and font licenses');
