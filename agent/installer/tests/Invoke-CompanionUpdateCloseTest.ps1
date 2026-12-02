<#
  Disposable hosted-Windows runtime proof. These unsigned, inert MSI fixtures
  never run the Agent service or install release payloads. -CompileOnly creates
  and inspects the fixture packages without installing or launching anything.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$AgentExe,
    [Parameter(Mandatory)][string]$OutputDirectory,
    [switch]$CompileOnly,
    [switch]$BuildLauncherOnly
)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
if (-not ($CompileOnly -or $BuildLauncherOnly) -and ($env:GITHUB_ACTIONS -ne 'true' -or
    $env:RUNNER_ENVIRONMENT -ne 'github-hosted' -or $env:RUNNER_OS -ne 'Windows')) {
    throw 'Runtime installation is restricted to disposable GitHub-hosted Windows runners.'
}
$agentPath = (Resolve-Path -LiteralPath $AgentExe).Path
$outputPath = [IO.Path]::GetFullPath($OutputDirectory)
if (Test-Path -LiteralPath $outputPath) { throw 'Use a new, owned output directory.' }
[void][IO.Directory]::CreateDirectory($outputPath)
$sourceRoot = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '../..'))
$productPath = Join-Path $sourceRoot 'installer/Product.wxs'
[xml]$product = Get-Content -LiteralPath $productPath -Raw
$manager = [Xml.XmlNamespaceManager]::new($product.NameTable)
$manager.AddNamespace('w', $product.DocumentElement.NamespaceURI)
$close = $product.SelectSingleNode("//w:CustomAction[@Id='CloseCompanionBeforeMaintenance']", $manager)
$closeSequence = $product.SelectSingleNode("//w:Custom[@Action='CloseCompanionBeforeMaintenance']", $manager)
$preCost = $product.SelectSingleNode("//w:CustomAction[@Id='CloseCompanionBeforeCost']", $manager)
$preCostSequence = $product.SelectSingleNode("//w:Custom[@Action='CloseCompanionBeforeCost']", $manager)
$flush = $product.SelectSingleNode('//w:InstallExecute', $manager)
$major = $product.SelectSingleNode('//w:MajorUpgrade', $manager)
if ($null -eq $close -or $null -eq $closeSequence -or $null -eq $preCost -or $null -eq $preCostSequence -or $null -eq $flush -or $null -eq $major -or
    $preCost.ExeCommand -ne '--close-companion-before-cost' -or $preCost.Execute -ne 'immediate' -or
    $preCost.Return -ne 'check' -or $preCostSequence.Sequence -ne '790' -or $preCostSequence.Condition -ne 'NOT UPGRADINGPRODUCTCODE' -or
    $close.ExeCommand -ne '--close-companion-for-update' -or $close.Execute -ne 'deferred' -or
    $close.Impersonate -ne 'no' -or $close.Return -ne 'check' -or $closeSequence.Sequence -ne '1510' -or
    $closeSequence.Condition -ne 'NOT UPGRADINGPRODUCTCODE' -or
    $flush.After -ne 'CloseCompanionBeforeMaintenance' -or $major.Schedule -ne 'afterInstallExecute') {
    throw 'Production lifecycle anchors changed; this fixture must be reviewed again.'
}
$fixtureSource = @'
using EightWest.Agent;
using EightWest.Desktop;
using System;
using System.Diagnostics;
using System.Drawing;
using System.IO;
using System.Linq;
using System.Runtime.InteropServices;
using System.ServiceProcess;
using System.Text;
using System.Threading;
using System.Windows.Forms;

