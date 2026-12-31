// Gulp Build Script

import gulp from 'gulp';
import rev from 'gulp-rev';
import concat from 'gulp-concat';
import cleanCSS from 'gulp-clean-css';
import uglify from 'gulp-uglify';
import inject from 'gulp-inject';
import tar from 'gulp-tar';
import zip from 'gulp-zip';

import { exec } from 'node:child_process';
import fs from 'node:fs/promises';
import { PassThrough, Readable, Transform } from 'node:stream';
import { pipeline } from 'node:stream/promises';
import { promisify } from 'node:util';
import { patchBootstrap3 } from './tools/security/bootstrap3-backports.mjs';
import { offlineThemeCss, stageThemeFonts, verifyOfflineThemeAssets } from './tools/assets/offline-theme-css.mjs';

let themeFontCatalog;

const execAsync = promisify(exec);


// -----------------------------------------------------------------------------
// Shared Constants & Helpers
// -----------------------------------------------------------------------------

/**
 * Navigation SVG icon mapping for menubar:
 * - source: Original SVG filename from 'node_modules/elegant-circles/svg/full-color/'
 * - renamed: Target filename saved in 'public/images/menubar/'
 */
const MENUBAR_ICONS = [
    { source: 'star.svg', renamed: 'attributes.svg' },
    { source: 'bookshelf.svg', renamed: 'cashups.svg' },
    { source: 'gear.svg', renamed: 'config.svg' },
    { source: 'contacts.svg', renamed: 'customers.svg' },
    { source: 'profle.svg', renamed: 'employees.svg' },
    { source: 'compose.svg', renamed: 'expenses.svg' },
    { source: 'clipboard.svg', renamed: 'expenses_categories.svg' },
    { source: 'heart.svg', renamed: 'giftcards.svg' },
    { source: 'door.svg', renamed: 'home.svg' },
    { source: 'door.svg', renamed: 'office.svg' },
    { source: 'stack.svg', renamed: 'item_kits.svg' },
    { source: 'shop.svg', renamed: 'items.svg' },
    { source: 'smartphone.svg', renamed: 'messages.svg' },
    { source: 'tools.svg', renamed: 'migrate.svg' },
    { source: 'plugin.svg', renamed: 'plugins.svg' },
    { source: 'dolly.svg', renamed: 'receivings.svg' },
    { source: 'bar-chart.svg', renamed: 'reports.svg' },
    { source: 'cart.svg', renamed: 'sales.svg' },
    { source: 'briefcase.svg', renamed: 'suppliers.svg' },
    { source: 'money.svg', renamed: 'taxes.svg' }
];

/**
 * Bootswatch 5 themes that were not present in Bootswatch 3 are excluded to maintain theme parity.
 */
const BOOTSWATCH5_EXCLUDED_THEMES = [
    'brite', 'litera', 'lux', 'materia', 'minty', 'morph',
    'pulse', 'quartz', 'sketchy', 'solar', 'vapor', 'zephyr'
];

/**
 * Standardized options helper for gulp-inject comment markers.
 * Generates options matching the pattern <!-- inject:${tag} -->.
 */
const injectOptions = (tag, { defer = false, ...options } = {}) => ({
    addRootSlash: false,
    ignorePath: '/public/',
    starttag: `<!-- inject:${tag} -->`,
    ...(defer && { transform: filepath => `<script src="${filepath}" defer></script>` }),
    ...options
});

/**
 * Emits Vinyl file objects from multiple streams sequentially.
 * Native replacement for the stream-series package using Readable.from and PassThrough buffers.
 */
const streamSeries = (...streams) => {
    const buffers = streams.map(stream => {
        const passThrough = new PassThrough({ objectMode: true, highWaterMark: 64 });
        stream.on('error', err => passThrough.destroy(err));
        return stream.pipe(passThrough);
    });

    return Readable.from((async function* () {
        for (const buffer of buffers) {
            for await (const file of buffer) {
                yield file;
            }
        }
    })(), { objectMode: true });
};



// Build output belongs only to public/resources, never to versioned PHP views.
// Use the existing injector and ordered streams so generated tags retain their
// original asset URLs, ordering, cache fingerprints and defer semantics.
const ASSET_TAG_DIR = 'public/resources/asset-tags';
const ASSET_TAG_FILES = [
    'header-debug-css', 'header-prod-css', 'header-debug-js', 'header-prod-js',
    'login-debug', 'login-prod', 'config-debug', 'config-prod', 'reports-debug', 'reports-prod'
];

