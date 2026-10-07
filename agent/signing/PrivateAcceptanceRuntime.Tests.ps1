# Raw Git notice bytes and pure refusal tests. Optional read-only proof of an existing signed runtime.
[CmdletBinding()]
param([string]$RetainedRuntimeExecutable)
Set-StrictMode -Version Latest
$ErrorActionPreference='Stop'
. (Join-Path $PSScriptRoot 'New-PrivateAcceptanceReceipt.ps1')
$script:Count=0
function Check([string]$Label,[scriptblock]$Body) { & $Body; $script:Count++; Write-Host ('PASS '+$Label) }
function Refuses([scriptblock]$Body) { $refused=$false;try {& $Body | Out-Null}catch{$refused=$true};if(!$refused){throw 'Expected refusal did not occur.'} }
function Digest([byte[]]$Bytes) {
    $sha=[Security.Cryptography.SHA256]::Create()
    try { return ([BitConverter]::ToString($sha.ComputeHash($Bytes))).Replace('-','').ToLowerInvariant() }
    finally {$sha.Dispose()}
}
function Read-NoticeBlob([string]$Name) {
    if ($Name -cnotin @('LICENSE','NOTICE')) {throw 'Unexpected test blob name.'}
    # Read Git stdout as bytes, avoiding PowerShell's text/newline conversion on either runtime.
    $info=[Diagnostics.ProcessStartInfo]::new('git',('cat-file blob HEAD:agent/EndpointRuntime/upstream/'+$Name))
    $info.WorkingDirectory=Split-Path (Split-Path $PSScriptRoot)
    $info.UseShellExecute=$false; $info.CreateNoWindow=$true
    $info.RedirectStandardOutput=$true; $info.RedirectStandardError=$true
    $process=[Diagnostics.Process]::new(); $process.StartInfo=$info
    $buffer=[IO.MemoryStream]::new()
    try {
        if (!$process.Start()) {throw 'Git blob reader failed.'}
        $errorText=$process.StandardError.ReadToEndAsync()
        $process.StandardOutput.BaseStream.CopyTo($buffer)
        $process.WaitForExit()
        $null=$errorText.GetAwaiter().GetResult()
        if ($process.ExitCode -ne 0) {throw 'Git blob read failed.'}
        return ,$buffer.ToArray()
    } finally {$buffer.Dispose();$process.Dispose()}
}
function Proof([byte[]]$License,[byte[]]$Notice) {
    return [pscustomobject]@{
        sha256='9e7c59c05cc1ce5677b1f94e835b2ac038ca3be14504e78d558eacdb0ea3f55d'
        bytes=326875440;signatureStatus='Valid';publisher='OpenAI OpCo, LLC'
        licenseSha256=(Digest $License);noticeSha256=(Digest $Notice)
        licenseBytes=$License.Length;noticeBytes=$Notice.Length
    }
}
$utf8=[Text.UTF8Encoding]::new($false,$true)
$pins=@{
    LICENSE=@(10926,'d17f227e4df5da1600391338865ce0f3055211760a36688f816941d58232d8dc',11127,'aa5e89edcbbd01fc3fb188a527d8bdc0da5812305cab220c84348c14ea427288',201)
    NOTICE=@(242,'9d71575ecfd9a843fc1677b0efb08053c6ba9fd686a0de1a6f5382fd3c220915',248,'3c505dc54be731583470ef3584e5cb96d60df7add3e7e36294cf4dea8316a5cb',6)
}
$lf=@{};$crlf=@{}
foreach ($name in @('LICENSE','NOTICE')) {
    $lf[$name]=Read-NoticeBlob $name
    Check ('original Git '+$name+' blob matches the independently reviewed LF bytes') {
        if ($lf[$name].Length -ne $pins[$name][0] -or (Digest $lf[$name]) -cne $pins[$name][1]) {throw 'Reviewed Git blob changed.'}
        $text=$utf8.GetString($lf[$name])
        if ($text.Contains("`r") -or ([regex]::Matches($text,"`n")).Count -ne $pins[$name][4] -or
            [Convert]::ToBase64String($utf8.GetBytes($text)) -cne [Convert]::ToBase64String($lf[$name])) {throw 'Unexpected original encoding/newlines.'}
    }
    $crlf[$name]=$utf8.GetBytes($utf8.GetString($lf[$name]).Replace("`n","`r`n"))
    Check ('mechanical CRLF '+$name+' has the exact independent size hash and reversible content') {
        if ($crlf[$name].Length -ne $pins[$name][2] -or (Digest $crlf[$name]) -cne $pins[$name][3] -or
            [Convert]::ToBase64String($utf8.GetBytes($utf8.GetString($crlf[$name]).Replace("`r`n","`n"))) -cne [Convert]::ToBase64String($lf[$name])) {throw 'Mechanical CRLF proof differs.'}
    }
}
foreach ($form in @('LF','CRLF')) {
    $data=if ($form -ceq 'LF') {$lf} else {$crlf}
    Check ($form+' exact measured raw notice pair is accepted') {Assert-PrivateRuntimeProof (Proof $data.LICENSE $data.NOTICE)}
    foreach ($field in @('licenseBytes','noticeBytes')) {
        foreach ($delta in @(-1,1)) {
            Check ($form+' rejects altered '+$field+' delta '+$delta) {
                $proof=Proof $data.LICENSE $data.NOTICE;$proof.$field+=$delta
                Refuses {Assert-PrivateRuntimeProof $proof}
            }
        }
    }
    foreach ($field in @('licenseBytes','noticeBytes','licenseSha256','noticeSha256')) {
        Check ($form+' refuses missing '+$field) {
            $proof=Proof $data.LICENSE $data.NOTICE;$proof.PSObject.Properties.Remove($field)
            Refuses {Assert-PrivateRuntimeProof $proof}
        }
    }
}
Check 'LF LICENSE with CRLF NOTICE is refused' {Refuses {Assert-PrivateRuntimeProof (Proof $lf.LICENSE $crlf.NOTICE)}}
Check 'CRLF LICENSE with LF NOTICE is refused' {Refuses {Assert-PrivateRuntimeProof (Proof $crlf.LICENSE $lf.NOTICE)}}
foreach ($name in @('LICENSE','NOTICE')) {
    $text=$utf8.GetString($lf[$name]);$firstLf=$text.IndexOf("`n",[StringComparison]::Ordinal)
    $sameLength=[byte[]]$lf[$name].Clone();$sameLength[0]=$sameLength[0] -bxor 1
    $cases=@{
        mixed_newlines=$utf8.GetBytes($text.Substring(0,$firstLf)+"`r"+$text.Substring($firstLf))
        bare_CR=$utf8.GetBytes($text.Replace("`n","`r"))
        doubled_CR=$utf8.GetBytes($text.Replace("`n","`r`r`n"))
        missing_final_newline=$utf8.GetBytes($text.Substring(0,$text.Length-1))
        extra_final_newline=$utf8.GetBytes($text+"`n")
        UTF8_BOM=([byte[]]@(239,187,191)+[byte[]]$lf[$name])
        same_length_content=$sameLength
        extra_space=$utf8.GetBytes(' '+$text)
    }
    foreach ($case in @($cases.Keys | Sort-Object)) {
        Check ($name+' refuses actual changed bytes: '+$case) {
            $license=if($name -ceq 'LICENSE'){$cases[$case]}else{$lf.LICENSE}
            $notice=if($name -ceq 'NOTICE'){$cases[$case]}else{$lf.NOTICE}
            Refuses {Assert-PrivateRuntimeProof (Proof $license $notice)}
        }
    }
}
foreach ($field in @('licenseBytes','noticeBytes')) {
    Check ('LF hashes cannot be paired with CRLF '+$field) {
        $proof=Proof $lf.LICENSE $lf.NOTICE;$other=Proof $crlf.LICENSE $crlf.NOTICE;$proof.$field=$other.$field
        Refuses {Assert-PrivateRuntimeProof $proof}
    }
    Check ('CRLF hashes cannot be paired with LF '+$field) {
        $proof=Proof $crlf.LICENSE $crlf.NOTICE;$other=Proof $lf.LICENSE $lf.NOTICE;$proof.$field=$other.$field
        Refuses {Assert-PrivateRuntimeProof $proof}
    }
}
if ($RetainedRuntimeExecutable) {
    $retained=Get-Item -LiteralPath $RetainedRuntimeExecutable
    if ($retained.PSIsContainer -or $retained.Length -ne 326875440 -or ($retained.Attributes -band [IO.FileAttributes]::ReparsePoint)) {throw 'Retained test runtime shape differs.'}
    $retainedSha256=(Get-FileHash -LiteralPath $retained.FullName -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($retainedSha256 -cne '9e7c59c05cc1ce5677b1f94e835b2ac038ca3be14504e78d558eacdb0ea3f55d') {throw 'Retained test runtime hash differs.'}
    $fixture=Join-Path ([IO.Path]::GetTempPath()) ('private-runtime-notice-tests-'+[Guid]::NewGuid().ToString('N'))
    $null=[IO.Directory]::CreateDirectory($fixture)
    foreach ($form in @('LF','CRLF')) {
        $data=if ($form -ceq 'LF') {$lf} else {$crlf}
        $directory=Join-Path $fixture $form;$null=[IO.Directory]::CreateDirectory($directory)
        foreach ($name in @('LICENSE','NOTICE')) {[IO.File]::WriteAllBytes((Join-Path $directory $name),$data[$name])}
        Check ('actual retained executable and '+$form+' files retain raw measured hashes and sizes') {
            $actual=Get-PrivateRuntimeProof $retained.FullName (Join-Path $directory 'LICENSE') (Join-Path $directory 'NOTICE')
            $expected=Proof $data.LICENSE $data.NOTICE
            foreach ($field in @('sha256','bytes','signatureStatus','publisher','licenseSha256','noticeSha256','licenseBytes','noticeBytes')) {
                if ($actual.$field -cne $expected.$field) {throw 'Actual runtime receipt changed a raw measurement.'}
            }
        }
    }
    Check 'read-only proof leaves the retained runtime bytes unchanged' {
        if ((Get-FileHash -LiteralPath $retained.FullName -Algorithm SHA256).Hash.ToLowerInvariant() -cne $retainedSha256) {throw 'Retained runtime changed.'}
    }
    Write-Host ('Actual runtime proof used existing signed bytes; notice fixtures retained: '+$fixture)
}
Write-Host "$script:Count private acceptance runtime checks passed. No download, build, signing or installation."
