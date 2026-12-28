# Stable custody and first-install review — owner workstation only

This is a engineering handoff, not a production release, publisher validation, or authorization for a customer installation. Existing Beta keys, approved Beta executable and deployed staging remain unchanged. No keys are created by GitHub outside disposable fixtures, and the fixture workflow never uploads key material.

## 1. Independent Stable roles

Run only after the owner explicitly approves new production-key custody. Use a trusted offline Windows publisher workstation and a separate protected recovery medium. Never choose the POS installation, repository, customer computer, synchronized cloud folder, network share or public delivery folder as key storage.

`Start-POSStableCustody.ps1` creates eight encrypted RSA keypairs using the existing `New-PosPublisherKey.ps1` and verifies their challenge responses and fingerprints. Every role needs its own strong passphrase: root-a/root-b/root-c, catalog, package, reviewer, owner, app-publisher. The last three are independent approval / offline installer manifest roles, not embedded in the update root. The root blueprint contains three distinct root identities with threshold 2, plus distinct catalog/package identities. It is unsigned at this stage.

Example only — choose the actual dedicated paths, PHP executable and offline workstation after approval:

```powershell
& .\tools\acceptance\provider-staging\Start-POSStableCustody.ps1 -PhpExe 'D:\TrustedPHP\php.exe' -KeyDirectory 'D:\POS-Stable-Custody' -PublicDirectory 'D:\POS-Stable-Public' -ConfirmStableOfflineCustody
```

Public JSON records `owner_stable_custody_prepared`, `root_signed=false`, `offline_copy_verified=false` and two independently reportable SHA-256 fingerprints. No commercial approval. The owner retains all passphrases offline, and shares only the public output and these fingerprints. Partial directories are never overwritten.

## 2. Recovery before signing the root

Choose new protected independent physical recovery media. Keep root roles separated in offline protected custody and retain a verified copy in an independent location. Drive letters alone are insufficient; the helper checks underlying Windows disk identities and requires owner confirmation that the selected location really is independent and protected. The helper creates a new protected encrypted recovery tree, copies only the three named encrypted/public key files per role, verifies exact bytes and performs eight independent key-unlock challenges. It does not export plaintext keys.

```powershell
& .\tools\acceptance\provider-staging\Complete-POSStableRoot.ps1 -PhpExe 'D:\TrustedPHP\php.exe' -KeyDirectory 'D:\POS-Stable-Custody' -PublicDirectory 'D:\POS-Stable-Public' -RecoveryDirectory 'E:\POS-Stable-Recovery' -ExpectedPreparationSha256 '<owner-reviewed preparation receipt SHA-256>' -ExpectedRootPayloadSha256 '<owner-reviewed root payload SHA-256>' -ConfirmIndependentRecoveryStorage -ConfirmStableRootOnly
```

After all recovery checks succeed, the two root passphrases are entered locally to sign with root-a and root-b. The independent PHP bootstrap verifier must reject one signature and accept the exact two-signature Stable root. Root-c remains unused in that ceremony. The output is public `root.json` and its fingerprint, `publication_authorized=false`. The tool cannot establish that a medium is actually stored in another secure site, so the owner's physical offsite custody confirmation remains separate. On a partial failure, inspect local state; never overwrite original keys or an existing signed root. `-VerifyExistingRecovery` is a check-only recovery-folder resume option when all encrypted copies already exist and their identities can still be confirmed.

## 3. Initial release signing is a separate decision

- Freeze the final approved app source, build neutral-version **unsigned** initial-generation app with `PosApplicationPackage::build`, verify archive/manifest/SBOM/build receipt against the exact candidate. A reviewed lab-version archive is **not** a Stable artifact; the Stable verifier rejects lab/beta labels. Never rename, silently repackage or re-sign an unrelated Beta as Stable. The prior unsigned candidate must be superseded if app defaults or branding changed.
- For standard portal publication use POS-53's exact-head candidate marker, seven-workflow CI proof collected from GitHub, independent signed reviewer and owner records and exact same-bytes Beta acceptance. `pos-publisher-review.php authorize` emits the unsigned reviewed package only after these gates pass. No publication tool or privileged service is invoked during custody.
- Initial installer app also needs the separate legacy distribution manifest signature verified with the independent app-publisher public key. Prepare its secure-stdin signing handoff only after the reviewed exact app approval; do not accept an arbitrary manifest or use an old Beta package.
- Manager generation 1 requires a dedicated **fresh-install acceptance** record bound to exact unsigned manager version/release/manifest/archive bytes, fresh initial app compatibility and independent Stable root. The standard POS-53 manager update review requires an approved preceding sequence at least 1, and cannot be faked for a zero-to-one initial manager. The existing fresh-install preflight verifies signed Stable root/catalog/package/payload with zero manager state and signed initial app. Do not adapt the Beta-only bootstrap/pilot signer into a commercial authorization bypass.
- The final actual installer requires the reviewed signed fresh app, runtime manifest, independently pinned Stable root and signed initial manager. Verify exact prepared payload and envelope; owner device acceptance first. No customer deployment yet unless the owner explicitly authorizes the exact final package and acceptance gates.
- If the owner proposes a temporary local Windows certificate for supervised on-site testing, the Authenticode certificate is **separate** from these Stable product keys. Obtain customer-device owner's consent, use a dedicated short-lived certificate scoped to the approved exact test only, remove its temporary trust immediately, and never disable Windows protection or claim externally verified commercial publisher identity. Public publisher onboarding remains independent.

## 4. Verification

The new focused workflow runs actual Windows key-generation and recovery challenge with disposable CI keys, validates public identity and rejects duplicate/weak/missing inputs, refuses wrong root/receipt pins, rejects one root signer and verifies two. The fixture cannot claim independent physical disk/secure offsite custody or commercial acceptance; it never creates actual owner keys or uploads private material. Check its exact-head run before giving the owner any action commands.
