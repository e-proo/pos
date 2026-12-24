// No production resources, secrets or publication. Lockfile vulnerability
// audit preserves the known version-only Bootstrap alerts; new alerts fail.
import { spawnSync } from 'node:child_process';
import assert from 'node:assert/strict';
const windows = process.platform === 'win32';
function run(command, args) {
    const r = spawnSync(command, args, { encoding: 'utf8', shell: windows, maxBuffer: 16 * 1024 * 1024, timeout: 180000 });
    if (r.error || r.status === null) throw new Error('Dependency audit could not run');
    let data;
    try { data = JSON.parse(r.stdout); } catch { throw new Error('Dependency audit did not return JSON'); }
    return { status: r.status, data };
}
const php = run('composer', ['audit', '--locked', '--no-dev', '--format=json']);
assert.equal(php.status, 0, 'Composer production audit failed');
assert.equal(Object.keys(php.data.advisories ?? {}).length, 0, 'Composer production advisories require review');
assert.equal(Object.keys(php.data.abandoned ?? {}).length, 0, 'Abandoned production Composer dependencies require review');
const frontend = run('npm', ['audit', '--omit=dev', '--json']);
assert.ok([0,1].includes(frontend.status), 'npm audit could not complete');
assert.ok(frontend.data.metadata?.vulnerabilities, 'npm audit did not report vulnerabilities');
const known = new Set(['GHSA-vxmc-5x29-h64v', 'GHSA-q58r-hwc8-rm9j']);
const observed = new Set();
for (const [name, entry] of Object.entries(frontend.data.vulnerabilities ?? {})) {
    assert.ok(['bootstrap','bootstrap-select'].includes(name) && entry.severity === 'moderate', 'Unexpected frontend advisory: '+name);
    for (const via of entry.via) {
        if (typeof via === 'string') assert.equal(via, 'bootstrap', 'Unexpected inherited advisory');
        else {
            const id = via.url?.split('/').at(-1);
            assert.ok(known.has(id) && via.severity === 'moderate', 'New Bootstrap advisory requires review');
            observed.add(id);
        }
    }
}
if (frontend.status === 1) assert.ok(observed.size > 0, 'Unexpected nonzero audit status');
const patched = spawnSync('npm', ['exec', '--', 'gulp', 'verify-bootstrap3-security'], { encoding: 'utf8', shell: windows, timeout: 120000 });
assert.equal(patched.status, 0, 'Built patched Bootstrap security verification failed');
console.log(JSON.stringify({ composer_production_advisories: 0, npm_version_alerts: [...observed], built_bootstrap_backports_verified: true, release_approval_required: true }));