async function writeAssetTags(name, groups) {
    if (!ASSET_TAG_FILES.includes(name)) throw new Error('Unknown asset tag group: ' + name);
    await fs.mkdir(ASSET_TAG_DIR, { recursive: true });
    const filename = ASSET_TAG_DIR + '/' + name + '.html';
    await fs.writeFile(filename, groups.map(([, tag]) => `<!-- inject:${tag} -->\n<!-- endinject -->\n`).join(''), 'utf8');
    return pipeline(
        gulp.src(filename),
        ...groups.map(([stream, tag, options]) => inject(stream, injectOptions(tag, options))),
        gulp.dest(ASSET_TAG_DIR)
    );
}

async function verifyAssetTags() {
    for (const name of ASSET_TAG_FILES) {
        const markup = await fs.readFile(ASSET_TAG_DIR + '/' + name + '.html', 'utf8');
        const sections = [...markup.matchAll(/<!-- inject:[^ ]+ -->\s*([\s\S]*?)\s*<!-- endinject -->/g)];
        if (!sections.length) throw new Error('Missing asset tags: ' + name);
        for (const [, body] of sections) {
            const tags = body.trim().split(/\r?\n/);
            for (const tag of tags) {
                const match = /^(?:<link rel="stylesheet" href="(resources\/[a-zA-Z0-9_./-]+\.css)">|<script src="(resources\/[a-zA-Z0-9_./-]+\.js)"(?: defer)?><\/script>)$/.exec(tag.trim());
                const resource = match && (match[1] || match[2]);
                if (!resource || resource.split('/').includes('..')) throw new Error('Invalid or missing resource tag: ' + name);
                await fs.access('public/' + resource);
            }
        }
    }
}

// =============================================================================
// Group 1: Clean & Licensing
// =============================================================================

// Remove compiled public resources directory before a fresh build
gulp.task('clean', () => {
    themeFontCatalog = undefined;
    return fs.rm('public/resources', { recursive: true, force: true });
});

// Generate dependency-only Composer and npm production/development notices.
async function writeComposerDistributionLicenses() {
    const { stdout } = await execAsync('composer licenses --format=json --no-dev --locked');
    const report = JSON.parse(stdout);
    if (!report.dependencies || typeof report.dependencies !== 'object' || Array.isArray(report.dependencies)) {
        throw new Error('Invalid Composer dependency license report');
    }
    // Composer's top-level fields describe the source project, not independent dependencies.
    // Preserve every dependency record verbatim (including its license and authors).
    await fs.writeFile('public/license/composer.LICENSES', JSON.stringify({ dependencies: report.dependencies }, null, 2) + '\n');
}

// Generate Composer and npm production/development license reports in public/license/
gulp.task('update-licenses', async function() {
    await fs.mkdir('public/license', { recursive: true });

    return Promise.all([
        writeComposerDistributionLicenses(),
        execAsync('npx license-report --only=prod --output=json --fields=name --fields=author --fields=homepage --fields=installedVersion --fields=licenseType > public/license/npm-prod.LICENSES'),
        execAsync('npx license-report --only=dev --output=json --fields=name --fields=author --fields=homepage --fields=installedVersion --fields=licenseType > public/license/npm-dev.LICENSES'),
        fs.copyFile('tools/deployment/epro-distribution-notice.txt', 'public/license/LICENSE')
    ]);
});


// =============================================================================
// Group 2: Vendor Themes & Static Asset Copies
// =============================================================================

// Transform only the copied theme CSS; leave node_modules and local fonts untouched.
const offlineThemeAssets = () => new Transform({
    objectMode: true,
    transform(file, _encoding, callback) {
        if (!file.isBuffer() || file.extname !== '.css') return callback(null, file);
        themeFontCatalog ??= stageThemeFonts();
        themeFontCatalog.then(catalog => {
            file.contents = Buffer.from(offlineThemeCss(file.contents.toString('utf8'), catalog, file.relative));
            callback(null, file);
        }).catch(callback);
    }
});

// Copy all Bootswatch 3 theme stylesheets and fonts to public/resources/bootswatch/
gulp.task('copy-bootswatch', function() {
    return pipeline(
        gulp.src([
            './node_modules/bootswatch/*/*.min.css',
            './node_modules/bootswatch/fonts/*.*'
        ], { base: './node_modules/bootswatch', encoding: false }),
        offlineThemeAssets(),
        gulp.dest('public/resources/bootswatch')
    );
});

