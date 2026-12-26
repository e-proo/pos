# POS-56 — private owner Beta pilot (non-commercial)

## Evidence and reason for a separate trust identity

The owner completed actual Windows graphical installation on port 8092,
verified signed manager 1 → 2 and app 1 → 2, open-shift blocking, existing
data preservation, manual encrypted backup, and independent restore of
4,842 files, 82 non-session tables and 4 triggers. The temporary candidate
was removed and active data/services remained unchanged. No cashier was
installed or commercial publication approved. The exact owner-side rehearsal
is archived at `tools/acceptance/windows/Test-POSFieldRestore.ps1` (SHA-256
`ab768f2138a6984af3a6308b4fca6202b20002f30ef7aa9892754dd811f845f9`);
its deliberately exact lab identity must not be used against production.

That installation uses a disposable root made in CI memory. Its private keys
were never retained, so **do not sign a different package under that root,
replace the trust descriptor, reset high-water or change the Windows clock**.
Even a visually improved manager needs new approved and signed bytes.
The improved manager source is `8fe73cbac4a96659eed6fdbeb126c7818a602b23`,
focused WinForms preview passed; complete candidate native acceptance is
required before its handoff.

## One-time pilot trust setup

1. Reuse the owner's downloaded, checksum-verified graphical installer and
   old independently verified manager archive as the *prior*, not current
   improved bytes. A new isolated pilot installation is necessary for the
   new root, since established trust cannot be reset. No repeat download of
   PHP/Apache/MariaDB is required if the original installer is retained.
   Confirm its destination and free disk/ports. Do not delete or overwrite
   POSFieldLocal (or Herd/Wamp). Once the pilot has independently passed,
   retire any old lab only through an explicit reviewed removal preview;
   commercial customers are not involved.
2. On the developer's trusted Windows workstation, not a cashier, choose
   protected local/offline media with adequate access controls. Use the
   existing `New-PosPublisherKey.ps1` to create three **distinct new**
   encrypted RSA key directories, one for each role root/catalog/package.
   Record their public fingerprints and verify the encrypted private-key
   recovery on a separate protected copy. Later reviewer and owner approval
   keys must also differ from all signing keys and one another. Do not put
   private keys or passphrases in GitHub, the gateway, chat, POS installs,
   plaintext ZIPs, or recovery evidence. No production root is generated.
3. Prepare canonical **unsigned** Beta root metadata using only the public
   files, e.g.:
   ```powershell
   node tools/acceptance/provider-staging/owner-beta-root.mjs ROOT_PUBLIC CATALOG_PUBLIC PACKAGE_PUBLIC NEW_ROOT_PAYLOAD --confirm-private-beta-trial
   ```
   Replace placeholders with the three public PEM paths and a new output
   under a public-output directory. The tool rejects private/weak/duplicate
   keys, extra PEM material and overwrite. Root version 1, Beta domain,
   separate role key IDs, 180-day lifetime. The unsigned payload is **not**
   a trusted root. The owner uses the existing `pos-update-trust.php sign`
   with the encrypted root key and a locally supplied passphrase, then uses
   the PHP verifier to independently initialize a disposable trust directory
   from the signed root and SHA-256. Keep the root signing rules intact; a
   wrong independently pinned SHA or Stable domain must be rejected.
   Share only root.json, public key identities, and its verified SHA-256.
4. Use exact prior manager archive/manifest from the verified physical trial
   and exact new manager archive/manifest from a completed CI run. Bind
   review evidence, the two distinct approval roles, archive hash/length,
   version, source SHA, scope and compatibility. The publishing flow must
   authorize the same bytes later downloaded. Never use a lab fixture
   receipt as commercial approval. Owner Beta pilot is private and
   explicitly non-commercial; this plan does not authorize production
   signing or Stable. Build the signed initial manager and independent
   incremental target under the newly established Beta trust, then install
   the prior version using the original verified installer and new root
   pin. Verify it before making the newer manager visible.
5. Prepare a **new isolated** Cloudflare staging scope for the owner Beta
   trial. The accepted previous stage is withdrawn/revoked/expired and must
   not be reused or rewound. Owner-approved limited credentials only, no
   customer files or billing changes. Verify D1/R2 identity and privacy,
   publication through independent review/approval and exact hashes,
   enrollment of the actual trial installation, online check and interrupted
   resume, secure installation via center, preserved data/no reinstallation,
   revocation and withdrawal, and independently protect a latest recovery
   checkpoint. Do not publish until the owner approves the exact stage and
   signed test package. Offline POS sales and USB are independent.
