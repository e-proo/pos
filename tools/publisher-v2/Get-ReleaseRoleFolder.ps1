#Requires -Version 5.1
# Dot-source from the verified, exact release publisher after the signed receipt
# and channel/seat identity are verified. No provider credentials are printed.
function Get-ReleaseRoleFolder([ValidateSet('beta','stable')][string]$Mode,[string]$Existing,[string]$ProviderFolder,[string]$Gateway,[string]$Public,[string]$RenewSource){
    function RoleJson([string]$p){Get-Content -LiteralPath $p -Raw|ConvertFrom-Json}
    function RoleDigest([string]$token){$h=[Security.Cryptography.SHA256]::Create();try{[BitConverter]::ToString($h.ComputeHash([Text.Encoding]::UTF8.GetBytes($token))).Replace('-','').ToLowerInvariant()}finally{$h.Dispose()}}
    function RoleToken{$b=New-Object byte[] 32;$rng=[Security.Cryptography.RandomNumberGenerator]::Create();try{$rng.GetBytes($b);[BitConverter]::ToString($b).Replace('-','').ToLowerInvariant()}finally{$rng.Dispose();[Array]::Clear($b,0,$b.Length)}}
    $needed=@('builder','approver','publisher');$now=[DateTimeOffset]::UtcNow.ToUnixTimeSeconds()
    $target=Join-Path $Existing ('renewed-pos-publisher-'+$Mode+'-'+[Guid]::NewGuid().ToString('N'))
    $previous=@(Get-ChildItem -LiteralPath $Existing -Directory -Filter 'renewed-*'|Where-Object {$_.Name -match ('^renewed-(?:app-[0-9]+|network-[0-9]+)-'+$Mode+'$|^renewed-pos-publisher-'+$Mode+'-[a-f0-9]{32}$')}|Sort-Object LastWriteTime -Descending|ForEach-Object FullName)
    foreach($folder in @($previous)+@($Existing)){
        if(-not(Test-Path -LiteralPath $folder)){continue}
        $receipt=Join-Path $folder 'ROLES-PUBLIC.json';$secret=Join-Path $folder 'CREDENTIALS-DPAPI.json'
        if(-not(Test-Path -LiteralPath $receipt -PathType Leaf)-or -not(Test-Path -LiteralPath $secret -PathType Leaf)){throw 'Uncertain role operation: preserve local evidence and inspect before retry.'}
        $rp=RoleJson $receipt;$c=RoleJson $secret
        if($rp.commercial -or $rp.publication -or -not $rp.stable_device_preserved){throw 'Protected role receipt scope differs.'}
        $rows=@($rp.roles|Where-Object role -in $needed)
        if($rows.Count -ne 3 -or @($rows|Where-Object {$_.actor -notmatch ('^pilot-'+$Mode+'-'+$_.role+'-[a-f0-9]{12}$')}).Count){throw 'Role identities differ.'}
        foreach($n in $needed){if(@($rows|Where-Object role -eq $n).Count -ne 1 -or -not $c.PSObject.Properties[$Mode.ToUpperInvariant()+'_'+$n.ToUpperInvariant()+'_TOKEN']){throw 'Role evidence missing.'}}
        if(@($rows|Where-Object expires -le ($now+300)).Count -eq 0){return $folder}
        if(@($rows|Where-Object expires -gt $now).Count){
            $latest=($rows|Measure-Object -Property expires -Maximum).Maximum
            if($latest-$now -gt 300){throw 'Mixed role expiry; inspect rather than duplicate roles.'}
            Write-Host 'Existing release roles are expiring; waiting automatically for safe renewal.'
            Start-Sleep -Seconds ([int]($latest-$now+2))
            $now=[DateTimeOffset]::UtcNow.ToUnixTimeSeconds()
        }

    }
    # Existing provider credentials never leave the local user-protected store.
    $provider=RoleJson (Join-Path $ProviderFolder 'CREDENTIALS-DPAPI.json')
    $names=@('D1_TOKEN','R2_ACCESS_KEY','R2_SECRET_KEY');$requests=@();$creds=[ordered]@{}
    try{
        foreach($k in $names){$sec=ConvertTo-SecureString $provider.$k;try{[Environment]::SetEnvironmentVariable('POS_PRIVATE_PILOT_'+$k,[Net.NetworkCredential]::new('',$sec).Password,'Process')}finally{$sec.Dispose()}}
        $cfg=Join-Path $Gateway 'private-pilot.json';$cli=Join-Path $Gateway 'provider-private-pilot-cli.mjs'
        $pre=(& node $cli $cfg $Public preflight|Out-String)|ConvertFrom-Json
        if($LASTEXITCODE -ne 0 -or $pre.state -cne 'private_pilot_resource_identity_confirmed' -or $pre.commercial){throw 'Dedicated provider preflight rejected; no role mutation.'}
        if(Test-Path -LiteralPath $target){throw 'Renewal already exists; inspect exact evidence.'}
        [void](New-Item -ItemType Directory -Path $target);$sid=[Security.Principal.WindowsIdentity]::GetCurrent().User.Value
        & icacls.exe $target /inheritance:r /grant:r ('*'+$sid+':(OI)(CI)F') '*S-1-5-18:(OI)(CI)F'|Out-Null
        if($LASTEXITCODE -ne 0){throw 'Protected renewal ACL failed.'}
        $expires=[DateTimeOffset]::UtcNow.ToUnixTimeSeconds()+43100
        foreach($role in $needed){$token=RoleToken;$actor='pilot-'+$Mode+'-'+$role+'-'+[Guid]::NewGuid().ToString('N').Substring(0,12);$sec=ConvertTo-SecureString $token -AsPlainText -Force;try{$creds[$Mode.ToUpperInvariant()+'_'+$role.ToUpperInvariant()+'_TOKEN']=ConvertFrom-SecureString $sec}finally{$sec.Dispose()};$requests+=@{actor=$actor;channel=$Mode;role=$role;digest=RoleDigest $token;expires=$expires};$token=$null}
        $plan=Join-Path $target 'ROLE-PLAN.json';$secret=Join-Path $target 'CREDENTIALS-DPAPI.json';$out=Join-Path $target 'ROLES-PUBLIC.json'
        [IO.File]::WriteAllText($secret,($creds|ConvertTo-Json -Compress),[Text.UTF8Encoding]::new($false));[IO.File]::WriteAllText($plan,($requests|ConvertTo-Json -Depth 5),[Text.UTF8Encoding]::new($false))
        $js=Join-Path $Gateway 'Renew-ReleaseRoles.mjs'
        if(Test-Path -LiteralPath $js){if((Get-FileHash $js).Hash -cne (Get-FileHash $RenewSource).Hash){throw 'Renewal source mismatch.'}}else{[IO.File]::Copy($RenewSource,$js,$false)}
        $raw=(& node $js $cfg $Mode $plan '--confirm-network-release-role-renewal'|Out-String)
        if($LASTEXITCODE -ne 0){throw 'Role renewal rejected or uncertain; preserve evidence, do not retry blindly.'}
        $rp=$raw|ConvertFrom-Json
        if($rp.state -cne 'private_network_release_roles_renewed' -or $rp.channel -cne $Mode -or -not $rp.devices_preserved -or $rp.commercial -or $rp.publication -or @($rp.roles).Count -ne 3){throw 'Renewal receipt mismatch.'}
        [IO.File]::WriteAllText($out,$raw,[Text.UTF8Encoding]::new($false));return $target
    }finally{foreach($k in $names){[Environment]::SetEnvironmentVariable('POS_PRIVATE_PILOT_'+$k,$null,'Process')};$creds.Clear();$token=$null}
}