// Copy Bootswatch 5 theme stylesheets to public/resources/bootswatch5/,
// excluding themes that were not present in Bootswatch 3
gulp.task('copy-bootswatch5', function() {
    return pipeline(
        gulp.src([
            './node_modules/bootswatch5/dist/*/*.min.css',
            `!./node_modules/bootswatch5/dist/{${BOOTSWATCH5_EXCLUDED_THEMES.join(',')}}/**`
        ], { base: './node_modules/bootswatch5/dist', encoding: false }),
        offlineThemeAssets(),
        gulp.dest('public/resources/bootswatch5')
    );
});

// Copy base Bootstrap 3 and Bootstrap 5 stylesheets
gulp.task('copy-bootstrap', function() {
    return Promise.all([
        pipeline(
            gulp.src('./node_modules/bootstrap/dist/css/bootstrap.min.css*', { encoding: false }),
            gulp.dest('public/resources/bootswatch/bootstrap')
        ),
        pipeline(
            gulp.src([
                './node_modules/bootstrap5/dist/css/bootstrap.min.css*',
                './node_modules/bootstrap5/dist/css/bootstrap.rtl.min.css*'
            ], { encoding: false }),
            gulp.dest('public/resources/bootswatch5/bootstrap')
        )
    ]);
});

// Copy and rename menubar navigation SVG icons to public/images/menubar/
gulp.task('copy-menubar', async function() {
    await fs.mkdir('public/images/menubar', { recursive: true });

    return Promise.all(
        MENUBAR_ICONS.map(({ source, renamed }) =>
            fs.copyFile(
                `./node_modules/elegant-circles/svg/full-color/${source}`,
                `public/images/menubar/${renamed}`
            )
        )
    );
});


// =============================================================================
// Group 3: Global Application Assets (rendered by app/Views/partial/header.php)
//
// JavaScript is split into synchronous core assets and deferred libraries.
// =============================================================================

// Development mode: Injects individual global stylesheets for app/Views/partial/header.php
gulp.task('debug-css', function() {
    const debugCss = gulp.src([
        './node_modules/jquery-ui-dist/jquery-ui.css',
        './node_modules/bootstrap3-dialog/dist/css/bootstrap-dialog.css',
        './node_modules/jasny-bootstrap/dist/css/jasny-bootstrap.css',
        './node_modules/bootstrap-datetime-picker/css/bootstrap-datetimepicker.css',
        './node_modules/bootstrap-daterangepicker/daterangepicker.css',
        './node_modules/bootstrap-select/dist/css/bootstrap-select.css',
        './node_modules/bootstrap-table/dist/bootstrap-table.css',
        './node_modules/bootstrap-table/dist/extensions/sticky-header/bootstrap-table-sticky-header.css',
        './node_modules/bootstrap-toggle/css/bootstrap-toggle.css',
        './public/css/bootstrap.autocomplete.css',
        './public/css/invoice.css',
        './public/css/ospos.css',
        './public/css/ospos_print.css',
        './public/css/popupbox.css',
        './public/css/receipt.css',
        './public/css/register.css',
        './public/css/reports.css'
    ]).pipe(rev()).pipe(gulp.dest('public/resources/css'));

    return writeAssetTags('header-debug-css', [
        [debugCss, 'debug:css']
    ]);
});

// Production mode: Concatenates and minifies global stylesheets into opensourcepos.min.css for app/Views/partial/header.php
gulp.task('prod-css', function() {
    const prodCss = gulp.src([
        './node_modules/jquery-ui-dist/jquery-ui.min.css',
        './node_modules/bootstrap3-dialog/dist/css/bootstrap-dialog.min.css',
        './node_modules/jasny-bootstrap/dist/css/jasny-bootstrap.min.css',
        './node_modules/bootstrap-datetime-picker/css/bootstrap-datetimepicker.min.css',
        './node_modules/bootstrap-daterangepicker/daterangepicker.css',
        './node_modules/bootstrap-select/dist/css/bootstrap-select.min.css',
        './node_modules/bootstrap-table/dist/bootstrap-table.min.css',
        './node_modules/bootstrap-table/dist/extensions/sticky-header/bootstrap-table-sticky-header.min.css',
        './node_modules/bootstrap-toggle/css/bootstrap-toggle.min.css',
        './public/css/bootstrap.autocomplete.css',
        './public/css/invoice.css',
        './public/css/ospos.css',
        './public/css/ospos_print.css',
        './public/css/popupbox.css',
        './public/css/receipt.css',
        './public/css/register.css',
        './public/css/reports.css'
    ])
        .pipe(cleanCSS())
        .pipe(concat('opensourcepos.min.css'))
        .pipe(rev())
        .pipe(gulp.dest('public/resources'));

    return writeAssetTags('header-prod-css', [
        [prodCss, 'prod:css']
    ]);
});

