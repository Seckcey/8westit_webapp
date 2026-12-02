# Pure table/listing checks and task-owned synthetic files. Optional read-only actual MSI proof.
[CmdletBinding()]
param([string]$MsiPath, [Alias('CandidateRoot')][string]$FrozenCandidateRoot)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
. (Join-Path $PSScriptRoot 'New-PrivateAcceptanceReceipt.ps1')
$script:Count=0
function Check([string]$Name,[scriptblock]$Body) { & $Body; $script:Count++; Write-Host ('PASS '+$Name) }
function Refuses([scriptblock]$Body) { $refused=$false;try {& $Body | Out-Null}catch{$refused=$true};if(!$refused){throw 'Expected refusal did not occur.'} }
$order=@('EightWestAgentExe','SharpSnmpLibDll','RustDeskSetup','CuaRuntimeLicense','CuaRuntimeNotice',
        'CodexRuntimeLicense','CodexRuntimeNotice','WestyWebViewCore','WestyWebViewForms','WestyWebViewLoader','WestyDesktopExe','WestyDesktopConfig')
$names=@('EightWestAgent.exe','SharpSnmpLib.dll','rustdesk-setup.exe','CUA-LICENSE.txt','CUA-NOTICE.txt','LICENSE','NOTICE',
    'Microsoft.Web.WebView2.Core.dll','Microsoft.Web.WebView2.WinForms.dll','WebView2Loader.dll','WestyDesktop.exe','WestyDesktop.exe.config')
