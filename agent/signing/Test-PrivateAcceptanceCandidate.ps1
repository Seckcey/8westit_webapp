[CmdletBinding()]
param([string]$MainRoot, [string]$CandidateRoot)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

function Assert-PrivateKeys($Object, [string[]]$Keys) {
    if ($null -eq $Object -or (Compare-Object @($Object.PSObject.Properties.Name | Sort-Object) @($Keys | Sort-Object))) {
        throw 'Private acceptance record has missing or unknown fields.'
    }
}

function ConvertTo-PrivateUtcTimestamp($Value) {
    # PowerShell 5.1 leaves JSON dates as strings; PowerShell 7 can emit UTC
    # DateTime values. Never stringify a typed date through the local culture.
    if ($Value -is [DateTime] -and $Value.Kind -eq [DateTimeKind]::Utc) {
        return [DateTimeOffset]::new($Value)
    }
    if ($Value -is [DateTimeOffset] -and $Value.Offset -eq [TimeSpan]::Zero) {
        return $Value
    }
    if ($Value -isnot [string] -or $Value -cnotmatch '\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?Z\z') {
        throw 'Authorization timestamps must be explicit ISO UTC instants.'
    }
    return [DateTimeOffset]::ParseExact($Value,
        [string[]]@("yyyy-MM-dd'T'HH:mm:ss'Z'", "yyyy-MM-dd'T'HH:mm:ss.FFFFFFF'Z'"),
        [Globalization.CultureInfo]::InvariantCulture,
        ([Globalization.DateTimeStyles]::AssumeUniversal -bor [Globalization.DateTimeStyles]::AdjustToUniversal))
}

function Assert-PrivateAcceptancePolicy($Policy, [string]$CandidateSha, [string]$ExpectedMainSha,
    [string]$RunSha, [string]$CurrentMainSha, [string]$EventName, [string]$Ref,
    [string]$Repository, [string]$Confirmation, [DateTimeOffset]$Now = [DateTimeOffset]::UtcNow) {
    Assert-PrivateKeys $Policy @('schemaVersion','kind','targetComputer','variant','signingAuthorized',
        'executionApproval','backendReadyReceipt','expiresAtUtc','baseCommit','candidateCommit',
        'agentVersion','msiVersion','companionVersion','nativeSourceArchiveSha256','files')
    if ($EventName -cne 'workflow_dispatch' -or $Ref -cne 'refs/heads/main' -or
        $Repository -cne 'Seckcey/8westit_webapp' -or $Confirmation -cne 'SIGN PRIVATE 8WV-FRANKIE ONLY') {
        throw 'Private acceptance requires the exact manual main invocation.'
    }
    foreach ($sha in @($CandidateSha,$ExpectedMainSha,$RunSha,$CurrentMainSha)) {
        if ($sha -cnotmatch '^[a-f0-9]{40}$') { throw 'Malformed source SHA.' }
    }
    if ($ExpectedMainSha -cne $RunSha -or $CurrentMainSha -cne $RunSha) { throw 'Signing main moved.' }
    if ($Policy.schemaVersion -ne 1 -or $Policy.kind -cne 'milepost-private-acceptance-authorization' -or
        $Policy.targetComputer -cne '8WV-FRANKIE' -or $Policy.variant -cne 'Full' -or
        $Policy.baseCommit -cne 'e68b28abfd0214a70d356af0dd9f1d43c1a7f427' -or
        $Policy.candidateCommit -cne 'a0b53d50bee6450daa2bfcff7fd6652f7114b202' -or
        $CandidateSha -cne $Policy.candidateCommit -or $Policy.agentVersion -cne '1.26.0' -or
        $Policy.msiVersion -cne '1.26.0.0' -or $Policy.companionVersion -cne '0.1.0' -or
        $Policy.nativeSourceArchiveSha256 -cne '5adb43098dd0e6d8a9006d29499c6fbb54f305798043879d2427dc4cac186b8b') {
        throw 'Candidate is outside the single reviewed acceptance scope.'
    }
    if ($Policy.signingAuthorized -isnot [bool] -or !$Policy.signingAuthorized) {
        throw 'Private acceptance signing is DISABLED.'
    }
    Assert-PrivateKeys $Policy.executionApproval @('approvedBy','approvedAtUtc','reference')
    foreach ($value in @($Policy.executionApproval.approvedBy,$Policy.executionApproval.reference,$Policy.backendReadyReceipt)) {
        if ($value -isnot [string] -or [string]::IsNullOrWhiteSpace($value) -or $value.Length -gt 512) {
            throw 'Exact execution approval and backend readiness receipts are required.'
        }
    }
    $approved = ConvertTo-PrivateUtcTimestamp $Policy.executionApproval.approvedAtUtc
    $expires = ConvertTo-PrivateUtcTimestamp $Policy.expiresAtUtc
    if ($approved -gt $Now -or $expires -le $Now -or $expires -le $approved -or
        ($expires - $approved).TotalHours -gt 24) { throw 'Execution authorization is expired or outside its 24-hour window.' }
}

