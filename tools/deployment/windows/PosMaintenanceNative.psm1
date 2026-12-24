#Requires -Version 5.1
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
Import-Module (Join-Path $PSScriptRoot 'PosNative.psm1') -Force
Import-Module (Join-Path $PSScriptRoot 'PosLanNative.psm1') -Force
function Get-PosMaintenanceInstall([string]$InstallRoot,[switch]$AllowPendingUpdate){
    $i=Get-PosLanInstall $InstallRoot -AllowPendingUpdate:$AllowPendingUpdate
    # Gate is admin-writable, read-only to Apache. Never restart an interrupted update blindly.
    [pscustomobject]@{root=$i.root;state=$i.state;httpd=$i.httpd;php=$i.php;php_ini=$i.php_ini;apache_config=$i.apache_config;env_file=$i.env_file;gate=(Join-Path $i.root 'config\apache\update-block.flag');log=(Join-Path $i.root 'logs\installer\maintenance.log');client=(Join-Path $i.root 'runtime\mariadb\bin\mariadb.exe');dump=(Join-Path $i.root 'runtime\mariadb\bin\mariadb-dump.exe');root_client=(Join-Path $i.root 'config\admin\root-client.ini');key=(Join-Path $i.root 'config\admin\backup.key')}
}
function Invoke-PosSql([object]$I,[string]$Sql,[string]$Options='',[string]$Database='',[int]$Timeout=120){
    if(-not $Options){$Options=$I.root_client};$a=@("--defaults-file=$Options",'--batch','--skip-column-names','--connect-timeout=7');if($Database){if($Database -cnotmatch '^pos_[a-z0-9_]{1,55}$'){throw 'Invalid isolated database name.'};$a+=@("--database=$Database")}
    (Invoke-PosNative -Exe $I.client -Arguments $a -InputText $Sql -TimeoutSeconds $Timeout -LogFile $I.log).Output.Trim()
}
function Get-PosOpenShiftCount([object]$I){
    $db=[string]$I.state.database;if($db -cnotmatch '^pos_[a-z0-9_]{1,55}$'){throw 'Invalid installed database name.'}
    [int](Invoke-PosSql $I 'SELECT COUNT(*) FROM ospos_pos_cash_shifts WHERE closed_at IS NULL;' '' $db)
}
function Close-PosForMaintenance([object]$I,[string]$Transaction){
    if(Test-Path -LiteralPath $I.gate){throw 'Existing maintenance gate: recover the previous operation first.'}
    $conf=[IO.File]::ReadAllText($I.apache_config)
    if($conf -notmatch 'update-block\.flag'){throw 'This installation has no verified maintenance gate. Upgrade its installer/configuration first.'}
    if((Get-PosOpenShiftCount $I) -ne 0){throw 'Cash shifts are open; close them before maintenance.'}
    Write-PosLanRecord $I.gate @{transaction=$Transaction;since=[DateTime]::UtcNow.ToString('o')}
    Set-Service -Name $I.state.apache_service -StartupType Manual
    Stop-Service -Name $I.state.apache_service
    if((Get-Service -Name $I.state.apache_service).Status -ne 'Stopped'){throw 'Apache did not stop.'}
    if((Get-PosOpenShiftCount $I) -ne 0){throw 'A shift opened during shutdown; do not copy inconsistent business data.'}
}
function Open-PosAfterMaintenance([object]$I){
    # Service starts with the maintenance marker still present. A failed restart must not reopen traffic.
    Start-Service -Name $I.state.apache_service
    if((Get-Service -Name $I.state.apache_service).Status -ne 'Running'){throw 'Apache could not restart after maintenance.'}
    Set-Service -Name $I.state.apache_service -StartupType Automatic
    if(Test-Path -LiteralPath $I.gate){Remove-Item -LiteralPath $I.gate -Force}
}
function New-PosMaintenanceBackup([object]$I,[string]$Work,[string]$Manager,[switch]$KeepRestoreStage){
    if(-not(Test-Path -LiteralPath $I.key -PathType Leaf)){throw 'Recovery key missing; initialize and store offline copy first.'}
    if((Get-Service -Name $I.state.apache_service).Status -ne 'Stopped'){throw 'Web writes must be stopped for the full snapshot.'}
    $dbOut=Join-Path $Work 'database-snapshots';[void](New-Item -ItemType Directory -Path $dbOut)
    $db=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,(Join-Path $Manager 'pos-backup.php'),'capture',$I.dump,$I.root_client,$I.state.database,$dbOut) -LogFile $I.log -TimeoutSeconds 1800).Output|ConvertFrom-Json
    $backup=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,(Join-Path $Manager 'pos-full-backup.php'),'capture',$I.root,$db.snapshot,(Join-Path $I.root 'backups'),$I.key) -LogFile $I.log -TimeoutSeconds 1800).Output|ConvertFrom-Json
    if(-not $backup.integrity_verified){throw 'Encrypted backup did not verify.'}
    $restore=$null
    if($KeepRestoreStage){$path=Join-Path $Work 'recovery';$restore=(Invoke-PosNative -Exe $I.php -Arguments @('-c',$I.php_ini,(Join-Path $Manager 'pos-full-backup.php'),'restore-stage',$backup.backup,$I.key,$path) -LogFile $I.log -TimeoutSeconds 1800).Output|ConvertFrom-Json}
    # Delete only the staging snapshot created inside this transaction; encrypted backup remains.
    if($db.snapshot -like "$dbOut\*"){Remove-Item -LiteralPath $db.snapshot -Recurse -Force}
    [pscustomobject]@{ backup=$backup; restore=$restore }
}
Export-ModuleMember -Function Get-PosMaintenanceInstall,Invoke-PosSql,Get-PosOpenShiftCount,Close-PosForMaintenance,Open-PosAfterMaintenance,New-PosMaintenanceBackup