6. Before a commercial release, complete actual isolated provider recovery,
   owner-controlled commercial key ceremony/independent recovery, exact
   approved candidate and physical cashier acceptance. Win10/11, printer,
   network and off-device encrypted backup/key remain distinct checks.

## Focused fixture

`node --test tools/acceptance/provider-staging/owner-beta-root.test.mjs`

The fixture uses new disposable encrypted RSA keys in a removed temporary
directory. It prepares public-only metadata, tests invalid scope/key reuse,
private material/weak keys/overwrite, signs with the existing PHP tool
and verifies bootstrap under the exact PHP trust verifier; wrong pin or
Stable domain is rejected. No owner key is created, no portal deployed,
no new native Windows runtime test required for this separate test-only
public metadata preparation.

### One-time guided owner ceremony

The new `tools/acceptance/provider-staging/Start-POSBetaCustody.ps1` orchestrates
the existing Windows ACL-verified encrypted key creator five times
(root/catalog/package/reviewer/owner), prepares the public-only canonical
root, requests the root passphrase locally, signs using the existing PHP
trust implementation, verifies the exact payload hash and initializes an
independent protected public trust verification. No token or network call;
only public PEMs, root and receipt are written to the separate public
output directory. Existing paths are rejected. The owner chooses unique
passphrases and stores the encrypted custody folder separately from the
application/repo/synced folders. A partial failure must not overwrite keys.

The hosted Windows fixture uses only disposable keys under RUNNER_TEMP and
removes them; never uploads any key. No claim of off-device custody until
the owner independently copies and verifies encrypted recovery keys outside
the workstation. Before the actual commercial root ceremony, review the
independent owner/CI reviewer separation and recovery/rotation policy again.

### Initial local bootstrap under owner-held trust

After the owner proves the separately generated root, the dedicated
`Start-POSBetaBootstrap.ps1` signs **only manager sequence 1**, from the
previously verified field test artifact 17931998096 under source
7211bdf108cf3510237f00b70efc01dae921e9d3, exact manifest SHA
1ddc35ed5bd25956d2153a5d0bdbef69004f271d54423b153ed561896d8c6934 and archive
SHA ea70675d3003548b57fc528c0db07d3162169f4c4413fa233c768256d89de5a1.
It asks for an explicit `BOOTSTRAP` decision and the separate local owner,
catalog and package passphrases via stdin; the root private key is not
needed again. It refuses wrong root/owner pin, IDs, bytes and existing
output. A distinct signed **local-only owner decision** is bound to the
package. It is intentionally not a publisher-review authorization and
cannot substitute for independent manager CI review or a portal approval.
The exact PHP trust verifier checks the signed package and catalog and
all archive members before output. The four-file delivery is usable only
with the new private Beta root for fresh local pilot initialization. No
change to the previous installed trust or runtime is attempted. A hosted
Windows fixture exercises the exact prior archive under disposable keys;
none of its private keys or signed fixture outputs are uploaded.

### Observed root creation recovery

If the last root signing step fails after the encrypted pairs and public
payload exist, do not delete or regenerate the role keys. Inspect the
public file inventory, verify the existing encrypted root key using
`New-PosPublisherKey.ps1 -VerifyExisting` (masked prompts), then retry only
the root-signing operation with the verified root passphrase. Verify the
signed root against its independently recorded SHA and Beta domain in a
new protected verification directory before writing the public receipt.
The owner did this on 27 December successfully. Other role keys and
custody directory remained untouched. The external/off-device recovery
copy still requires separate acceptance before commercial deployment.

The exact prior-artifact Windows candidate test is deliberately in
`pos-owner-beta-initial.yml`, separate from evergreen provider fixture CI.
It requires the pinned old lab artifact and fails closed if it is missing
or expired; future initial pilot baseline changes require a new reviewed
identity, not silent reuse. The normal provider test builds a disposable
synthetic manager to verify the signer and negative cases without depending
on the temporary GitHub artifact. Local exact prior archive signing and
verification also passed using disposable keys and the real PHP verifier.
