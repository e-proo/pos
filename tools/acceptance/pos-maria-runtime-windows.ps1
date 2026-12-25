#Requires -Version 5.1
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
$m=Import-Module (Join-Path $PSScriptRoot '../deployment/windows/PosMariaRuntimeNative.psm1') -Force -PassThru
$work=Join-Path ([IO.Path]::GetTempPath()) ('pos-maria-clone-'+[guid]::NewGuid().ToString('N'))
[void][IO.Directory]::CreateDirectory($work)
try{
    & $m {
        param($work)
        function Assert($v,[string]$n){if(-not $v){throw $n};Write-Host "PASS $n"}
        function Deny([scriptblock]$op,[string]$n){$denied=$false;try{& $op|Out-Null}catch{$denied=$true};Assert $denied $n}
        $dataPath='C:\POSLab\control\runtime-work-abcd\native-data\mariadb'
        $pipe='POS_RT_0123456789abcdef01234567'
        $identity="11.8.9-MariaDB`t13307`t$dataPath\`t$pipe`r`n"
        Assert-PosMariaCandidateIdentity $identity '11.8.9' 13307 $dataPath $pipe
        Assert-PosMariaCandidateIdentity ($identity.Replace('\','/')) '11.8.9' 13307 $dataPath $pipe
        Write-Host 'PASS pure MariaDB raw Windows identity allows native separators and CRLF'
        Deny {Assert-PosMariaCandidateIdentity ($identity.Replace('\','\\')) '11.8.9' 13307 $dataPath $pipe} 'Escaped batch-mode datadir refused'
        Deny {Assert-PosMariaCandidateIdentity ($identity.Replace('13307','13308')) '11.8.9' 13307 $dataPath $pipe} 'Different engine port refused'
        Deny {Assert-PosMariaCandidateIdentity ($identity.Replace($pipe,'POS_OTHER')) '11.8.9' 13307 $dataPath $pipe} 'Different engine pipe refused'
        Deny {Assert-PosMariaCandidateIdentity ($identity.Replace('native-data','active-data')) '11.8.9' 13307 $dataPath $pipe} 'Different engine data directory refused'
        Deny {Assert-PosMariaCandidateIdentity ($identity+$identity) '11.8.9' 13307 $dataPath $pipe} 'Multiple engine identity rows refused'
        Deny {Assert-PosMariaCandidateIdentity ($identity.Replace('11.8.9-MariaDB','11.8.8-MariaDB')) '11.8.9' 13307 $dataPath $pipe} 'Different engine version refused'
        $source=Join-Path $work 'data';$target=Join-Path $work 'candidate'
        [void][IO.Directory]::CreateDirectory((Join-Path $source 'pos_fixture'))
        [IO.File]::WriteAllBytes((Join-Path $source 'ibdata1'),[byte[]]@(0,1,2,255))
        [IO.File]::WriteAllText((Join-Path $source 'pos_fixture/table.ibd'),'private disposable fixture')
        $old=Get-PosMariaTreeDigest $source;$copy=Copy-PosMariaDataTree $source $target
        Assert ($copy.sha256 -ceq $old.sha256 -and $copy.bytes -eq $old.bytes -and $copy.entries -eq $old.entries) 'Cold candidate exact tree digest verified'
        Deny {Copy-PosMariaDataTree $source $target} 'Cold clone refuses overwriting existing candidate'
        [IO.File]::WriteAllText((Join-Path $target 'pos_fixture/table.ibd'),'changed by isolated upgrade')
        Assert ((Get-PosMariaTreeDigest $target).sha256 -cne $old.sha256 -and (Get-PosMariaTreeDigest $source).sha256 -ceq $old.sha256) 'Candidate writes cannot alter original data tree'
        # A signed candidate marker identifies legitimately changed data only
        # after an owned server start; the original must still be exact.
        $tx=[guid]::NewGuid().ToString('N')
        $marker=Join-Path $target '.pos-runtime-candidate.json';[IO.File]::WriteAllText($marker,$tx)
        $mh=(Get-FileHash -LiteralPath $marker -Algorithm SHA256).Hash.ToLowerInvariant()
        $plan=[pscustomobject]@{data_marker_sha256=$mh;slots=[pscustomobject]@{data=[pscustomobject]@{old=$old.sha256}}}
        $new=(Get-PosMariaTreeDigest $target).sha256;$retained=Join-Path $work 'retained'
        Set-PosMariaSlot $source $target $retained $old.sha256 $new forward
        [IO.File]::WriteAllText((Join-Path $source 'pos_fixture/table.ibd'),'candidate server checkpoint changed data')
        $runningHash=Get-PosMariaPostStartCandidateHash $source $target $retained $plan
        Assert ($runningHash -cne $new -and (Get-PosMariaTreeDigest $retained).sha256 -ceq $old.sha256) 'Post-start candidate data changes separately from exact retained original'
        Set-PosMariaSlot $source $target $retained $old.sha256 $runningHash rollback
        Assert ((Get-PosMariaTreeDigest $source).sha256 -ceq $old.sha256 -and (Get-PosMariaCandidateMarker $target $mh)) 'Engine data rollback restores original without destroying candidate'
        Set-PosMariaSlot $source $target $retained $old.sha256 $runningHash rollback
        Assert ((Get-PosMariaTreeDigest $source).sha256 -ceq $old.sha256) 'Repeated engine rollback is idempotent'
        [IO.Directory]::Move($source,$retained)
        Set-PosMariaSlot $source $target $retained $old.sha256 $runningHash rollback
        Assert ((Get-PosMariaTreeDigest $source).sha256 -ceq $old.sha256) 'Engine rollback after partial directory rename'
        Deny {Get-PosMariaPostStartCandidateHash $source $target $retained ([pscustomobject]@{data_marker_sha256=('0'*64);slots=$plan.slots})} 'Unknown independently started data tree rejected'
        if($env:OS -eq 'Windows_NT'){
            $link=Join-Path $source 'junction'
            [void](New-Item -ItemType Junction -Path $link -Target $target)
            try{Deny {Get-PosMariaTreeDigest $source} 'Cold data tree rejects reparse points'}finally{[IO.Directory]::Delete($link)}
        }
    } $work
}finally{Remove-Item -LiteralPath $work -Recurse -Force}