// Only the backported Bootstrap 3 script may enter either runtime bundle.
// The npm package is still needed for Bootstrap 3 CSS; never change node_modules.
const BOOTSTRAP3_PATCH_DIR = 'public/resources/bootstrap3-patched';
const BOOTSTRAP3_PATCHED = BOOTSTRAP3_PATCH_DIR + '/bootstrap.js';
const BOOTSTRAP3_PATCHED_MIN = BOOTSTRAP3_PATCH_DIR + '/min/bootstrap.js';

async function prepareBootstrap3Security() {
    const manifest = JSON.parse(await fs.readFile('node_modules/bootstrap/package.json', 'utf8'));
    const upstream = await fs.readFile('node_modules/bootstrap/dist/js/bootstrap.js', 'utf8');
    const source = patchBootstrap3(upstream, manifest.version);
    await fs.mkdir(BOOTSTRAP3_PATCH_DIR, { recursive: true });
    await fs.writeFile(BOOTSTRAP3_PATCHED, source, 'utf8');
    await pipeline(
        gulp.src(BOOTSTRAP3_PATCHED),
        uglify({ output: { comments: /^!/ } }),
        gulp.dest(BOOTSTRAP3_PATCH_DIR + '/min')
    );
}

// Fail closed if a packaging/build path still refers to the unpatched library.
async function verifyBootstrap3Runtime() {
    const header = (await fs.readFile(ASSET_TAG_DIR + '/header-debug-js.html', 'utf8')) +
        (await fs.readFile(ASSET_TAG_DIR + '/header-prod-js.html', 'utf8'));
    const debug = [...header.matchAll(/src="(resources\/js\/bootstrap-[a-f0-9]+\.js)"/g)];
    const prod = [...header.matchAll(/src="(resources\/opensourcepos-[a-f0-9]+\.min\.js)"/g)];
    if (debug.length !== 1 || prod.length !== 1) {
        throw new Error('Build must reference one security-patched Bootstrap debug script and production bundle.');
    }
    const manifest = JSON.parse(await fs.readFile('node_modules/bootstrap/package.json', 'utf8'));
    const upstream = await fs.readFile('node_modules/bootstrap/dist/js/bootstrap.js', 'utf8');
    const expected = patchBootstrap3(upstream, manifest.version);
    const debugScript = await fs.readFile('public/' + debug[0][1], 'utf8');
    const patchedMin = await fs.readFile(BOOTSTRAP3_PATCHED_MIN, 'utf8');
    const bundle = await fs.readFile('public/' + prod[0][1], 'utf8');
    if (debugScript !== expected || !patchedMin.includes('POS Bootstrap 3.4.1 security backports') ||
        !bundle.includes(patchedMin.trim())) {
        throw new Error('Bootstrap security backport is missing from a runtime asset. Rebuild before packaging.');
    }
}

gulp.task('verify-asset-tags', verifyAssetTags);
gulp.task('verify-bootstrap3-security', verifyBootstrap3Runtime);
gulp.task('verify-offline-theme-assets', async () => console.log(await verifyOfflineThemeAssets()));