function Assert-PrivateDelta($Policy, [string[]]$RawLines, [string]$ParentLine) {
    if ($ParentLine -cne "$($Policy.candidateCommit) $($Policy.baseCommit)") { throw 'Candidate parent changed.' }
    $expected = @($Policy.files)
    if ($expected.Count -ne 14 -or $RawLines.Count -ne 14) { throw 'Candidate path inventory changed.' }
    $seen = @{}
    $records = foreach ($f in $expected) {
        Assert-PrivateKeys $f @('path','status','oldMode','newMode','oldBlob','newBlob')
        if ($f.path -cnotmatch '^(agent|tests/repo)/[A-Za-z0-9_./-]+$' -or $f.path.Contains('..') -or
            $seen.ContainsKey($f.path) -or $f.newMode -cne '100644' -or
            $f.newBlob -cnotmatch '^[a-f0-9]{40}$' -or $f.oldBlob -cnotmatch '^[a-f0-9]{40}$' -or
            !(($f.status -ceq 'M' -and $f.oldMode -ceq '100644') -or
              ($f.status -ceq 'A' -and $f.oldMode -ceq '000000' -and $f.oldBlob -ceq ('0' * 40)))) {
            throw 'Unsafe or ambiguous allowed path record.'
        }
        $seen[$f.path] = $true
        ":$($f.oldMode) $($f.newMode) $($f.oldBlob) $($f.newBlob) $($f.status)`t$($f.path)"
    }
    if (Compare-Object @($records | Sort-Object -CaseSensitive) @($RawLines | Sort-Object -CaseSensitive) -CaseSensitive) {
        throw 'Candidate diff differs from the exact reviewed blobs and modes.'
    }
}

function Get-PrivateGit([string]$Root, [string[]]$GitArgs) {
    $result = @(& git -C $Root @GitArgs)
    if ($LASTEXITCODE -ne 0) { throw 'Git provenance check failed.' }
    return $result
}

function Invoke-PrivateAcceptanceAdmission([string]$TrustedRoot, [string]$SourceRoot) {
    $mainHead = [string](Get-PrivateGit $TrustedRoot @('rev-parse','HEAD'))
    if ($mainHead -cne $env:GITHUB_SHA -or @(Get-PrivateGit $TrustedRoot @('status','--porcelain','--untracked-files=all')).Count) {
        throw 'Trusted main checkout is not the clean workflow commit.'
    }
    if ([string]::IsNullOrWhiteSpace($env:GH_TOKEN)) { throw 'Read-only GitHub identity is unavailable.' }
    $headers = @{Authorization = "Bearer $env:GH_TOKEN"; Accept = 'application/vnd.github+json'}
    $main = Invoke-RestMethod -Uri 'https://api.github.com/repos/Seckcey/8westit_webapp/git/ref/heads/main' -Headers $headers
    $repo = Invoke-RestMethod -Uri 'https://api.github.com/repos/Seckcey/8westit_webapp' -Headers $headers
    if ($repo.private -ne $true) { throw 'Acceptance artifacts require the private repository.' }
    $policy = Get-Content -LiteralPath (Join-Path $TrustedRoot 'agent/signing/private-acceptance-allowlist.json') -Raw | ConvertFrom-Json
    Assert-PrivateAcceptancePolicy $policy $env:PRIVATE_CANDIDATE_SHA $env:PRIVATE_MAIN_SHA $env:GITHUB_SHA `
        $main.object.sha $env:GITHUB_EVENT_NAME $env:GITHUB_REF $env:GITHUB_REPOSITORY $env:PRIVATE_CONFIRMATION
    if ([string](Get-PrivateGit $SourceRoot @('rev-parse','HEAD')) -cne $policy.candidateCommit -or
        @(Get-PrivateGit $SourceRoot @('status','--porcelain','--untracked-files=all')).Count) {
        throw 'Candidate checkout changed.'
    }
    $parent = [string](Get-PrivateGit $SourceRoot @('rev-list','--parents','-n','1','HEAD'))
    $delta = @(Get-PrivateGit $SourceRoot @('diff-tree','--no-commit-id','--raw','--no-abbrev','-r','HEAD'))
    Assert-PrivateDelta $policy $delta $parent
    $archive = Join-Path $env:RUNNER_TEMP 'private-candidate-source.tar'
    Get-PrivateGit $SourceRoot @('-c','core.autocrlf=false','archive','--format=tar',"--output=$archive",'HEAD','agent','tests/repo') | Out-Null
    if ((Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash.ToLowerInvariant() -cne $policy.nativeSourceArchiveSha256) {
        throw 'Canonical source archive does not match review.'
    }
    return $policy
}

if ($MyInvocation.InvocationName -ne '.') {
    if (!$MainRoot -or !$CandidateRoot) { throw 'Both pinned checkout paths are required.' }
    $null = Invoke-PrivateAcceptanceAdmission $MainRoot $CandidateRoot
    Write-Host 'Private candidate admission passed; no signing performed by this checker.'
}
