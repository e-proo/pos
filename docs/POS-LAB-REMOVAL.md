# Removing a disposable native Windows POS lab

This helper is deliberately limited to a completed **local-only test installation** with a dedicated root such as C:\POSLabLocal or C:\POSLabFast, matching service prefix, and a release ID labeled lab. It does not support production installations, partial failed installations, arbitrary paths, or active LAN. It never removes shared Microsoft Visual C++.

Run the script from outside the installation in administrator PowerShell. First inspect its read-only plan:

```powershell
.\Remove-PosLab.ps1 -InstallRoot 'C:\POSLabLocal' -ExpectedServicePrefix 'POSLabLocal'
```

If there is useful test data, make a verified encrypted backup using the existing installed management\windows\Invoke-PosFullBackup.ps1 -ConfirmMaintenance, with the designated InstallRoot and shifts closed. Copy the verified encrypted backup **outside the lab** and export the recovery key separately to protected offline media using Export-PosRecoveryKey.ps1. Verify the independent copies before discarding the lab. Do not keep the only copy in the root being removed.

Only if the administrator explicitly decides all local test data may be erased, run the same verified utility outside the target root with these two additional flags:

```powershell
.\Remove-PosLab.ps1 -InstallRoot 'C:\POSLabLocal' -ExpectedServicePrefix 'POSLabLocal' -ConfirmRemoveLab -DiscardTrialData
```

The tool checks exact POS lab service identities and executable paths, an isolated scheduled backup task, the desktop shortcut, maintenance state, and every reparse point without following links. It refuses unrelated services, unexpected tasks, active maintenance and external junctions. It stops and unregisters only the selected services and task, then unlinks managed internal junctions and removes the isolated root, including its database and local backups. It preserves unrelated systems, other labs, the shared VC++ prerequisite, downloaded ZIP packages and external backup/key copies. If deletion is interrupted, inspect the retained lab/removal residue rather than manually deleting arbitrary directories.

The tool is for test cleanup only; commercial retirement requires the owner's explicit retention and recovery plan. On an older lab that did not bundle this tool, obtain the separately verified standalone script from the updated repository and execute it from outside the target root. There is no need to reinstall an old lab just to remove it.