$build=@{};for($i=0;$i -lt 12;$i++){$build[$order[$i]]=[pscustomobject]@{Name=$names[$i];Length=(100+$i)}}
function Model {
    [pscustomobject]@{
        WordCount='2'
        Tables=@('Property','Upgrade','LaunchCondition','Media','RegLocator','AppSearch','Signature','CustomAction','Binary','Feature','Icon',
        'Directory','File','CreateFolder','Wix4RemoveFolderEx','RemoveFile','Wix4ServiceConfig','ServiceInstall','ServiceControl','Component',
        'MsiLockPermissionsEx','Registry','Shortcut','FeatureComponents','AdminUISequence','AdminExecuteSequence','AdvtExecuteSequence',
        'InstallUISequence','InstallExecuteSequence','MsiFileHash','_Validation')
        Media=@([pscustomobject]@{Values=@('1','12','#core.cab','','')})
        Files=@(for($i=0;$i -lt 12;$i++){[pscustomobject]@{Values=@($order[$i],$names[$i],(100+$i).ToString(),($i+1).ToString(),'512')}})
        Streams=@(@('core.cab','Binary.CompanionUpdateHelper','Icon.WestyDesktop.exe','Binary.Wix4UtilCA_X64',([string][char]5+'SummaryInformation')) | ForEach-Object {[pscustomobject]@{Values=@($_)}})
    }
}
Check 'actual frozen one-cabinet table layout accepts exact unsigned structure' { Assert-PrivateMsiModel (Model) $build }
Check 'known paired Windows Installer signature metadata accepts without becoming payload' {
    $m=Model;$m.Streams+=@([pscustomobject]@{Values=@([string][char]5+'DigitalSignature')},[pscustomobject]@{Values=@([string][char]5+'MsiDigitalSignatureEx')})
    Assert-PrivateMsiModel $m $build
}
foreach($case in @('extra_table','extra_media','missing_media','external_cab','traversal_cab','duplicate_cab','changed_boundary','duplicate_disk','source','volume','uncompressed','extra_file','missing_file','duplicate_file','case','filename','size','sequence','attributes','extra_stream','missing_stream','half_signature','fake_signature','control_file_id','control_filename','control_sequence')) {
    Check ('MSI model refuses '+$case) {
        $m=Model
        switch($case){
            extra_table {$m.Tables+='Unexpected'}
            extra_media {$m.Media+=@($m.Media[0])} missing_media {$m.Media=@()}
            external_cab {$m.Media[0].Values[2]='cab1.cab'} traversal_cab {$m.Media[0].Values[2]='#../cab1.cab'}
            duplicate_cab {$m.Media+=@($m.Media[0])} changed_boundary {$m.Media[0].Values[1]='6'}
            duplicate_disk {$m.Media[0].Values[0]='2'} source {$m.Media[0].Values[4]='External'} volume {$m.Media[0].Values[3]='Disk'}
            uncompressed {$m.WordCount='0'} extra_file {$m.Files+=@($m.Files[0])} missing_file {$m.Files=@($m.Files[0..9])}
            duplicate_file {$m.Files[1].Values[0]=$m.Files[0].Values[0]} case {$m.Files[0].Values[0]='eightwestagentexe'}
            filename {$m.Files[0].Values[1]='Other.exe'} size {$m.Files[0].Values[2]='101'} sequence {$m.Files[0].Values[3]='2'}
            attributes {$m.Files[0].Values[4]='8192'} extra_stream {$m.Streams+=@([pscustomobject]@{Values=@('extra.cab')})}
            missing_stream {$m.Streams=@($m.Streams[0..3])}
            half_signature {$m.Streams+=@([pscustomobject]@{Values=@([string][char]5+'DigitalSignature')})}
            fake_signature {$m.Streams+=@([pscustomobject]@{Values=@('DigitalSignature')},[pscustomobject]@{Values=@('MsiDigitalSignatureEx')})}
            control_file_id {$m.Files[0].Values[0]=[string][char]5+$m.Files[0].Values[0]}
            control_filename {$m.Files[0].Values[1]=[string][char]5+$m.Files[0].Values[1]}
            control_sequence {$m.Files[0].Values[3]=[string][char]5+$m.Files[0].Values[3]}
        }
        Refuses {Assert-PrivateMsiModel $m $build}
    }
}
function Listing([string]$Type='Cab') {
    @('7-Zip synthetic header',('Type = '+$Type),'Volumes = 1','Volume Index = 0','----------',
        'Path = EightWestAgentExe','Size = 100','Attributes = A','',
        'Path = SharpSnmpLibDll','Size = 101','Attributes = A')
}
$expected=@{EightWestAgentExe=100;SharpSnmpLibDll=101}
Check 'strict cabinet listing accepts flat exact payload before extraction' {
    $rows=@(ConvertFrom-PrivateArchiveList (Listing) 'Cab');Assert-PrivateArchiveFiles $rows $expected $true
}
Check 'real Compound listing permits an empty final metadata value without trimming its syntax' {
    $rows=@(ConvertFrom-PrivateArchiveList @('Type = Compound','----------','Path = !File','Size = 220','Created = ','Modified = ','') 'Compound')
    Assert-PrivateArchiveFiles $rows @{'!File'=220} $false
}
foreach($case in @('type','spanned','volume_index','duplicate_field','extra','missing','duplicate','traversal','nested','case','directory','size','huge_size')) {
    Check ('archive listing refuses '+$case) {
        $lines=Listing
        switch($case){
            type {$lines[1]='Type = Zip'} spanned {$lines[2]='Volumes = 2'} volume_index {$lines[3]='Volume Index = 1'}
            duplicate_field {$lines+=@('Path = SharpSnmpLibDll')}
            extra {$lines+=@('','Path = Unexpected','Size = 1','Attributes = A')}
            missing {$lines=$lines[0..7]}
            duplicate {$lines[9]='Path = EightWestAgentExe'} traversal {$lines[5]='Path = ../EightWestAgentExe'}
            nested {$lines[5]='Path = nested/EightWestAgentExe'} case {$lines[5]='Path = eightwestagentexe'}
            directory {$lines[7]='Attributes = D'} size {$lines[6]='Size = 101'} huge_size {$lines[6]='Size = 999999999999999999999999999'}
        }
        Refuses {$rows=@(ConvertFrom-PrivateArchiveList $lines 'Cab');Assert-PrivateArchiveFiles $rows $expected $true}
    }
}
$fixture=Join-Path ([IO.Path]::GetTempPath()) ('private-msi-proof-tests-'+[Guid]::NewGuid().ToString('N'))
$null=New-Item -ItemType Directory -Path $fixture
$source=Join-Path $fixture 'source';$output=Join-Path $fixture 'output'
$null=New-Item -ItemType Directory -Path $source;$null=New-Item -ItemType Directory -Path $output
$payload=@{};$sizes=@{}
for($i=0;$i -lt 12;$i++){
    $path=Join-Path $source $names[$i];$bytes=[Text.Encoding]::UTF8.GetBytes('synthetic-'+$i)
    [IO.File]::WriteAllBytes($path,$bytes);[IO.File]::WriteAllBytes((Join-Path $output $order[$i]),$bytes)
    $payload[$order[$i]]=$path;$sizes[$order[$i]]=$bytes.Length
}
Check 'actual regular synthetic files produce twelve independently measured hash proofs' {
    $files=@(Assert-PrivateExtractedFiles $output $sizes)
    if(@(Get-PrivatePackagedProof $payload $files).Count -ne 12){throw 'Proof count'}
}
Check 'same-length mutated packaged bytes refuse actual production hash helper' {
    $path=Join-Path $output $order[0];$bytes=[IO.File]::ReadAllBytes($path);$changed=$bytes.Clone();$changed[0]=0
    [IO.File]::WriteAllBytes($path,$changed)
    try{Refuses {Get-PrivatePackagedProof $payload @(Get-ChildItem -LiteralPath $output)}}finally{[IO.File]::WriteAllBytes($path,$bytes)}
}
Check 'duplicate and missing extracted file handles refuse' {
    $files=@(Get-ChildItem -LiteralPath $output)
    Refuses {Get-PrivatePackagedProof $payload @($files+$files[0])}
    Refuses {Get-PrivatePackagedProof $payload @($files[0..9])}
}
Check 'unexpected directory and extra extracted file refuse' {
    $extra=Join-Path $fixture 'extra';$null=New-Item -ItemType Directory -Path $extra
    $null=New-Item -ItemType Directory -Path (Join-Path $extra 'nested')
    Refuses {Assert-PrivateExtractedFiles $extra @{nested=0}}
    [IO.File]::WriteAllText((Join-Path $extra 'unexpected'),'synthetic')
    Refuses {Assert-PrivateExtractedFiles $extra @{}}
}
Check 'actual regular-file guard rejects reparse metadata on file or ancestor using inert metadata only' {
    function Get-Item {param($LiteralPath,[switch]$Force) return $script:MockMetadata}
    $script:MockMetadata=[pscustomobject]@{PSIsContainer=$false;Attributes=[IO.FileAttributes]::ReparsePoint;Directory=$null}
    Refuses {Assert-PrivateRegularFile 'synthetic'}
    $script:MockMetadata=[pscustomobject]@{PSIsContainer=$false;Attributes=[IO.FileAttributes]::Normal;Directory=[pscustomobject]@{Attributes=[IO.FileAttributes]::ReparsePoint;Parent=$null}}
    Refuses {Assert-PrivateRegularFile 'synthetic'}
}
if ($MsiPath -or $FrozenCandidateRoot) {
    if (!$MsiPath -or !$FrozenCandidateRoot) {throw 'Both actual MSI and frozen candidate root required.'}
    $actual=@{
        EightWestAgentExe='agent/EightWestAgent/bin/Release/net48/EightWestAgent.exe'
        SharpSnmpLibDll='agent/EightWestAgent/bin/Release/net48/SharpSnmpLib.dll'
        RustDeskSetup='agent/installer/rustdesk-setup.exe'
        WestyDesktopExe='agent/WestyDesktop/bin/Release/net48/WestyDesktop.exe'
        WestyDesktopConfig='agent/WestyDesktop/bin/Release/net48/WestyDesktop.exe.config'
        WestyWebViewCore='agent/WestyDesktop/bin/Release/net48/Microsoft.Web.WebView2.Core.dll'
        WestyWebViewForms='agent/WestyDesktop/bin/Release/net48/Microsoft.Web.WebView2.WinForms.dll'
        WestyWebViewLoader='agent/WestyDesktop/bin/Release/net48/runtimes/win-x64/native/WebView2Loader.dll'
        CuaRuntimeLicense='agent/CuaRuntime/upstream/CUA-LICENSE.txt'
        CuaRuntimeNotice='agent/CuaRuntime/upstream/CUA-NOTICE.txt'
        CodexRuntimeLicense='agent/EndpointRuntime/upstream/LICENSE'
        CodexRuntimeNotice='agent/EndpointRuntime/upstream/NOTICE'
    }
    foreach($key in @($actual.Keys)){$actual[$key]=Join-Path $FrozenCandidateRoot $actual[$key]}
    Check 'actual retained frozen MSI exact cabinets and twelve packaged hashes match existing build' {
        $files=@(Get-PrivateMsiPayload $MsiPath $actual (Join-Path $env:ProgramFiles '7-Zip/7z.exe') (Join-Path $fixture 'actual'))
        $proof=@(Get-PrivatePackagedProof $actual $files)
        if($proof.Count -ne 12){throw 'Actual proof count'}
        $proof | ConvertTo-Json -Compress | Write-Host
    }
}
Write-Host "$script:Count private acceptance payload checks passed. No signing or installation."
