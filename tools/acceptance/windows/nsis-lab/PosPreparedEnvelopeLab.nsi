Unicode true
RequestExecutionLevel admin
SetCompressor /SOLID lzma
SilentInstall silent
Name "POS protected envelope laboratory (not an installer)"
!ifndef POS_LAB_ONLY
  !error "This source is laboratory only."
!endif
OutFile "${POS_OUTPUT}"
Section
  ExecWait `"$WINDIR\Sysnative\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -NonInteractive -Command "$$ErrorActionPreference='Stop';if($$env:GITHUB_ACTIONS -cne 'true'){exit 91};$$s=Get-AuthenticodeSignature -FilePath '$EXEPATH';if($$s.Status -ne 'Valid' -or $$s.SignerCertificate.Thumbprint -ine '${POS_SIGNER}'){exit 20}"` $0
  IfErrors launch_failed
  StrCmp $0 "0" signed_ok
  Goto failed
  signed_ok:
  ExecWait `"$WINDIR\Sysnative\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -NonInteractive -Command "$$ErrorActionPreference='Stop';$$i=Get-Item -LiteralPath ([Environment]::GetFolderPath('ProgramFiles'));$$t=@('S-1-5-18','S-1-5-32-544',([Security.Principal.NTAccount]'NT SERVICE\TrustedInstaller').Translate([Security.Principal.SecurityIdentifier]).Value);$$d=852310;while($$i){if($$i.Attributes -band 1024){exit 41};$$a=Get-Acl -LiteralPath $$i.FullName;if($$a.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin $$t){exit 41};foreach($$r in $$a.GetAccessRules($$true,$$true,[Security.Principal.SecurityIdentifier])){if($$r.AccessControlType -eq 'Allow' -and -not ($$r.PropagationFlags -band 2) -and $$r.IdentityReference.Value -notin $$t -and ([int]$$r.FileSystemRights -band $$d)){exit 41}};$$i=$$i.Parent;$$d=852032}"` $0
  IfErrors launch_failed
  StrCmp $0 "0" parent_ok
  Goto failed
  parent_ok:
  ExecWait `"$WINDIR\Sysnative\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -NonInteractive -Command "$$ErrorActionPreference='Stop';$$f=Join-Path ([Environment]::GetFolderPath('ProgramFiles')) '${POS_STAGE_NAME}';$$l=$$f+'.lock';if((Test-Path -LiteralPath $$f) -or (Test-Path -LiteralPath $$l)){exit 40};$$h=[IO.File]::Open($$l,'CreateNew','Write','None');try{}finally{$$h.Dispose()};$$a=[Security.AccessControl.FileSecurity]::new();$$a.SetSecurityDescriptorSddlForm('O:BAD:P(A;;FA;;;SY)(A;;FA;;;BA)');Set-Acl -LiteralPath $$l -AclObject $$a;$$d=[Security.AccessControl.DirectorySecurity]::new();$$d.SetSecurityDescriptorSddlForm('O:BAD:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)');[void][IO.Directory]::CreateDirectory($$f,$$d);$$q=Get-Acl -LiteralPath $$f;if($$q.GetOwner([Security.Principal.SecurityIdentifier]).Value -ne 'S-1-5-32-544' -or -not $$q.AreAccessRulesProtected){exit 41}"` $0
  IfErrors launch_failed
  StrCmp $0 "0" created_ok
  Goto failed
  created_ok:
  SetOutPath "$PROGRAMFILES64\${POS_STAGE_NAME}"
  File /oname=payload.inventory.json "${POS_CONTAINER}\payload.inventory.json"
  File /oname=PosInstallerInventory.psm1 "${POS_INVENTORY_MODULE}"
  File /oname=Test-PosEnvelopeAudit.ps1 "${POS_AUDIT_SCRIPT}"
  File /oname=Test-PosProtectedEnvelopeGuard.ps1 "${POS_GUARD_SCRIPT}"
  SetOutPath "$PROGRAMFILES64\${POS_STAGE_NAME}\payload"
  File /r "${POS_CONTAINER}\payload\*"
  SetOutPath "$WINDIR"
  ExecWait `"$WINDIR\Sysnative\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -NonInteractive -Command "$$ErrorActionPreference='Stop';$$f=Join-Path ([Environment]::GetFolderPath('ProgramFiles')) '${POS_STAGE_NAME}\Test-PosProtectedEnvelopeGuard.ps1';$$i=Get-Item -LiteralPath $$f -Force;if($$i.PSIsContainer -or ($$i.Attributes -band 1024) -or $$i.LinkType -or @(Get-Item -LiteralPath $$f -Stream *).Count -ne 1){exit 42};$$a=[Security.AccessControl.FileSecurity]::new();$$a.SetSecurityDescriptorSddlForm('O:BAD:P(A;;FA;;;SY)(A;;FA;;;BA)');Set-Acl -LiteralPath $$f -AclObject $$a;if((Get-FileHash -LiteralPath $$f -Algorithm SHA256).Hash -ine '${POS_GUARD_SHA}'){exit 42}"` $0
  IfErrors launch_failed
  StrCmp $0 "0" guard_sealed
  Goto failed
  guard_sealed:
  ExecWait `"$WINDIR\Sysnative\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -NonInteractive -ExecutionPolicy RemoteSigned -File "$PROGRAMFILES64\${POS_STAGE_NAME}\Test-PosProtectedEnvelopeGuard.ps1" -StageName "${POS_STAGE_NAME}" -EnvelopePath "$EXEPATH" -ExpectedInventorySha256 "${POS_INVENTORY_SHA}" -ExpectedProfileSha256 "${POS_PROFILE_SHA}" -ExpectedSignerThumbprint "${POS_SIGNER}" -ExpectedModuleSha256 "${POS_MODULE_SHA}" -ExpectedAuditSha256 "${POS_AUDIT_SHA}" -LaunchPreparedLayoutProbe` $0
  IfErrors launch_failed
  failed:
  SetErrorLevel $0
  Goto done
  launch_failed:
  SetErrorLevel 90
  done:
SectionEnd
