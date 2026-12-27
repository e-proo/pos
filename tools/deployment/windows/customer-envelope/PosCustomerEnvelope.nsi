Unicode true
RequestExecutionLevel admin
SetCompressor /SOLID lzma
SilentInstall normal
ShowInstDetails nevershow
AutoCloseWindow true
Name "نظام نقاط البيع"
Page instfiles
LoadLanguageFile "${NSISDIR}\Contrib\Language files\Arabic.nlf"
!ifndef POS_UNSIGNED_CANDIDATE
  !error "Build-only candidate. No distribution or signing authority."
!endif
OutFile "${POS_OUTPUT}"
!include "FileFunc.nsh"
Var StageLabel
Var LockFile
Var LockLeaf
Function ValidateLockLeaf
  StrLen $R1 $LockLeaf
  IntCmp $R1 5 min_ok bad min_ok
  min_ok:
  IntCmp $R1 40 len_ok len_ok bad
  len_ok:
  StrCpy $R2 $LockLeaf 4 -4
  StrCmp $R2 ".tmp" 0 bad
  StrCpy $R3 "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789._-"
  StrLen $R6 $R3
  StrCpy $R0 0
  next_char:
    IntCmp $R0 $R1 good get_char bad
    get_char:
    StrCpy $R2 $LockLeaf 1 $R0
    StrCpy $R4 0
    check_char:
      IntCmp $R4 $R6 bad find_char bad
      find_char:
      StrCpy $R5 $R3 1 $R4
      StrCmp $R2 $R5 found_char
      IntOp $R4 $R4 + 1
      Goto check_char
    found_char:
    IntOp $R0 $R0 + 1
    Goto next_char
  good:
  ClearErrors
  Return
  bad:
  SetErrors
FunctionEnd
Function .onInit
  ExecWait `"$WINDIR\Sysnative\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -WindowStyle Hidden -NonInteractive -Command "$$ErrorActionPreference='Stop';$$pp=(Get-CimInstance Win32_Process -Filter ('ProcessId='+$$PID)).ParentProcessId;$$ep=(Get-Process -Id $$pp -ErrorAction Stop).Path;$$s=Get-AuthenticodeSignature -LiteralPath $$ep;if($$s.Status -ne 'Valid' -or $$s.SignerCertificate.Thumbprint -ine '${POS_SIGNER}'){exit 20};$$h=[Security.Cryptography.SHA256]::Create();try{$$p=[BitConverter]::ToString($$h.ComputeHash($$s.SignerCertificate.RawData)).Replace('-','');if($$p -ine '${POS_CERT_SHA}'){exit 20}}finally{$$h.Dispose()}"` $0
  IfErrors rejected
  StrCmp $0 "0" signed_ok
  rejected:
  IfSilent +2
  MessageBox MB_ICONSTOP "تعذر التحقق من توقيع المثبّت. استخدم نسخة معتمدة من الناشر."
  SetErrorLevel 20
  Quit
  signed_ok:
FunctionEnd
Section
  ExecWait `"$WINDIR\Sysnative\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -WindowStyle Hidden -NonInteractive -Command "$$ErrorActionPreference='Stop';$$i=Get-Item -LiteralPath ([Environment]::GetFolderPath('ProgramFiles'));$$t=@('S-1-5-18','S-1-5-32-544',([Security.Principal.NTAccount]'NT SERVICE\TrustedInstaller').Translate([Security.Principal.SecurityIdentifier]).Value);$$d=852310;while($$i){if($$i.Attributes -band 1024){exit 41};$$a=Get-Acl -LiteralPath $$i.FullName;if($$a.GetOwner([Security.Principal.SecurityIdentifier]).Value -notin $$t){exit 41};foreach($$r in $$a.GetAccessRules($$true,$$true,[Security.Principal.SecurityIdentifier])){if($$r.AccessControlType -eq 'Allow' -and -not ($$r.PropagationFlags -band 2) -and $$r.IdentityReference.Value -notin $$t -and ([int]$$r.FileSystemRights -band $$d)){exit 41}};$$i=$$i.Parent;$$d=852032}"` $0
  IfErrors launch_failed
  StrCmp $0 "0" parent_ok
  Goto failed
  parent_ok:
  ClearErrors
  GetTempFileName $LockFile "$PROGRAMFILES64"
  IfErrors launch_failed
  ${GetFileName} "$LockFile" $LockLeaf
  Call ValidateLockLeaf
  IfErrors launch_failed
  StrCpy $StageLabel "POS-Customer-Stage-$LockLeaf"
  ExecWait `"$WINDIR\Sysnative\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -WindowStyle Hidden -NonInteractive -Command "$$ErrorActionPreference='Stop';$$b=[Environment]::GetFolderPath('ProgramFiles');$$n='$StageLabel';if($$n -notmatch '^POS-Customer-Stage-[A-Za-z0-9][A-Za-z0-9_-]{1,31}\.tmp$$'){exit 40};$$f=Join-Path $$b $$n;$$l=Join-Path $$b ($$n.Substring(19));$$i=Get-Item -LiteralPath $$l -Force;if((Test-Path -LiteralPath $$f) -or $$i.PSIsContainer -or $$i.LinkType -or $$i.Length -ne 0 -or ($$i.Attributes -band 1024)){exit 40};$$a=[Security.AccessControl.FileSecurity]::new();$$a.SetSecurityDescriptorSddlForm('O:BAD:P(A;;FA;;;SY)(A;;FA;;;BA)');Set-Acl -LiteralPath $$l -AclObject $$a"` $0
  IfErrors launch_failed
  StrCmp $0 "0" lock_ok
  Goto failed
  lock_ok:
  ExecWait `"$WINDIR\Sysnative\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -WindowStyle Hidden -NonInteractive -Command "$$ErrorActionPreference='Stop';$$b=[Environment]::GetFolderPath('ProgramFiles');$$n='$StageLabel';$$f=Join-Path $$b $$n;$$l=Join-Path $$b ($$n.Substring(19));if((Test-Path -LiteralPath $$f) -or (Get-Acl -LiteralPath $$l).GetOwner([Security.Principal.SecurityIdentifier]).Value -ne 'S-1-5-32-544'){exit 40};$$d=[Security.AccessControl.DirectorySecurity]::new();$$d.SetSecurityDescriptorSddlForm('O:BAD:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)');[void][IO.Directory]::CreateDirectory($$f,$$d);$$q=Get-Acl -LiteralPath $$f;if($$q.GetOwner([Security.Principal.SecurityIdentifier]).Value -ne 'S-1-5-32-544' -or -not $$q.AreAccessRulesProtected){exit 41}"` $0
  IfErrors launch_failed
  StrCmp $0 "0" created_ok
  Goto failed
  created_ok:
  SetOutPath "$PROGRAMFILES64\$StageLabel"
  File /oname=payload.inventory.json "${POS_CONTAINER}\payload.inventory.json"
  File /oname=PosInstallerInventory.psm1 "${POS_INVENTORY_MODULE}"
  File /oname=Start-PosCustomerEnvelopeGuard.ps1 "${POS_GUARD_SCRIPT}"
  SetOutPath "$PROGRAMFILES64\$StageLabel\payload"
  File /r "${POS_CONTAINER}\payload\*"
  SetOutPath "$WINDIR"
  ExecWait `"$WINDIR\Sysnative\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -WindowStyle Hidden -NonInteractive -Command "$$ErrorActionPreference='Stop';$$f=Join-Path ([Environment]::GetFolderPath('ProgramFiles')) '$StageLabel\Start-PosCustomerEnvelopeGuard.ps1';$$i=Get-Item -LiteralPath $$f -Force;if($$i.PSIsContainer -or ($$i.Attributes -band 1024) -or $$i.LinkType -or @(Get-Item -LiteralPath $$f -Stream *).Count -ne 1){exit 42};$$a=[Security.AccessControl.FileSecurity]::new();$$a.SetSecurityDescriptorSddlForm('O:BAD:P(A;;FA;;;SY)(A;;FA;;;BA)');Set-Acl -LiteralPath $$f -AclObject $$a;if((Get-FileHash -LiteralPath $$f -Algorithm SHA256).Hash -ine '${POS_GUARD_SHA}'){exit 42}"` $0
  IfErrors launch_failed
  StrCmp $0 "0" guard_sealed
  Goto failed
  guard_sealed:
  HideWindow
  ExecWait `"$WINDIR\Sysnative\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -WindowStyle Hidden -NonInteractive -ExecutionPolicy RemoteSigned -File "$PROGRAMFILES64\$StageLabel\Start-PosCustomerEnvelopeGuard.ps1" -StageName "$StageLabel" -EnvelopePath "$EXEPATH" -ExpectedInventorySha256 "${POS_INVENTORY_SHA}" -ExpectedProfileSha256 "${POS_PROFILE_SHA}" -ExpectedSignerThumbprint "${POS_SIGNER}" -ExpectedModuleSha256 "${POS_MODULE_SHA}" -ExpectedCertificateSha256 "${POS_CERT_SHA}"` $0
  IfErrors launch_failed
  StrCmp $0 "0" done
  failed:
  IfSilent +2
  MessageBox MB_ICONSTOP "تعذر إكمال عملية المثبّت. راجع حالة المعالج أو مسؤول النظام."
  SetErrorLevel $0
  Goto done
  launch_failed:
  IfSilent +2
  MessageBox MB_ICONSTOP "تعذر فتح واجهة التثبيت. راجع مسؤول النظام."
  SetErrorLevel 90
  done:
SectionEnd