// Development mode: Revisions and injects individual core and deferred scripts for app/Views/partial/header.php
gulp.task('debug-js', async function() {
    await prepareBootstrap3Security();
    const debugCoreJs = gulp.src([
        './node_modules/jquery/dist/jquery.js',
        './node_modules/jquery-ui-dist/jquery-ui.js',
        BOOTSTRAP3_PATCHED,
        './node_modules/bootstrap-table/dist/bootstrap-table.js',
        './node_modules/bootstrap-table/dist/extensions/mobile/bootstrap-table-mobile.js',
        './node_modules/bootstrap-table/dist/extensions/sticky-header/bootstrap-table-sticky-header.js',
        './node_modules/moment/min/moment.min.js',
        './node_modules/jquery-form/src/jquery.form.js',
        './node_modules/jquery-validation/dist/jquery.validate.js',
        './node_modules/bootstrap3-dialog/dist/js/bootstrap-dialog.js',
        './node_modules/jasny-bootstrap/dist/js/jasny-bootstrap.js',
        './node_modules/bootstrap-select/dist/js/bootstrap-select.js',
        './node_modules/bootstrap-toggle/js/bootstrap-toggle.js',
        './node_modules/bootstrap-notify/bootstrap-notify.js',
        './node_modules/bootstrap-datetime-picker/js/bootstrap-datetimepicker.js',
        './node_modules/dompurify/dist/purify.js',
        './node_modules/bootstrap-daterangepicker/daterangepicker.js',
        './public/js/imgpreview.full.jquery.js',
        './public/js/manage_tables.js',
        './public/js/nominatim.autocomplete.js',
        './public/js/plugin_data_helper.js'
    ]).pipe(rev()).pipe(gulp.dest('public/resources/js'));

    const debugDeferredJs = gulp.src([
        './node_modules/bootstrap-table/dist/extensions/export/bootstrap-table-export.js',
        './node_modules/file-saver/dist/FileSaver.js',
        './node_modules/html2canvas/dist/html2canvas.js',
        './node_modules/jspdf/dist/jspdf.umd.js',
        './node_modules/jspdf-autotable/dist/jspdf.plugin.autotable.js',
        './node_modules/xlsx/dist/xlsx.full.min.js',
        './node_modules/bidi-js/dist/bidi.min.js',
        './node_modules/tableexport.jquery.plugin/tableExport.min.js',
        './public/js/pos-export-fonts.js',
        './public/js/pos-table-export.js'
    ]).pipe(rev()).pipe(gulp.dest('public/resources/js'));

    return writeAssetTags('header-debug-js', [
        [debugCoreJs, 'debug:js'],
        [debugDeferredJs, 'debug:deferred:js', { defer: true }]
    ]);
});

// Production mode: Bundles core scripts into opensourcepos.min.js and deferred libraries into opensourcepos-deferred.min.js for app/Views/partial/header.php
gulp.task('prod-js', async function() {
    await prepareBootstrap3Security();
    const jqueryStream = gulp.src('./node_modules/jquery/dist/jquery.min.js')
        .pipe(rev())
        .pipe(gulp.dest('public/resources'));

    const preminifiedVendorJs = gulp.src([
        './node_modules/jquery-ui-dist/jquery-ui.min.js',
        BOOTSTRAP3_PATCHED_MIN,
        './node_modules/bootstrap-table/dist/bootstrap-table.min.js',
        './node_modules/bootstrap-table/dist/extensions/mobile/bootstrap-table-mobile.min.js',
        './node_modules/bootstrap-table/dist/extensions/sticky-header/bootstrap-table-sticky-header.min.js',
        './node_modules/moment/min/moment.min.js',
        './node_modules/jquery-form/dist/jquery.form.min.js',
        './node_modules/jquery-validation/dist/jquery.validate.min.js',
        './node_modules/bootstrap3-dialog/dist/js/bootstrap-dialog.min.js',
        './node_modules/jasny-bootstrap/dist/js/jasny-bootstrap.min.js',
        './node_modules/bootstrap-select/dist/js/bootstrap-select.min.js',
        './node_modules/bootstrap-toggle/js/bootstrap-toggle.min.js',
        './node_modules/bootstrap-notify/bootstrap-notify.min.js',
        './node_modules/bootstrap-datetime-picker/js/bootstrap-datetimepicker.min.js',
        './node_modules/dompurify/dist/purify.min.js'
    ]);

    const uglifiedAppJs = gulp.src([
        './node_modules/bootstrap-daterangepicker/daterangepicker.js',
        './public/js/imgpreview.full.jquery.js',
        './public/js/manage_tables.js',
        './public/js/nominatim.autocomplete.js',
        './public/js/plugin_data_helper.js'
    ]).pipe(uglify());

    const coreBundleStream = streamSeries(preminifiedVendorJs, uglifiedAppJs)
        .pipe(concat('opensourcepos.min.js'))
        .pipe(rev())
        .pipe(gulp.dest('public/resources'));

    const deferredExportStream = gulp.src([
        './node_modules/bootstrap-table/dist/extensions/export/bootstrap-table-export.min.js',
        './node_modules/file-saver/dist/FileSaver.min.js',
        './node_modules/html2canvas/dist/html2canvas.min.js',
        './node_modules/jspdf/dist/jspdf.umd.min.js',
        './node_modules/jspdf-autotable/dist/jspdf.plugin.autotable.min.js',
        './node_modules/xlsx/dist/xlsx.full.min.js',
        './node_modules/bidi-js/dist/bidi.min.js',
        './node_modules/tableexport.jquery.plugin/tableExport.min.js',
        './public/js/pos-export-fonts.js',
        './public/js/pos-table-export.js'
    ])
        .pipe(concat('opensourcepos-deferred.min.js'))
        .pipe(rev())
        .pipe(gulp.dest('public/resources'));

    return writeAssetTags('header-prod-js', [
        [streamSeries(jqueryStream, coreBundleStream), 'prod:js'],
        [deferredExportStream, 'prod:deferred:js', { defer: true }]
    ]);
});


