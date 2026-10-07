[CmdletBinding()]
param([string]$MainRoot, [string]$CandidateRoot, [string]$OutputDirectory)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

function Assert-PrivateArtifactProof($Receipt, $Signature, [string]$Sha256, [long]$Size,
    [string]$CandidateSha, [string]$Filename) {
    if ($Receipt.mode -cne 'Production' -or $Receipt.signingProvider -cne 'ArtifactSigning' -or
        $Receipt.allVerified -isnot [bool] -or $Receipt.allVerified -ne $true -or $Receipt.buildCommitSha -cne $CandidateSha -or
        @($Receipt.artifacts).Count -ne 1) { throw 'Artifact signing receipt is not the approved production proof.' }
    $a = $Receipt.artifacts[0]
    if ($Signature.Status -cne 'Valid' -or !$Signature.TimestampPresent -or
        $Signature.Publisher -cne '8 West Ventures, LLC' -or
        $a.filename -cne $Filename -or $a.sha256.ToLowerInvariant() -cne $Sha256.ToLowerInvariant() -or
        $a.fileSizeBytes -ne $Size -or $a.certificateThumbprint -cne $Signature.Thumbprint -or
        $a.signingProvider -cne 'ArtifactSigning' -or $a.signatureDigestAlgorithm -cne 'SHA256' -or
        $a.verificationResult -cne 'verified' -or
        [string]::IsNullOrWhiteSpace($a.timestampTimeUtc) -or
        $a.timestampAuthority -cne 'http://timestamp.acs.microsoft.com') { throw 'Actual artifact and signature evidence disagree.' }
    $null = [DateTimeOffset]::Parse($a.timestampTimeUtc)
}

function Assert-PrivatePeerSigners([string]$Agent, [string]$Companion) {
    if ($Agent -cnotmatch '^[A-F0-9]{40}$' -or $Agent -cne $Companion) { throw 'Native peers must have exactly the same trusted signer.' }
}

function Assert-PrivateRuntimeProof($Proof) {
    if ($Proof.sha256 -cne '9e7c59c05cc1ce5677b1f94e835b2ac038ca3be14504e78d558eacdb0ea3f55d' -or
        $Proof.bytes -ne 326875440 -or $Proof.signatureStatus -cne 'Valid' -or $Proof.publisher -cne 'OpenAI OpCo, LLC' -or
        $Proof.licenseSha256 -cne 'd17f227e4df5da1600391338865ce0f3055211760a36688f816941d58232d8dc' -or
        $Proof.noticeSha256 -cne '9d71575ecfd9a843fc1677b0efb08053c6ba9fd686a0de1a6f5382fd3c220915') {
        throw 'Actual upstream executable or notices differ from trusted main pins.'
    }
}

