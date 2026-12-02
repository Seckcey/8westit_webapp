# Helpers for the disposable runner only. The ledger contains versions, counts and timestamps.
function Lookup([string]$Name) {
    try { return $folder.GetTask($Name) }
    catch { if ($_.Exception.GetBaseException().HResult -ne -2147024894) { throw }; return $null }
}
function TaskEvents([datetime]$Since, [string]$Name, [int[]]$Ids) {
    try { $records = Get-WinEvent -FilterHashtable @{ LogName=$proofLog; StartTime=$Since; Id=$Ids } -ErrorAction Stop }
    catch { if ($_.FullyQualifiedErrorId -like 'NoMatchingEventsFound*') { return }; throw }
    foreach ($r in $records) {
        $eventXml = [xml]$r.ToXml()
        if (@($eventXml.Event.EventData.Data | Where-Object { $_.Name -eq 'TaskName' -and $_.'#text' -ceq "\$Name" }).Count) { $r.Id }
    }
}
function Phase([string]$Name) {
    $tmp = Join-Path $root 'phase.tmp'
    [IO.File]::WriteAllText($tmp, $Name, [Text.Encoding]::ASCII)
    [IO.File]::Move($tmp, (Join-Path $root 'phase'), $true)
}
function Events([string]$Stage, [string]$Kind) {
    $path = Join-Path $root 'events.jsonl'
    if (![IO.File]::Exists($path)) { return }
    $stream = [IO.File]::Open($path, 'Open', 'Read', 'ReadWrite')
    $reader = [IO.StreamReader]::new($stream)
    try {
        while ($null -ne ($line = $reader.ReadLine())) {
            if (!$line.EndsWith('}')) { continue }
            $entry = $line | ConvertFrom-Json
            if ($entry.phase -ceq $Stage -and $entry.kind -ceq $Kind) { $entry }
        }
    } finally { $reader.Dispose() }
}
function Wait-For([string]$Description, [scriptblock]$Check, [int]$Seconds = 180) {
    $timer = [Diagnostics.Stopwatch]::StartNew()
    do {
        if ($watch.Failure) { throw $watch.Failure }
        if (& $Check) { return }
        Start-Sleep -Milliseconds 400
    } while ($timer.Elapsed.TotalSeconds -lt $Seconds)
    throw "Timed out waiting for $Description."
}
function State { if ([IO.File]::Exists($statePath)) { Get-Content -LiteralPath $statePath -Raw | ConvertFrom-Json } }
function Dirs { if ([IO.Directory]::Exists($cache)) { Get-ChildItem -LiteralPath $cache -Directory } }
function Beat([string]$Stage, [string]$Version) { @(Events $Stage heartbeat | Where-Object version -ceq $Version).Count -gt 0 }
function IsRunning { (Get-Service EightWestAgent).Status -eq 'Running' }
function Receipt([string]$Target) {
    $s = State
    if (!$s -or $s.LastUpdateAttemptVersion -cne $Target) { return }
    $stamp = $s.LastUpdateAttemptAtUtc
    $when = if ($stamp -is [datetime]) { $stamp.ToUniversalTime().Ticks } else { [datetimeoffset]::Parse($stamp).UtcTicks }
    $file = Join-Path $vendor "Agent/UpdateResults/msi-$Target-$when.exit"
    if ([IO.File]::Exists($file)) { return [int]([IO.File]::ReadAllText($file).Trim()) }
}
function Msi([string[]]$Arguments) {
    $p = Start-Process msiexec.exe -ArgumentList $Arguments -WindowStyle Hidden -Wait -PassThru
    if ($p.ExitCode -ne 0) { throw "Fixture installation or removal returned $($p.ExitCode)." }
}
function Install-A {
    Msi @('/i',('"{0}"' -f (Join-Path $root 'baseline.msi')),'/qn','/norestart',"PORTAL=https://127.0.0.1:$port","ENROLLKEY=$enrollment")
    $script:installed = $true
}
function Remove-Product {
    if (!$script:installed) { return }
    $installer = New-Object -ComObject WindowsInstaller.Installer
    try { $products = @($installer.RelatedProducts('{7B3F2A14-9C6E-4D2B-AE51-8F0C2D6A1E90}')) }
    finally { [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($installer) }
    if ($products.Count -ne 1 -or $products[0] -notmatch '^\{[A-Fa-f0-9-]{36}\}$') { throw 'Unexpected installed product count.' }
    Msi @('/x',$products[0],'/qn','/norestart')
    $script:installed = $false
    if (Get-Service EightWestAgent -ErrorAction SilentlyContinue) { throw 'The fixture service still exists.' }
}
function Fresh-Data {
    Remove-Product
    # The fixture verified this exact directory was absent before its first installation.
    $parent = [IO.Path]::GetFullPath($env:ProgramData).TrimEnd('\')
    $archive = [IO.Path]::GetFullPath((Join-Path $parent ('milepost-updater-test-' + [guid]::NewGuid().ToString('N'))))
    if ([IO.Path]::GetDirectoryName($vendor) -ine $parent -or [IO.Path]::GetFileName($vendor) -cne '8WestIT' -or
        [IO.Path]::GetDirectoryName($archive) -ine $parent -or (Test-Path -LiteralPath $archive)) { throw 'Unexpected trial directory.' }
    if ([IO.Directory]::Exists($vendor)) { [IO.Directory]::Move($vendor, $archive) }
}
function Assert-Task($Task, [string[]]$Commands, [string[]]$Arguments) {
    $xml = [xml]$Task.Xml
    $ns = [Xml.XmlNamespaceManager]::new($xml.NameTable)
    $ns.AddNamespace('t','http://schemas.microsoft.com/windows/2004/02/mit/task')
    $actions = $xml.SelectNodes('/t:Task/t:Actions/*',$ns)
    if ($actions.Count -ne $Commands.Count -or $xml.SelectSingleNode('/t:Task/t:Triggers/*',$ns)) { throw 'Unexpected action or trigger.' }
    for ($i=0; $i -lt $actions.Count; $i++) {
        if ($actions[$i].LocalName -cne 'Exec' -or $actions[$i].Command -ine (Join-Path ([Environment]::SystemDirectory) $Commands[$i]) -or
            $actions[$i].Arguments -cne $Arguments[$i]) { throw 'Registered action does not match the expected command and arguments.' }
    }
    $p = $xml.Task.Principals.Principal
    $settings = $Task.Definition.Settings
    if ($p.UserId -notin 'S-1-5-18','SYSTEM' -or $p.RunLevel -ne 'HighestAvailable' -or $settings.ExecutionTimeLimit -ne 'PT1H' -or
        !$settings.AllowDemandStart) { throw 'The task principal, demand setting or runtime limit changed.' }
    foreach ($k in 'DisallowStartIfOnBatteries','StopIfGoingOnBatteries','RunOnlyIfIdle','RunOnlyIfNetworkAvailable') {
        if ($settings.$k) { throw "Task condition $k is on." }
    }
    $sd = [Security.AccessControl.RawSecurityDescriptor]::new($Task.GetSecurityDescriptor(4))
    $ids = @($sd.DiscretionaryAcl | ForEach-Object {
        if ($_.AceType -ne 'AccessAllowed') { throw 'Unexpected task access rule.' }
        $_.SecurityIdentifier.Value
    } | Sort-Object -Unique)
    if ($ids.Count -ne 2 -or 'S-1-5-18' -notin $ids -or 'S-1-5-32-544' -notin $ids) { throw 'Unexpected task access.' }
}
Add-Type -TypeDefinition @'
using System;
using System.IO;
public sealed class UpdaterFileWitness : IDisposable {
    readonly FileSystemWatcher watcher;
    readonly string prefix;
    public volatile string Failure;
    public UpdaterFileWitness(string parent, string vendor) {
        prefix = vendor + Path.DirectorySeparatorChar;
        watcher = new FileSystemWatcher(parent);
        watcher.NotifyFilter = NotifyFilters.FileName;
        watcher.InternalBufferSize = 65536;
        watcher.IncludeSubdirectories = true;
        watcher.Created += (s,e) => Inspect(e.FullPath);
        watcher.Renamed += (s,e) => Inspect(e.FullPath);
        watcher.Error += (s,e) => Failure = "File creation evidence was lost.";
        watcher.EnableRaisingEvents = true;
    }
    void Inspect(string path) {
        if (path.StartsWith(prefix, StringComparison.OrdinalIgnoreCase) &&
            (path.EndsWith(".cmd",StringComparison.OrdinalIgnoreCase) || path.EndsWith(".xml",StringComparison.OrdinalIgnoreCase)))
            Failure = "A command or task definition file appeared: " + Path.GetFileName(path);
    }
    public void Dispose() { watcher.Dispose(); }
}
'@