// =============================================================================
// Group 4: Page-Scoped Assets
// =============================================================================

// Development mode: Injects individual login scripts for app/Views/login.php
gulp.task('debug-login-js', function() {
    const loginDebugJs = gulp.src([
        './public/resources/js/jquery-*.js',
        '!./public/resources/js/jquery-*.form.js',
        '!./public/resources/js/jquery-*.validate.js',
        '!./public/resources/js/jquery-ui-*.js'
    ], { read: false });

    return writeAssetTags('login-debug', [
        [loginDebugJs, 'login:debug:js']
    ]);
});

// Production mode: Injects minified login scripts for app/Views/login.php
gulp.task('prod-login-js', function() {
    const loginProdJs = gulp.src('./public/resources/jquery-*.min.js', { read: false });

    return writeAssetTags('login-prod', [
        [loginProdJs, 'login:prod:js']
    ]);
});

// Development mode: Injects individual config stylesheets and scripts for app/Views/configs/manage.php
gulp.task('debug-config', function() {
    const configDebugCss = gulp.src('./node_modules/bootstrap-tagsinput-2021/src/bootstrap-tagsinput.css')
        .pipe(rev())
        .pipe(gulp.dest('public/resources/css'));

    const configDebugJs = gulp.src([
        './node_modules/bootstrap-tagsinput-2021/dist/bootstrap-tagsinput.js',
        './node_modules/clipboard/dist/clipboard.js'
    ]).pipe(rev()).pipe(gulp.dest('public/resources/js'));

    return writeAssetTags('config-debug', [
        [configDebugCss, 'config:debug:css'],
        [configDebugJs, 'config:debug:js']
    ]);
});

// Production mode: Bundles config CSS into config.min.css and JS into config.min.js for app/Views/configs/manage.php
gulp.task('prod-config', function() {
    const configProdCss = gulp.src('./node_modules/bootstrap-tagsinput-2021/src/bootstrap-tagsinput.css')
        .pipe(cleanCSS())
        .pipe(concat('config.min.css'))
        .pipe(rev())
        .pipe(gulp.dest('public/resources'));

    const configProdJs = gulp.src([
        './node_modules/bootstrap-tagsinput-2021/dist/bootstrap-tagsinput.min.js',
        './node_modules/clipboard/dist/clipboard.min.js'
    ])
        .pipe(concat('config.min.js'))
        .pipe(rev())
        .pipe(gulp.dest('public/resources'));

    return writeAssetTags('config-prod', [
        [configProdCss, 'config:prod:css'],
        [configProdJs, 'config:prod:js']
    ]);
});

// Development mode: Injects individual graphical report stylesheets and scripts for app/Views/reports/graphical.php
gulp.task('debug-reportsgraphical', function() {
    const reportsGraphicalDebugCss = gulp.src([
        './node_modules/chartist/dist/chartist.css',
        './node_modules/chartist-plugin-tooltips/dist/chartist-plugin-tooltip.css'
    ]).pipe(rev()).pipe(gulp.dest('public/resources/css'));

    const reportsGraphicalDebugJs = gulp.src([
        './node_modules/chartist/dist/chartist.js',
        './node_modules/chartist-plugin-axistitle/dist/chartist-plugin-axistitle.js',
        './node_modules/chartist-plugin-barlabels/dist/chartist-plugin-barlabels.js',
        './node_modules/chartist-plugin-pointlabels/dist/chartist-plugin-pointlabels.js',
        './node_modules/chartist-plugin-tooltips/dist/chartist-plugin-tooltip.js',
        './public/js/hide_cost_profit.js'
    ]).pipe(rev()).pipe(gulp.dest('public/resources/js'));

    return writeAssetTags('reports-debug', [
        [reportsGraphicalDebugCss, 'reportsgraphical:debug:css'],
        [reportsGraphicalDebugJs, 'reportsgraphical:debug:js']
    ]);
});