function Get-PrivateRuntimeProof([string]$Executable, [string]$License, [string]$Notice) {
    foreach ($path in @($Executable,$License,$Notice)) {
        $file = Get-Item -LiteralPath $path
        if ($file.PSIsContainer -or ($file.Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw 'Runtime payload must be a regular file.' }
    }
    $signature = Get-AuthenticodeSignature -LiteralPath $Executable
    $publisher = if ($null -ne $signature.SignerCertificate) { $signature.SignerCertificate.GetNameInfo([Security.Cryptography.X509Certificates.X509NameType]::SimpleName,$false) } else { '' }
    $proof = [pscustomobject]@{
        release='0.160.1';sourceCommit='d27764b82f7118f674371e6d6e76271d9d606edb'
        sha256=(Get-FileHash -LiteralPath $Executable -Algorithm SHA256).Hash.ToLowerInvariant()
        bytes=(Get-Item -LiteralPath $Executable).Length;signatureStatus=[string]$signature.Status;publisher=$publisher
        licenseSha256=(Get-FileHash -LiteralPath $License -Algorithm SHA256).Hash.ToLowerInvariant()
        noticeSha256=(Get-FileHash -LiteralPath $Notice -Algorithm SHA256).Hash.ToLowerInvariant()
    }
    Assert-PrivateRuntimeProof $proof
    return $proof
}

function Assert-PrivateIconPins([string]$IconSha256, [string]$AvatarSha256) {
    if ($IconSha256 -cne '1eafbdb0aa8ffccc2f91bbe5ef41539e3b0668a514b62932732efc95d7aed7eb' -or
        $AvatarSha256 -cne '5aa937b51bf74a8b468f951cc813423377a80f821c02837fab1ab2d43681a422') { throw 'Reviewed icon source changed.' }
}

if ($MyInvocation.InvocationName -ne '.') {
    if (!$MainRoot -or !$CandidateRoot -or !$OutputDirectory) { throw 'Pinned source and private output paths are required.' }
    . (Join-Path $MainRoot 'agent/signing/Test-PrivateAcceptanceCandidate.ps1') -MainRoot $MainRoot -CandidateRoot $CandidateRoot
    $policy = Invoke-PrivateAcceptanceAdmission $MainRoot $CandidateRoot
    if (Test-Path -LiteralPath $OutputDirectory) { throw 'Private output must be new and empty.' }
    $agent = Join-Path $CandidateRoot 'agent/EightWestAgent/bin/Release/net48/EightWestAgent.exe'
    $westy = Join-Path $CandidateRoot 'agent/WestyDesktop/bin/Release/net48/WestyDesktop.exe'
    $templates = Join-Path $CandidateRoot 'agent/dist/templates'
    $msi = Join-Path $templates 'agent-template-full.msi'
    $expectedMsi = @('agent-template-full.msi', "agent-template-full-v$($policy.agentVersion).msi")
    if (Compare-Object @((Get-ChildItem -LiteralPath $templates -Filter '*.msi').Name | Sort-Object) @($expectedMsi | Sort-Object)) {
        throw 'Unexpected or missing installer variant.'
    }
    if ((Get-FileHash $msi).Hash -cne (Get-FileHash (Join-Path $templates $expectedMsi[1])).Hash) { throw 'Versioned copy differs.' }
    $expectedProducts = @($policy.agentVersion, $policy.companionVersion)
    $native = @($agent,$westy)
    for ($i = 0; $i -lt 2; $i++) {
        if ((Get-Item -LiteralPath $native[$i]).VersionInfo.ProductVersion -cne "$($expectedProducts[$i])+$($policy.candidateCommit)") {
            throw 'Built native product/source version does not match the exact candidate.'
        }
    }
    & (Join-Path $CandidateRoot 'agent/Test-MilepostMsi.ps1') -MsiPath $msi -ExpectedVersion $policy.msiVersion
    & (Join-Path $CandidateRoot 'agent/signing/Invoke-MilepostAuthenticode.ps1') -Mode Verify -Artifact @($agent,$westy,$msi)
    if ($LASTEXITCODE -ne 0) { throw 'Independent signature verification failed.' }
    $receiptNames = @('receipt-agent-exe.json','receipt-westy-exe.json','receipt-agent-template-full.json')
    $proofs = @()
    $thumbprints = @()
    $files = @($agent,$westy,$msi)
    for ($i = 0; $i -lt $files.Count; $i++) {
        $file = Get-Item -LiteralPath $files[$i]
        if ($file.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Artifact cannot be a reparse point.' }
        $signature = Get-AuthenticodeSignature -LiteralPath $file.FullName
        $actual = [pscustomobject]@{
            Status = [string]$signature.Status
            TimestampPresent = $null -ne $signature.TimeStamperCertificate
            Publisher = $signature.SignerCertificate.GetNameInfo([Security.Cryptography.X509Certificates.X509NameType]::SimpleName,$false)
            Thumbprint = $signature.SignerCertificate.Thumbprint
        }
        $hash = (Get-FileHash -LiteralPath $file.FullName -Algorithm SHA256).Hash.ToLowerInvariant()
        $receiptPath = Join-Path $CandidateRoot "agent/dist/receipts/$($receiptNames[$i])"
        $receipt = Get-Content -LiteralPath $receiptPath -Raw | ConvertFrom-Json
        Assert-PrivateArtifactProof $receipt $actual $hash $file.Length $policy.candidateCommit $file.Name
        $thumbprints += $actual.Thumbprint
        $proofs += [ordered]@{filename=$file.Name;sha256=$hash;bytes=$file.Length;signature=$actual;receipt=$receipt}
    }
    Assert-PrivatePeerSigners $thumbprints[0] $thumbprints[1]

    # Read/extract only: never execute Windows Installer on this job or an endpoint.
    $payload = [ordered]@{
        EightWestAgentExe = $agent
        SharpSnmpLibDll = (Join-Path $CandidateRoot 'agent/EightWestAgent/bin/Release/net48/SharpSnmpLib.dll')
        RustDeskSetup = (Join-Path $CandidateRoot 'agent/installer/rustdesk-setup.exe')
        WestyDesktopExe = $westy
        WestyDesktopConfig = (Join-Path $CandidateRoot 'agent/WestyDesktop/bin/Release/net48/WestyDesktop.exe.config')
        WestyWebViewCore = (Join-Path $CandidateRoot 'agent/WestyDesktop/bin/Release/net48/Microsoft.Web.WebView2.Core.dll')
        WestyWebViewForms = (Join-Path $CandidateRoot 'agent/WestyDesktop/bin/Release/net48/Microsoft.Web.WebView2.WinForms.dll')
        WestyWebViewLoader = (Join-Path $CandidateRoot 'agent/WestyDesktop/bin/Release/net48/runtimes/win-x64/native/WebView2Loader.dll')
        CodexRuntimeExe = (Join-Path $CandidateRoot 'agent/EndpointRuntime/bin/pinned/codex.exe')
        CodexRuntimeLicense = (Join-Path $CandidateRoot 'agent/EndpointRuntime/bin/pinned/LICENSE')
        CodexRuntimeNotice = (Join-Path $CandidateRoot 'agent/EndpointRuntime/bin/pinned/NOTICE')
    }
    $extract = Join-Path $env:RUNNER_TEMP ('private-msi-extract-' + [Guid]::NewGuid().ToString('N'))
    $sevenZip = Join-Path $env:ProgramFiles '7-Zip/7z.exe'
    if (!(Test-Path -LiteralPath $sevenZip)) { throw 'Read-only MSI extractor unavailable.' }
    & $sevenZip x $msi "-o$extract" -y | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'MSI extraction failed.' }
    $extracted = @(Get-ChildItem -LiteralPath $extract -Recurse -File)
    if (Compare-Object @($extracted.Name | Sort-Object) @($payload.Keys | Sort-Object)) { throw 'Full MSI payload inventory changed.' }
    $payloadProof = foreach ($entry in $payload.GetEnumerator()) {
        $packaged = @($extracted | Where-Object Name -CEQ $entry.Key)
        if ($packaged.Count -ne 1 -or $packaged[0].DirectoryName -cne $extract) { throw 'Ambiguous or nested MSI payload.' }
        $hash = (Get-FileHash -LiteralPath $entry.Value -Algorithm SHA256).Hash
        if ($hash -cne (Get-FileHash -LiteralPath $packaged[0].FullName -Algorithm SHA256).Hash) { throw 'Packaged bytes differ from verified build.' }
        [ordered]@{fileId=$entry.Key;filename=[IO.Path]::GetFileName($entry.Value);sha256=$hash.ToLowerInvariant()}
    }
    & (Join-Path $CandidateRoot 'agent/Test-RustDeskInstaller.ps1') -Path $payload.RustDeskSetup `
        -ExpectedSha256 'F0053229FA2A2459C8B86F326C3E7423018A72F010F9758DC21BE171B112D1B2' | Out-Null
    # Trusted main measures actual files itself, independently of the candidate helper.
    $runtimeProof = Get-PrivateRuntimeProof $payload.CodexRuntimeExe $payload.CodexRuntimeLicense $payload.CodexRuntimeNotice
    Assert-PrivateIconPins (Get-FileHash -LiteralPath (Join-Path $CandidateRoot 'agent/WestyDesktop/westy.ico')).Hash.ToLowerInvariant() `
        (Get-FileHash -LiteralPath (Join-Path $CandidateRoot 'portal/public/assets/img/westy-avatar.png')).Hash.ToLowerInvariant()
    & (Join-Path $CandidateRoot 'agent/installer/tests/Test-WestyIcon.ps1') -MsiPath $msi -ExePath $westy
    $null = Invoke-PrivateAcceptanceAdmission $MainRoot $CandidateRoot
    New-Item -ItemType Directory -Path $OutputDirectory | Out-Null
    Copy-Item -LiteralPath $msi -Destination $OutputDirectory
    foreach ($name in $receiptNames) { Copy-Item -LiteralPath (Join-Path $CandidateRoot "agent/dist/receipts/$name") -Destination $OutputDirectory }
    foreach ($entry in $payload.GetEnumerator()) { Copy-Item -LiteralPath $entry.Value -Destination $OutputDirectory }
    Copy-Item -LiteralPath (Join-Path $env:RUNNER_TEMP 'private-candidate-source.tar') -Destination $OutputDirectory
    Copy-Item -LiteralPath (Join-Path $env:RUNNER_TEMP 'private-candidate-full-source.tar') -Destination $OutputDirectory
    $record = [ordered]@{
        kind='milepost-private-acceptance-artifact';targetComputer='8WV-FRANKIE';variant='Full'
        shippingRelease=$false;installationAuthorized=$false;repositoryPrivate=$true
        candidateCommit=$policy.candidateCommit;baseCommit=$policy.baseCommit;workflowMainCommit=$env:GITHUB_SHA
        runId=$env:GITHUB_RUN_ID;runAttempt=$env:GITHUB_RUN_ATTEMPT
        nativeSourceArchiveSha256=$policy.nativeSourceArchiveSha256;sourceArchiveSha256=$policy.milepost.sourceArchiveSha256
        safeharborSourceCommit=$policy.safeharbor.candidateCommit;authorization=$policy
        artifacts=$proofs;packagedPayload=$payloadProof
        executionRuntime=$runtimeProof
        tools=[ordered]@{extractor=(Get-Item $sevenZip).VersionInfo.FileVersion;dotnet=([string](& dotnet --version));wix=([string](& wix --version))}
    }
    $record | ConvertTo-Json -Depth 15 | Set-Content -LiteralPath (Join-Path $OutputDirectory 'private-acceptance-receipt.json') -Encoding utf8
    Write-Host 'Private FULL artifact verified; nothing installed or published.'
}
