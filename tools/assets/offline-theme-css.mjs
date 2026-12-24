import fs from 'node:fs/promises';
import path from 'node:path';

// The seven families and faces requested by the supported Bootswatch 3/5
// themes. Fontsource supplies pinned WOFF2 files with their Unicode ranges.
const families = [
    ['Lato', 'lato', ['300', '400', '400-italic', '700']],
    ['Source Sans Pro', 'source-sans-pro', ['300', '400', '400-italic', '700']],
    ['Open Sans', 'open-sans', ['300', '300-italic', '400', '400-italic', '700', '700-italic']],
    ['Raleway', 'raleway', ['400', '700']],
    ['News Cycle', 'news-cycle', ['400', '700']],
    ['Roboto', 'roboto', ['300', '400', '500', '700']],
    ['Ubuntu', 'ubuntu', ['400', '700']]
];
const googleFontImport = /@import\s+(?:url\(\s*["']?((?:https?:)?\/\/fonts\.googleapis\.com\/[^)"']+)["']?\s*\)|["']((?:https?:)?\/\/fonts\.googleapis\.com\/[^"']+)["'])\s*;/gi;
const remoteCssReference = /(?:\burl\(\s*|@import\s+)["']?(?:https?:)?\/\//i;

// Copy only the faces used by themes, not the whole package. Include each
// font's original license; leave node_modules and print-font assets untouched.
export async function stageThemeFonts(source = 'node_modules/@fontsource', target = 'public/resources/theme-fonts') {
    const catalog = new Map();
    for (const [family, slug, faces] of families) {
        const src = path.join(source, slug);
        const dest = path.join(target, slug);
        await fs.mkdir(dest, { recursive: true });
        await fs.copyFile(path.join(src, 'LICENSE'), path.join(dest, 'LICENSE.txt'));
        const definitions = [];
        for (const face of faces) {
            let css = await fs.readFile(path.join(src, face + '.css'), 'utf8');
            // All supported desktop/mobile browsers support WOFF2.
            css = css.replace(/,\s*url\(\.\/files\/[a-z0-9_.-]+\.woff\)\s*format\(['"]woff['"]\)/gi, '');
            const refs = [...css.matchAll(/url\(\.\/files\/([a-z0-9_.-]+\.woff2)\)/gi)];
            if (!refs.length || remoteCssReference.test(css)) {
                throw new Error('Unexpected font source in ' + slug + '/' + face);
            }
            for (const [, file] of refs) {
                await fs.copyFile(path.join(src, 'files', file), path.join(dest, file));
            }
            css = css.replace(/url\(\.\/files\/([a-z0-9_.-]+\.woff2)\)/gi,
                (_, file) => 'url("../../theme-fonts/' + slug + '/' + file + '")');
            if (css.includes('./files/') || !css.includes('font-display: swap')) {
                throw new Error('Incomplete offline font conversion in ' + slug + '/' + face);
            }
            definitions.push(css);
        }
        catalog.set(family, definitions.join('\n'));
    }
    return catalog;
}

export function offlineThemeCss(css, catalog, name = 'theme CSS') {
    const local = css.replace(googleFontImport, (_, wrapped, quoted) => {
        const raw = (wrapped || quoted).trim();
        const url = new URL(raw.startsWith('//') ? 'https:' + raw : raw);
        const family = (url.searchParams.get('family') || '').split(':')[0];
        if (!catalog.has(family)) {
            throw new Error('Unknown remote font family in ' + name + ': ' + family);
        }
        return catalog.get(family);
    });
    // Fail the build if a future theme introduces a different remote
    // dependency rather than silently ship another blocking request.
    if (remoteCssReference.test(local)) {
        throw new Error('Remote CSS dependency in ' + name + '; review it before packaging POS.');
    }
    return local;
}

/** Check the actual distribution files, including both login and main themes. */
export async function verifyOfflineThemeAssets(root = 'public/resources') {
    let stylesheets = 0;
    let fonts = 0;
    const files = new Set();
    for (const directory of ['bootswatch', 'bootswatch5']) {
        const base = path.join(root, directory);
        for (const theme of await fs.readdir(base, { withFileTypes: true })) {
            if (!theme.isDirectory()) continue;
            for (const file of await fs.readdir(path.join(base, theme.name))) {
                if (!file.endsWith('.min.css')) continue;
                const css = await fs.readFile(path.join(base, theme.name, file), 'utf8');
                if (remoteCssReference.test(css)) throw new Error('Remote CSS in ' + directory + '/' + theme.name + '/' + file);
                for (const [, slug, font] of css.matchAll(/url\("\.\.\/\.\.\/theme-fonts\/([a-z-]+)\/([a-z0-9_.-]+\.woff2)"\)/gi)) {
                    const target = path.join(root, 'theme-fonts', slug, font);
                    if (!files.has(target)) {
                        const bytes = await fs.readFile(target);
                        if (bytes.subarray(0, 4).toString('ascii') !== 'wOF2') throw new Error('Invalid WOFF2: ' + target);
                        await fs.access(path.join(root, 'theme-fonts', slug, 'LICENSE.txt'));
                        files.add(target);
                    }
                    fonts++;
                }
                stylesheets++;
            }
        }
    }
    if (stylesheets < 2 || fonts === 0 || files.size === 0) {
        throw new Error('Offline theme resources are missing. Run npm run build.');
    }
    return { stylesheets, fontReferences: fonts, fontFiles: files.size };
}