// Production mode: Bundles graphical report CSS into reportsgraphical.min.css and JS into reportsgraphical.min.js for app/Views/reports/graphical.php
gulp.task('prod-reportsgraphical', function() {
    const reportsGraphicalProdCss = gulp.src([
        './node_modules/chartist/dist/chartist.min.css',
        './node_modules/chartist-plugin-tooltips/dist/chartist-plugin-tooltip.css'
    ])
        .pipe(cleanCSS())
        .pipe(concat('reportsgraphical.min.css'))
        .pipe(rev())
        .pipe(gulp.dest('public/resources'));

    const preminifiedChartistJs = gulp.src([
        './node_modules/chartist/dist/chartist.min.js',
        './node_modules/chartist-plugin-axistitle/dist/chartist-plugin-axistitle.min.js',
        './node_modules/chartist-plugin-barlabels/dist/chartist-plugin-barlabels.min.js',
        './node_modules/chartist-plugin-pointlabels/dist/chartist-plugin-pointlabels.min.js',
        './node_modules/chartist-plugin-tooltips/dist/chartist-plugin-tooltip.min.js'
    ]);

    const uglifiedReportsGraphicalJs = gulp.src('./public/js/hide_cost_profit.js')
        .pipe(uglify());

    const reportsGraphicalProdJs = streamSeries(preminifiedChartistJs, uglifiedReportsGraphicalJs)
        .pipe(concat('reportsgraphical.min.js'))
        .pipe(rev())
        .pipe(gulp.dest('public/resources'));

    return writeAssetTags('reports-prod', [
        [reportsGraphicalProdCss, 'reportsgraphical:prod:css'],
        [reportsGraphicalProdJs, 'reportsgraphical:prod:js']
    ]);
});


// =============================================================================
// Group 5: Master Build Pipeline & Distribution Packaging
// =============================================================================

// Master build task: cleans resources, exports licenses, copies vendor assets, and generates all debug/prod bundles
gulp.task('default',
    gulp.series(
        'clean',
        gulp.parallel(
            'update-licenses',
            'copy-bootswatch',
            'copy-bootswatch5',
            'copy-bootstrap',
            'copy-menubar',
            gulp.series(
                'debug-config',
                'prod-config'
            ),
            gulp.series(
                'debug-reportsgraphical',
                'prod-reportsgraphical'
            ),
            gulp.series(
                'debug-js',
                'prod-js',
                gulp.parallel(
                    gulp.series('debug-css', 'prod-css'),
                    gulp.series('debug-login-js', 'prod-login-js')
                )
            )
        ),
        'verify-asset-tags',
        'verify-bootstrap3-security',
        'verify-offline-theme-assets'
    ));

// Archive project sources and assets into distributable tar and zip packages in dist/
gulp.task('compress', async function() {
    await verifyAssetTags();
    await verifyBootstrap3Runtime();
    await verifyOfflineThemeAssets();
    const sources = [
        'app/**/*',
        'public/**/*',
        'vendor/**/*',
        'writable/**/*',
        'docs/**/*',
        '*.md',
        'LICENSE',
        'docker*',
        'Dockerfile',
        '.env.example',
        '**/.htaccess',
        '!node_modules/**',
        '!dist/**',
        '!.git/**'
    ];

    const distributionNotice = await fs.readFile('tools/deployment/epro-distribution-notice.txt');
    // Preserve the source checkout's historical LICENSE; substitute the product
    // notice only in distributable archives. Native packaging stages it separately.
    const distributionSources = () => gulp.src(sources, { base: '.', encoding: false })
        .pipe(new Transform({
            objectMode: true,
            transform(file, encoding, callback) {
                if (file.relative === 'LICENSE') file.contents = distributionNotice;
                callback(null, file);
            }
        }));

    await pipeline(
        distributionSources(),
        tar('opensourcepos.tar'),
        gulp.dest('dist')
    );

    await pipeline(
        distributionSources(),
        zip('opensourcepos.zip'),
        gulp.dest('dist')
    );
});
