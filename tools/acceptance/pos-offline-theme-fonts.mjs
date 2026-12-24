import assert from 'node:assert/strict';
import { offlineThemeCss, verifyOfflineThemeAssets } from '../assets/offline-theme-css.mjs';

const catalog = new Map([['Lato', '@font-face{font-family:Lato;src:url("../../theme-fonts/lato/example.woff2")}']]);
for (const remote of [
    '@import url("https://fonts.googleapis.com/css?family=Lato:400,700,400italic");',
    '@import url(https://fonts.googleapis.com/css2?family=Lato:ital,wght@0,400;0,700;1,400&display=swap);',
    "@import 'https://fonts.googleapis.com/css?family=Lato:400';",
    '@import url(//fonts.googleapis.com/css?family=Lato:400);'
]) {
    const untouched = '.btn{color:#123;background:url(../fonts/example.woff2)}';
    const actual = offlineThemeCss(remote + untouched, catalog);
    assert.equal(actual, catalog.get('Lato') + untouched);
}
assert.throws(() => offlineThemeCss('@import url(https://fonts.googleapis.com/css?family=Unexpected);', catalog), /Unknown remote font/);
assert.throws(() => offlineThemeCss('@import url(https://example.org/style.css);', catalog), /Remote CSS dependency/);
assert.throws(() => offlineThemeCss('.bad{background:url(//example.org/image.png)}', catalog), /Remote CSS dependency/);
const result = await verifyOfflineThemeAssets(process.argv[2]);
assert.ok(result.stylesheets >= 40);
assert.ok(result.fontFiles >= 100);
console.log('Offline theme font acceptance:', result);