internal static class MaintenanceFixture
{
    [STAThread] static int Main(string[] args)
    {
        try
        {
            if (args.Length == 1 && args[0] == "--preflight")
            { using (var shell = Shell()) Console.WriteLine("ordinary Explorer available: session " + shell.User.Session); return 0; }
            if (args.Length == 1 && args[0] == "--launch-installed")
                return Launch("installed", AppDomain.CurrentDomain.BaseDirectory);
            if (args.Length == 3 && args[0] == "--launch" && args[1] != "installed") return Launch(args[1], args[2]);
            if (args.Length == 3 && args[0] == "--fixture")
            {
                Application.SetUnhandledExceptionMode(UnhandledExceptionMode.ThrowException);
                using (var fixture = new DesktopFixture(args[1], args[2])) Application.Run(fixture);
                return 0;
            }
            if (args.Length == 2 && args[0] == "--service")
            { ServiceBase.Run(new InertService(args[1])); return 0; }
            return 2;
        }
        catch (Exception error)
        {
            Console.Error.WriteLine(error.Message);
            if (args.Length == 1 && args[0] == "--launch-installed")
                File.WriteAllText(Path.Combine(AppDomain.CurrentDomain.BaseDirectory, "launch-error.txt"), error.Message);
            return 3;
        }
    }
    private static CompanionUpdateSession.Target Shell()
    {
        CompanionUpdateSession.Target result = null;
        foreach (var process in Process.GetProcessesByName("explorer"))
        using (process)
        {
            var target = CompanionUpdateSession.Target.Open(process.Id);
            if (target.User.Ordinary && String.Equals(target.Path,
                Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Windows), "explorer.exe"), StringComparison.OrdinalIgnoreCase))
            {
                if (result != null) { target.Dispose(); result.Dispose(); throw new Exception("Ambiguous ordinary Explorer sessions."); }
                result = target;
            }
            else target.Dispose();
        }
        if (result == null) throw new Exception("MISSING PREREQUISITE: hosted runner has no ordinary interactive Explorer token; SYSTEM legacy tray proof cannot run.");
        return result;
    }
    private static int Launch(string mode, string root)
    {
        if (CompanionUpdateSession.CurrentIdentity().User != "S-1-5-18") throw new Exception("Fixture launcher requires MSI SYSTEM actor.");
        var exe = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.ProgramFiles), "8 West IT", "Agent", "Westy", "WestyDesktop.exe");
        using (var shell = Shell())
        {
            IntPtr token = IntPtr.Zero, primary = IntPtr.Zero;
            try
            {
                if (!OpenProcessToken(shell.Handle, 11, out token) || !DuplicateTokenEx(token, 11, IntPtr.Zero, 2, 1, out primary))
                    throw new System.ComponentModel.Win32Exception(Marshal.GetLastWin32Error(), "fixture exact Explorer token");
                var startup = new StartupInfo { cb = Marshal.SizeOf(typeof(StartupInfo)), desktop = @"winsta0\default" };
                ProcessInformation child;
                var arguments = mode == "installed" ? "--background" : "--fixture " + mode + " \"" + root + "\"";
                var command = new StringBuilder("\"" + exe + "\" " + arguments);
                if (!CreateProcessAsUser(primary, exe, command, IntPtr.Zero, IntPtr.Zero, false, 0x08000000,
                    IntPtr.Zero, Path.GetDirectoryName(exe), ref startup, out child))
                    throw new System.ComponentModel.Win32Exception(Marshal.GetLastWin32Error(), "fixture ordinary-user launch");
                CompanionUpdateSession.CloseHandle(child.thread);
                CompanionUpdateSession.CloseHandle(child.process);
                if (mode == "installed")
                {
                    using (var target = CompanionUpdateSession.Target.Open((int)child.pid))
                    {
                        if (!target.User.Same(shell.User) || !String.Equals(target.Path, exe, StringComparison.OrdinalIgnoreCase))
                            throw new Exception("Installed Companion path or identity differs from the retained Explorer.");
                        File.WriteAllLines(Path.Combine(root, "installed.pending"), new[] {
                            target.Pid.ToString(), target.Creation.ToString(), target.User.Session.ToString() });
                        File.Move(Path.Combine(root, "installed.pending"), Path.Combine(root, "installed.txt"));
                    }
                    return 0;
                }
                var watch = Stopwatch.StartNew();
                while (watch.ElapsedMilliseconds < 8000 && !File.Exists(Path.Combine(root, "ready.txt"))) Thread.Sleep(50);
                if (!File.Exists(Path.Combine(root, "ready.txt"))) throw new Exception("Fixture failed to become ready.");
                var ready = File.ReadAllLines(Path.Combine(root, "ready.txt"));
                using (var target = CompanionUpdateSession.Target.Open(Int32.Parse(ready[0])))
                    if (!target.User.Same(shell.User) || target.Creation != Int64.Parse(ready[1])) throw new Exception("Fixture token/creation identity differs from retained Explorer.");
                File.WriteAllText(Path.Combine(root, "delivery.txt"), "SYSTEM->exact ordinary Explorer token\n" + String.Join("\n", ready));
                return 0;
            }
            finally { if (primary != IntPtr.Zero) CompanionUpdateSession.CloseHandle(primary); if (token != IntPtr.Zero) CompanionUpdateSession.CloseHandle(token); }
        }
    }
    private sealed class DesktopFixture : ApplicationContext
    {
        private readonly string root, mode;
        private readonly Stopwatch clock = Stopwatch.StartNew();
        private readonly System.Windows.Forms.Timer timer = new System.Windows.Forms.Timer { Interval = 50 };
        private EventWaitHandle signal;
        private NotifyIcon tray;
        private ContextMenuStrip menu;
        private bool exiting;
        private bool ready;
        private string[] readiness;
        internal DesktopFixture(string kind, string path)
        {
            root = path; mode = kind;
            using (var self = Process.GetCurrentProcess())
            {
                var identity = CompanionUpdateSession.CurrentIdentity();
                if (!identity.Ordinary) throw new Exception("Fixture is not ordinary user.");
                if (mode != "legacy") signal = CompanionUpdateSignal.TryCreate();
                if (mode != "legacy" && signal == null) throw new Exception("Fixture shutdown event unavailable.");
                if (mode == "legacy")
                {
                    menu = new ContextMenuStrip();
                    menu.Items.Add("Open Westy", null, (s,e) => Fail("Open"));
                    menu.Items.Add("Stop computer control", null, (s,e) => Fail("Stop"));
                    menu.Items.Add("Resume computer checks", null, (s,e) => Fail("Resume"));
                    menu.Items.Add("Exit companion", null, (s,e) => Finish("tray"));
                    tray = new NotifyIcon { Icon = SystemIcons.Application, Text = "Westy Companion", ContextMenuStrip = menu, Visible = true };
                }
                readiness = new[] { self.Id.ToString(), self.StartTime.ToUniversalTime().ToFileTimeUtc().ToString(),
                    identity.User, identity.Logon, identity.Authentication.ToString(), identity.Session.ToString(), identity.Integrity.ToString(), identity.Elevated.ToString() };
            }
            timer.Tick += (s,e) => {
                if (!ready && clock.ElapsedMilliseconds >= 200) { File.WriteAllLines(Path.Combine(root, "ready.txt"), readiness); ready = true; }
                if (mode != "stalled" && signal != null && signal.WaitOne(0)) Finish("signal");
                else if (File.Exists(Path.Combine(root, "release.txt"))) Finish("released by test cleanup");
                else if (clock.ElapsedMilliseconds > 65000) Finish("watchdog");
            };
            timer.Start();
        }
        private void Fail(string action) { File.WriteAllText(Path.Combine(root, "wrong-action.txt"), action); Finish("unexpected-action"); }
        private void Finish(string reason)
        {
            if (exiting) return; exiting = true;
            File.WriteAllText(Path.Combine(root, "exit.txt"), reason + "\ncleanup\n" + DateTime.UtcNow.Ticks + "\n"
                + File.ReadAllText(Path.Combine(Path.GetDirectoryName(Application.ExecutablePath), "generation.txt")));
            timer.Stop(); timer.Dispose(); tray?.Dispose(); menu?.Dispose(); signal?.Dispose();
            ExitThread();
        }
    }
    private sealed class InertService : ServiceBase
    {
        private readonly string root;
        internal InertService(string path) { root = path; ServiceName = "EightWestAgent"; CanStop = true; }
        protected override void OnStart(string[] args) { File.AppendAllText(Path.Combine(root, "service.txt"), "start " + DateTime.UtcNow.Ticks + "\n"); }
        protected override void OnStop() { File.AppendAllText(Path.Combine(root, "service.txt"), "stop " + DateTime.UtcNow.Ticks + "\n"); }
        protected override void OnCustomCommand(int command)
        {
            if (command != 128) return;
            var mode = File.ReadAllText(Path.Combine(root, "fixture-case.txt"));
            if (mode != "signal" && mode != "legacy" && mode != "stalled" && mode != "rollback") throw new Exception("Invalid owned case.");
            Launch(mode == "rollback" ? "signal" : mode, Path.Combine(Path.GetDirectoryName(root), mode));
        }
    }
    [StructLayout(LayoutKind.Sequential, CharSet=CharSet.Unicode)] private struct StartupInfo
    { internal int cb; internal string reserved, desktop, title; internal int x,y,cx,cy,charsX,charsY,fill,flags; internal short show,reservedSize; internal IntPtr reservedData,input,output,error; }
    [StructLayout(LayoutKind.Sequential)] private struct ProcessInformation { internal IntPtr process,thread; internal uint pid,threadId; }
    [DllImport("advapi32.dll", SetLastError=true)] private static extern bool OpenProcessToken(IntPtr process, uint access, out IntPtr token);
    [DllImport("advapi32.dll", SetLastError=true)] private static extern bool DuplicateTokenEx(IntPtr existing, uint access, IntPtr security, int impersonation, int type, out IntPtr primary);
    [DllImport("advapi32.dll", CharSet=CharSet.Unicode, SetLastError=true)] private static extern bool CreateProcessAsUser(IntPtr token, string application, StringBuilder command, IntPtr processSecurity, IntPtr threadSecurity, bool inherit, uint flags, IntPtr environment, string directory, ref StartupInfo startup, out ProcessInformation process);
}
'@
$fixtureCs = Join-Path $outputPath 'MaintenanceFixture.cs'
$fixtureExe = Join-Path $outputPath 'bin/Release/net48/MaintenanceFixture.exe'
[IO.File]::WriteAllText($fixtureCs, $fixtureSource)
function Xml-Value([string]$Value) { [Security.SecurityElement]::Escape($Value) }
$fixtureProject = Join-Path $outputPath 'MaintenanceFixture.csproj'
[IO.File]::WriteAllText($fixtureProject, @"
<Project Sdk="Microsoft.NET.Sdk"><PropertyGroup><OutputType>Exe</OutputType><TargetFramework>net48</TargetFramework><LangVersion>latest</LangVersion><PlatformTarget>x64</PlatformTarget></PropertyGroup>
<ItemGroup><Reference Include="System.Windows.Forms"/><Reference Include="System.Drawing"/><Reference Include="System.ServiceProcess"/>
<Compile Include="$(Xml-Value (Join-Path $sourceRoot 'EightWestAgent/CompanionUpdateSession.cs'))" Link="CompanionUpdateSession.cs"/>
<Compile Include="$(Xml-Value (Join-Path $sourceRoot 'EightWestAgent/CompanionUpdatePreflight.cs'))" Link="CompanionUpdatePreflight.cs"/>
<Compile Include="$(Xml-Value (Join-Path $sourceRoot 'EightWestAgent/CompanionUpdateShutdown.cs'))" Link="CompanionUpdateShutdown.cs"/>
<Compile Include="$(Xml-Value (Join-Path $sourceRoot 'EightWestAgent/CompanionUpdateTray.cs'))" Link="CompanionUpdateTray.cs"/>
<Compile Include="$(Xml-Value (Join-Path $sourceRoot 'WestyDesktop/CompanionUpdateSignal.cs'))" Link="CompanionUpdateSignal.cs"/>
<PackageReference Include="Microsoft.NETFramework.ReferenceAssemblies" Version="1.0.3" PrivateAssets="all"/></ItemGroup></Project>
"@)
& dotnet build $fixtureProject -c Release --nologo
if ($LASTEXITCODE -ne 0) { throw 'Maintenance fixture compilation failed.' }
if ($BuildLauncherOnly) { return }
if (-not $CompileOnly) {
    if (Test-Path -LiteralPath (Join-Path $env:ProgramFiles '8 West IT/Agent')) { throw 'Refusing an existing Agent installation.' }
    if (Get-Service -Name EightWestAgent -ErrorAction SilentlyContinue) { throw 'Refusing an existing Agent service.' }
    & $fixtureExe --preflight
    if ($LASTEXITCODE -ne 0) { throw 'Ordinary interactive Explorer prerequisite missing; runtime proof was not performed.' }
}
$upgradeCode = [guid]::NewGuid().ToString('B')
$baselineCode = [guid]::NewGuid().ToString('B')
$caseCode = [guid]::NewGuid().ToString('B')
$componentCodes = 1..3 | ForEach-Object { [guid]::NewGuid().ToString('B') }
$paths = @{}
foreach ($case in @('baseline', 'signal', 'legacy', 'stalled', 'rollback')) {
    $caseRoot = Join-Path $outputPath $case
    [void][IO.Directory]::CreateDirectory($caseRoot)
    # The exact existing interactive user needs receipt access; these contain no secrets.
    if (-not $CompileOnly) {
        $acl = Get-Acl -LiteralPath $caseRoot
        $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new([Security.Principal.SecurityIdentifier]::new('S-1-5-4'), 'Modify', 'ContainerInherit,ObjectInherit', 'None', 'Allow'))
        Set-Acl -LiteralPath $caseRoot -AclObject $acl
    }
    $generation = Join-Path $caseRoot 'generation.txt'
    [IO.File]::WriteAllText($generation, $(if ($case -eq 'baseline') { 'old' } else { 'new' }))
    $version = if ($case -eq 'baseline') { '1.0.0' } else { '2.0.0' }
    $code = if ($case -eq 'baseline') { $baselineCode } else { $caseCode }
    $launchMode = if ($case -eq 'rollback') { 'signal' } else { $case }
    $launchDefinition = ''
    $launchSequence = ''
    $failureDefinition = ''
    $failureSequence = ''
    if ($case -eq 'rollback') {
        $failureDefinition = '<CustomAction Id="FixtureRollbackAfterRemove" Error="Owned test failure after old-product removal."/>'
        $failureSequence = '<Custom Action="FixtureRollbackAfterRemove" After="RemoveExistingProducts" Condition="WIX_UPGRADE_DETECTED"/>'
    }
    $wxs = @"
<Wix xmlns="http://wixtoolset.org/schemas/v4/wxs">
 <Package Name="Owned Companion maintenance fixture" Manufacturer="8 West test fixture" Version="$version" ProductCode="$code" UpgradeCode="$upgradeCode" Scope="perMachine">
  <MajorUpgrade DowngradeErrorMessage="Fixture downgrade" Schedule="afterInstallExecute"/>
  <MediaTemplate EmbedCab="yes"/>
  <StandardDirectory Id="ProgramFiles64Folder"><Directory Id="VendorDir" Name="8 West IT"><Directory Id="INSTALLDIR" Name="Agent">
   <Component Id="FixtureService" Guid="$($componentCodes[0])"><File Id="FixtureServiceExe" Source="$(Xml-Value $fixtureExe)" Name="EightWestAgent.exe" KeyPath="yes"/>
    <ServiceInstall Id="FixtureServiceInstall" Name="EightWestAgent" DisplayName="Owned inert maintenance fixture" Type="ownProcess" Start="auto" ErrorControl="normal" Account="LocalSystem" Arguments="--service &quot;$(Xml-Value (Join-Path $outputPath 'baseline'))&quot;"/>
    <ServiceControl Id="FixtureServiceControl" Name="EightWestAgent" Start="install" Stop="both" Remove="uninstall" Wait="yes"/>
   </Component>
   <Directory Id="WestyDir" Name="Westy"><Component Id="FixtureDesktop" Guid="$($componentCodes[1])"><File Id="FixtureDesktopExe" Source="$(Xml-Value $fixtureExe)" Name="WestyDesktop.exe" KeyPath="yes"/></Component>
    <Component Id="Generation" Guid="$($componentCodes[2])"><File Id="GenerationFile" Source="$(Xml-Value $generation)" Name="generation.txt" KeyPath="yes"/></Component>
   </Directory>
  </Directory></Directory></StandardDirectory>
  <Feature Id="Fixture" Title="Owned inert fixture" Level="1"><ComponentRef Id="FixtureService"/><ComponentRef Id="FixtureDesktop"/><ComponentRef Id="Generation"/></Feature>
  <Binary Id="CompanionUpdateHelper" SourceFile="$(Xml-Value $agentPath)"/>
  $($close.OuterXml)
  $($preCost.OuterXml)
  $launchDefinition
  $failureDefinition
  <InstallExecuteSequence>$($preCostSequence.OuterXml) $launchSequence $($closeSequence.OuterXml) $($flush.OuterXml) $failureSequence</InstallExecuteSequence>
 </Package>
</Wix>
"@
    $source = Join-Path $caseRoot 'fixture.wxs'
    $msi = Join-Path $caseRoot 'fixture.msi'
    [IO.File]::WriteAllText($source, $wxs)
    & wix build $source -arch x64 -o $msi
    if ($LASTEXITCODE -ne 0) { throw "Fixture MSI build failed: $case" }
    $installer = New-Object -ComObject WindowsInstaller.Installer
    $database = $installer.OpenDatabase($msi, 0)
    $view = $database.OpenView('SELECT `Action`, `Sequence` FROM `InstallExecuteSequence` ORDER BY `Sequence`')
    $view.Execute()
    $sequences = @{}
    while ($record = $view.Fetch()) {
        $action = $record.StringData(1)
        if ($sequences.ContainsKey($action)) { throw "Duplicate fixture action: $action" }
        $sequences[$action] = $record.IntegerData(2)
        [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($record)
    }
    $view.Close()
    $orderedActions = @('CloseCompanionBeforeCost', 'CostInitialize', 'FileCost', 'CostFinalize', 'InstallValidate', 'InstallInitialize', 'CloseCompanionBeforeMaintenance', 'InstallExecute', 'RemoveExistingProducts', 'ProcessComponents', 'StopServices', 'DeleteServices', 'RemoveFiles', 'InstallFiles', 'InstallFinalize')
    for ($i = 1; $i -lt $orderedActions.Count; $i++) {
        if (-not $sequences.ContainsKey($orderedActions[$i]) -or $sequences[$orderedActions[$i - 1]] -ge $sequences[$orderedActions[$i]]) {
            throw "Compiled fixture execution sequence differs: $case"
        }
    }
    [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($view)
    $view = $database.OpenView('SELECT `Type`, `Source`, `Target` FROM `CustomAction` WHERE `Action`=''CloseCompanionBeforeCost''')
    $view.Execute()
    $record = $view.Fetch()
    if ($null -eq $record -or $record.IntegerData(1) -ne 2 -or $record.StringData(2) -ne 'CompanionUpdateHelper' -or $record.StringData(3) -ne '--close-companion-before-cost') { throw 'Fixture pre-cost action differs from checked immediate production helper.' }
    [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($record)
    $view.Close()
    [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($view)
    $view = $database.OpenView('SELECT `Type`, `Source`, `Target` FROM `CustomAction` WHERE `Action`=''CloseCompanionBeforeMaintenance''')
    $view.Execute()
    $record = $view.Fetch()
    if ($null -eq $record -or $record.IntegerData(1) -ne 3074 -or
        $record.StringData(2) -ne 'CompanionUpdateHelper' -or $record.StringData(3) -ne '--close-companion-for-update') {
        throw 'Fixture does not execute the production SYSTEM deferred helper.'
    }
    [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($record)
    $view.Close()
    [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($view)
    $view = $database.OpenView('SELECT `Data` FROM `Binary` WHERE `Name`=''CompanionUpdateHelper''')
    $view.Execute()
    $record = $view.Fetch()
    if ($null -eq $record) { throw 'Production helper Binary is missing.' }
    $embedded = Join-Path $caseRoot 'embedded-production-helper.exe'
    $stream = [IO.File]::Open($embedded, 'CreateNew', 'Write', 'None')
    try {
        do {
            $chunk = [string]$record.ReadStream(1, 65536, 1)
            if ($chunk.Length) {
                $bytes = [Text.Encoding]::GetEncoding(28591).GetBytes($chunk)
                $stream.Write($bytes, 0, $bytes.Length)
            }
        } while ($chunk.Length)
    }
    finally { $stream.Dispose() }
    [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($record)
    $view.Close()
    if ((Get-FileHash -LiteralPath $embedded -Algorithm SHA256).Hash -ne (Get-FileHash -LiteralPath $agentPath -Algorithm SHA256).Hash) {
        throw 'Compiled fixture helper bytes differ from the actual built Agent EXE.'
    }
    foreach ($com in @($view, $database, $installer)) { [void][Runtime.InteropServices.Marshal]::FinalReleaseComObject($com) }
    $paths[$case] = $msi
}
if ($CompileOnly) { Write-Host 'Fixture compilation only passed; no SYSTEM, installation, delivery or rollback proof performed.'; exit 0 }
function Invoke-OwnedMsi([string[]]$Arguments, [string]$Log, [int[]]$Expected) {
    $process = Start-Process -FilePath (Join-Path $env:WINDIR 'System32/msiexec.exe') -ArgumentList ($Arguments + @('/qn', '/norestart', '/l*v', ('"' + $Log + '"'))) -PassThru -WindowStyle Hidden
    if (-not $process.WaitForExit(120000)) { throw 'Owned MSI result is unknown after 120 seconds; do not replay or force terminate it.' }
    if ($process.ExitCode -notin $Expected) { throw "Owned MSI returned $($process.ExitCode); inspect $Log" }
    return $process.ExitCode
}
function Assert-OldState {
    $installed = Join-Path $env:ProgramFiles '8 West IT/Agent/Westy/generation.txt'
    if ((Get-Content -LiteralPath $installed -Raw) -ne 'old') { throw 'Old file bytes were not retained/restored.' }
    if ((Get-Service -Name EightWestAgent).Status -ne 'Running') { throw 'Old inert service was not retained/restored.' }
    $installer = New-Object -ComObject WindowsInstaller.Installer
    $state = $installer.GetType().InvokeMember('ProductState', 'GetProperty', $null, $installer, @($baselineCode))
    if ($state -ne 5) { throw 'Old product registration was not retained/restored.' }
}
function Release-OwnedFixture([string]$Root) {
    if (-not (Test-Path -LiteralPath (Join-Path $Root 'ready.txt'))) { return }
    [IO.File]::WriteAllText((Join-Path $Root 'release.txt'), 'test cleanup')
    $ready = Get-Content -LiteralPath (Join-Path $Root 'ready.txt')
    $child = Get-Process -Id ([int]$ready[0]) -ErrorAction SilentlyContinue
    if ($null -ne $child -and $child.StartTime.ToUniversalTime().ToFileTimeUtc() -eq [long]$ready[1] -and -not $child.WaitForExit(10000)) {
        throw 'Owned fixture did not cleanly exit; installation cleanup is held. No force termination.'
    }
}
$activeCase = $null
$unknownMsi = $false
try {
    foreach ($case in @('signal', 'legacy', 'stalled', 'rollback')) {
        $activeCase = Join-Path $outputPath $case
        [void](Invoke-OwnedMsi @('/i', ('"' + $paths.baseline + '"')) (Join-Path $activeCase 'baseline-install.log') @(0))
        Assert-OldState
        # The already-installed OWN inert SYSTEM service starts the user fixture
        # before the upgrade invokes any costing/validation action.
        [IO.File]::WriteAllText((Join-Path $outputPath 'baseline/fixture-case.txt'), $case)
        & (Join-Path $env:WINDIR 'System32/sc.exe') control EightWestAgent 128 | Out-Null
        if ($LASTEXITCODE -ne 0) { throw 'Owned fixture launch control failed.' }
        $readyClock = [Diagnostics.Stopwatch]::StartNew()
        while ($readyClock.ElapsedMilliseconds -lt 10000 -and -not (Test-Path -LiteralPath (Join-Path $activeCase 'delivery.txt'))) { Start-Sleep -Milliseconds 50 }
        if (-not (Test-Path -LiteralPath (Join-Path $activeCase 'delivery.txt'))) { throw 'Pre-cost owned user fixture did not become ready.' }
        $log = Join-Path $activeCase 'upgrade.log'
        $expected = if ($case -in @('stalled', 'rollback')) { @(1603) } else { @(0) }
        $result = Invoke-OwnedMsi @('/i', ('"' + $paths[$case] + '"')) $log $expected
        if (-not (Test-Path -LiteralPath (Join-Path $activeCase 'delivery.txt'))) { throw 'SYSTEM-to-exact-user launch receipt missing.' }
        $text = Get-Content -LiteralPath $log -Raw
        $executions = [regex]::Matches($text, 'Executing op: CustomActionSchedule\(Action=CloseCompanionBeforeMaintenance,').Count
        $expectedExecutions = if ($case -eq 'stalled') { 0 } else { 1 }
        if ($executions -ne $expectedExecutions) { throw "Deferred close executed $executions times; expected $expectedExecutions after pre-cost result/nested skip." }
        $closePosition = $text.IndexOf('Executing op: CustomActionSchedule(Action=CloseCompanionBeforeMaintenance,', [StringComparison]::Ordinal)
        $remove = [regex]::Match($text, '(?m)^Action start [^\r\n]*: RemoveExistingProducts\.')
        if ($case -eq 'stalled') {
            Assert-OldState
            if ($text -match '(?m)^Action start [^\r\n]*: CostInitialize\.') { throw 'Costing ran after pre-cost close failure.' }
            if ($remove.Success) { throw 'Old removal ran after close failure.' }
        }
        else {
            if (-not $remove.Success -or $remove.Index -le $closePosition) { throw 'Runtime log does not prove close execution before old-product removal.' }
            $receipt = Get-Content -LiteralPath (Join-Path $activeCase 'exit.txt')
            $reason = if ($case -eq 'legacy') { 'tray' } else { 'signal' }
            if ($receipt[0] -ne $reason -or $receipt[1] -ne 'cleanup' -or $receipt[3] -ne 'old') { throw 'Exact close did not perform normal cleanup before old files changed.' }
            $stopLines = @(Get-Content -LiteralPath (Join-Path $outputPath 'baseline/service.txt') | Where-Object { $_ -match '^stop ' })
            if (-not $stopLines -or [long]($stopLines[-1] -split ' ')[1] -lt [long]$receipt[2]) { throw 'Old service stopped before confirmed Companion cleanup.' }
            if ($case -eq 'rollback') { Assert-OldState }
            elseif ((Get-Content -LiteralPath (Join-Path $env:ProgramFiles '8 West IT/Agent/Westy/generation.txt') -Raw) -ne 'new') { throw 'Successful update did not replace the fixture payload.' }
        }
        Release-OwnedFixture $activeCase
        $removeCode = if ($result -eq 0) { $caseCode } else { $baselineCode }
        [void](Invoke-OwnedMsi @('/x', $removeCode) (Join-Path $activeCase 'cleanup.log') @(0))
        if (Get-Service -Name EightWestAgent -ErrorAction SilentlyContinue) { throw 'Owned inert service remained after uninstall.' }
        Write-Host "PASS ${case}: actual SYSTEM actor, exact user token, early close/failure/rollback and nested skip checks."
        $activeCase = $null
    }
    [IO.File]::WriteAllText((Join-Path $outputPath 'runtime-proof.txt'), 'PASS signal, legacy exact-user delivery, stalled old-state retention, later rollback, nested old-uninstall skip.')
}
catch {
    if ($_.Exception.Message -like '*result is unknown*') { $unknownMsi = $true }
    throw
}
finally {
    if ($activeCase -and -not $unknownMsi) {
        Release-OwnedFixture $activeCase
        # Attempt only registered products owned by this invocation, after known
        # completion. Never query/modify unrelated product codes or replay timeout.
        foreach ($code in @($caseCode, $baselineCode)) {
            $installer = New-Object -ComObject WindowsInstaller.Installer
            $state = $installer.GetType().InvokeMember('ProductState', 'GetProperty', $null, $installer, @($code))
            if ($state -eq 5) { [void](Invoke-OwnedMsi @('/x', $code) (Join-Path $activeCase ('recovery-' + $code.Trim('{}') + '.log')) @(0)) }
        }
    }
}
