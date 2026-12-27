#Requires -Version 5.1
[CmdletBinding()]param([Parameter(Mandatory)][string]$Distribution)
Set-StrictMode -Version Latest;$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -cne 'true'){throw 'isolated CI fixture only'}
$principal=[Security.Principal.WindowsPrincipal]::new([Security.Principal.WindowsIdentity]::GetCurrent())
if(-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)){throw 'CI admin runner required'}
$fixture=Join-Path $env:RUNNER_TEMP ('pos-installer-invalid-'+[guid]::NewGuid().ToString('N'))
[void](New-Item -ItemType Directory -Path $fixture)
$p=$null
try{
    foreach($f in @('Install-POS-GUI.ps1','PosInstallerWizard.psm1')){Copy-Item -LiteralPath (Join-Path $Distribution $f) -Destination $fixture}
    # Deliberately no delivery manifest. The ordinary startup must refuse before
    # showing the wizard, then report nonzero after the message is dismissed.
    $ps=Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
    $info=New-Object Diagnostics.ProcessStartInfo;$info.FileName=$ps;$info.Arguments='-NoProfile -STA -WindowStyle Hidden -ExecutionPolicy RemoteSigned -File "'+(Join-Path $fixture 'Install-POS-GUI.ps1')+'"';$info.UseShellExecute=$false
    $p=[Diagnostics.Process]::Start($info)
    $until=(Get-Date).AddSeconds(45)
    do{
        if($p.HasExited){throw ('installer terminated before displaying refusal: '+$p.ExitCode)}
        $p.Refresh()
        if($p.MainWindowHandle -ne 0 -and $p.MainWindowTitle -ceq 'نظام نقاط البيع'){break}
        Start-Sleep -Milliseconds 250
    }while((Get-Date) -lt $until)
    if($p.MainWindowHandle -eq 0 -or $p.MainWindowTitle -cne 'نظام نقاط البيع'){throw 'startup refusal dialog missing'}
    # Classic Win32 message boxes do not always expose a UI Automation
    # Button on hosted desktops. Match the process, dialog class and full
    # Arabic message using native window text before closing only that dialog.
    Add-Type -TypeDefinition @'
using System;
using System.Text;
using System.Runtime.InteropServices;
public static class PosInstallerRefusalWindow {
    private delegate bool EnumChild(IntPtr hWnd, IntPtr arg);
    [DllImport("user32.dll")] private static extern bool EnumChildWindows(IntPtr parent, EnumChild callback, IntPtr arg);
    [DllImport("user32.dll", CharSet=CharSet.Unicode)] private static extern int GetClassName(IntPtr hWnd, StringBuilder text, int max);
    [DllImport("user32.dll")] private static extern uint GetWindowThreadProcessId(IntPtr hWnd, out uint owner);
    [DllImport("user32.dll", CharSet=CharSet.Unicode)] private static extern IntPtr SendMessageTimeout(IntPtr hWnd, uint msg, IntPtr wParam, StringBuilder lParam, uint flags, uint timeout, out UIntPtr result);
    [DllImport("user32.dll")] private static extern bool PostMessage(IntPtr hWnd, uint msg, IntPtr wParam, IntPtr lParam);
    public static bool Matches(IntPtr dialog, int process, string expected) {
        uint owner; GetWindowThreadProcessId(dialog, out owner);
        var cls = new StringBuilder(128); GetClassName(dialog, cls, cls.Capacity);
        if (owner != process || cls.ToString() != "#32770") return false;
        bool found = false;
        EnumChild callback = delegate(IntPtr child, IntPtr ignored) {
            uint childOwner; GetWindowThreadProcessId(child, out childOwner);
            if (childOwner != owner) return true;
            var text = new StringBuilder(2048); UIntPtr count;
            if (SendMessageTimeout(child, 0x000D, new IntPtr(text.Capacity), text, 2, 1000, out count) != IntPtr.Zero && text.ToString() == expected) { found = true; return false; }
            return true;
        };
        EnumChildWindows(dialog, callback, IntPtr.Zero); return found;
    }
    public static bool Close(IntPtr dialog, int process, string expected) {
        return Matches(dialog, process, expected) && PostMessage(dialog, 0x0010, IntPtr.Zero, IntPtr.Zero);
    }
}
'@
    $expected='حزمة التثبيت ناقصة أو لا تطابق بيانات الإصدار. لا تستخدمها.'
    $until=(Get-Date).AddSeconds(10);$matched=$false
    do{
        $p.Refresh()
        if($p.HasExited){throw 'refusal exited before explicit acknowledgment'}
        $hwnd=$p.MainWindowHandle
        if($p.MainWindowTitle -ceq 'نظام نقاط البيع' -and [PosInstallerRefusalWindow]::Matches($hwnd,$p.Id,$expected)){$matched=$true;break}
        Start-Sleep -Milliseconds 200
    }while((Get-Date) -lt $until)
    if(-not $matched){throw 'exact startup refusal text missing'}
    if(-not [PosInstallerRefusalWindow]::Close($hwnd,$p.Id,$expected)){throw 'could not close exact startup refusal dialog'}
    if(-not $p.WaitForExit(15000)){throw 'startup refusal did not terminate'}
    if($p.ExitCode -ne 21){throw ('startup refusal incorrectly returned '+$p.ExitCode)}
    if(@(Get-ChildItem -LiteralPath $fixture -Force).Count -ne 2){throw 'startup refusal changed fixture'}
    Write-Host 'PASS invalid ordinary installer startup: explicit visible refusal, process exit 21, no setup.'
}finally{
    if($p){if(-not $p.HasExited){$p.Kill()};$p.Dispose()}
    Remove-Item -LiteralPath $fixture -Recurse -Force
}
