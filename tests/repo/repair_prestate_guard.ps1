# Parse only. This guard never executes a catalog body or the supplied negative controls.
$ErrorActionPreference = 'Stop'
$allowedCommands = @('Get-Service','Get-CimInstance','Get-Item','Get-ChildItem','Get-MpComputerStatus','Get-Date',
    'Measure-Object','Where-Object','ForEach-Object','Select-Object','ConvertTo-Json')
$allowedNodes = @('ArrayExpressionAst','ArrayLiteralAst','AssignmentStatementAst','BinaryExpressionAst','CommandAst',
    'CommandExpressionAst','CommandParameterAst','ConstantExpressionAst','ConvertExpressionAst','ForEachStatementAst',
    'ExpandableStringExpressionAst','HashtableAst','IfStatementAst','InvokeMemberExpressionAst','MemberExpressionAst','NamedBlockAst','ParenExpressionAst',
    'PipelineAst','ScriptBlockAst','ScriptBlockExpressionAst','StatementBlockAst','StringConstantExpressionAst',
    'ThrowStatementAst','TypeConstraintAst','TypeExpressionAst','UnaryExpressionAst','VariableExpressionAst')
$allowedVariables = @('_','candidateBytes','candidateFiles','cutoff','disk','ErrorActionPreference','ProgressPreference','item','null',
    'parent','prestate','root','service','status')
$marker = "'MP-PRESTATE-V1 {0}' -f (" + '$prestate | ConvertTo-Json -Compress -ErrorAction Stop)'

function Test-RecipeBody([string]$body) {
    $tokens = $null; $errors = $null
    $ast = [System.Management.Automation.Language.Parser]::ParseInput($body,[ref]$tokens,[ref]$errors)
    if ($errors.Count -or $body -match '\{\{|\}\}|\$\{|\$args\b|\$input\b|__[A-Z][A-Z_]+__') { return $false }
    $params = $ast.FindAll({ param($n) $n -is [System.Management.Automation.Language.ParamBlockAst] },$true)
    if ($params.Count) { return $false }
    # The native session reader and registry provider are allowed only as this whole reviewed script.
    # Do not add interop, mutex methods or shutdown to the general prefix whitelist.
    $digest = [Security.Cryptography.SHA256]::Create()
    try { $hex = [BitConverter]::ToString($digest.ComputeHash([Text.Encoding]::UTF8.GetBytes(($body -replace '\r\n', "`n")))).Replace('-','').ToLowerInvariant() }
    finally { $digest.Dispose() }
    if ($hex -ceq '3fdd63a22cd602faedfac974e5e502a05ecf5d3bdd3ef05af86e35d3e5f28ac7') { return $true }
    # Only the complete CompactOS fix can use its read-only native probes before the prestate and the single compact command.
    if ($hex -ceq 'b46cc62114b9c1d47033003f5995b2c6edc99a12b510ade8e0f33cccd2f9e88e') { return $true }
    # Only this whole reviewed cleanup script may read the installer mutex and registry before its marker.
    if ($hex -ceq 'd16bfc9836051a9df03f99fd729737fb19dd2482dac6a183a46b39f4d5e466c0') { return $true }
    # This pin recognizes the exact memory script. Its process and service behavior is tested on Windows.
    if ($hex -ceq 'd165e3817dd2daf1dcc8abb7382e6451b7769f219ea489a9e3eb24f3acdf9249') { return $true }
    # Only the two complete update-service fixes may inspect registry policy and change that service.
    if ($hex -cin 'b80fefe0e27867f9c15459e9bb377781a04f0476268fe270538614a5dcb82319','03bfb9dac1e7a4d79cfd1420a54ef0564bf5e3deae0e9c58fb0ba4d062a21e91') { return $true }
    # CPU has its own complete-body pin, including the two samples and the disposable Search worker.
    if ($hex -ceq '14592d60b3b372ff5bc0ac9071987758363b719d40767aa987311e75a8af94d5') { return $true }
    # Only this complete temp body may list and mark files by NT handle. The NTFS fixture exercises it.
    if ($hex -ceq 'b099fd9a792df9db61c43d0c883aa1f61f449f66845b0c64527cfb0c74be74e0') { return $true }
    # These five complete scripts use handle-relative NTFS reads for the binary Recycle Bin
    # headers. Never admit interop or arbitrary file operations to the shared prefix rules.
    if ($hex -cin @(
        'eeb8b6ddccbaf5d1f4d772c5b7cfd5cbf720a55defd031a481eb275bb017815f', # maint_recycle_cleanup_d
        '1c4e589d170f8ea0d640e8483ae5c2f5adb8cbadcb1ef85241f1ba7528b6ed80', # maint_recycle_cleanup_e
        '1ccd7257244f7551f9e048773c6f9a63136d009631a41e05d8f81709b1873d28', # maint_recycle_cleanup_f
        '47b89b69a1b9b644cc457587a09e60495ef9b9ab56662c91a3bc863e784b582e', # maint_recycle_cleanup_g
        '7628202c5de498616810585df4cb564b384b8c685300fe337fe3ba6df8cb9bb8' # maint_recycle_cleanup_h
    )) { return $true }
    $lines = @($body -split '\r?\n')
    $position = [Array]::IndexOf($lines,$marker)
    if ($position -lt 0 -or [Array]::LastIndexOf($lines,$marker) -ne $position) { return $false }
    $prefix = $lines[0..$position] -join [Environment]::NewLine
    $initialServiceRead = $lines.Count -gt 2 -and $lines[1] -ceq 'try {' -and
        $lines[2] -cmatch '^  \$service = Get-Service -Name (Audiosrv|WSearch) -ErrorAction Stop$'
    if ($initialServiceRead) {
        $label = @{ Audiosrv = 'Windows Audio'; WSearch = 'Windows Search' }[$Matches[1]]
        $missingServiceCatch = "catch {`n  '$label is not installed on this computer or could not be read. Nothing was changed.'`n  exit 1`n}"
    }
    $ast = [System.Management.Automation.Language.Parser]::ParseInput($prefix,[ref]$tokens,[ref]$errors)
    if ($errors.Count -or $ast.ScriptRequirements) { return $false }
    foreach ($n in $ast.FindAll({$true},$true)) {
        $type = $n.GetType().Name
        # A failed first read may print only this fixed diagnosis and exit 1. The try body
        # is still visited in full by the ordinary read-only prefix checks.
        if ($initialServiceRead) {
            if ($type -eq 'TryStatementAst' -and $n.Extent.StartLineNumber -eq 2 -and !$n.Finally -and $n.CatchClauses.Count -eq 1) { continue }
            if ($type -eq 'CatchClauseAst' -and ($n.Extent.Text -replace '\r\n', "`n") -ceq $missingServiceCatch) { continue }
            if ($type -eq 'ExitStatementAst' -and $n.Extent.Text -ceq 'exit 1' -and $n.Parent.Parent.GetType().Name -eq 'CatchClauseAst') { continue }
        }
        if ($type -notin $allowedNodes) { return $false }
        switch ($type) {
            'CommandAst' {
                if ($n.InvocationOperator -ne 'Unknown' -or $n.GetCommandName() -notin $allowedCommands) { return $false }
                if ($n.GetCommandName() -in 'Where-Object','ForEach-Object' -and
                    ($n.CommandElements.Count -ne 2 -or $n.CommandElements[1] -isnot [System.Management.Automation.Language.ScriptBlockExpressionAst])) { return $false }
                # Literal, scoped read arguments only. In particular, no -OutVariable, -PipelineVariable or aliases.
                foreach ($p in $n.CommandElements | Where-Object { $_ -is [System.Management.Automation.Language.CommandParameterAst] }) {
                    if ($p.ParameterName -notin 'Name','ErrorAction','Filter','LiteralPath','Force','File','Compress') { return $false }
                }
            }
            'InvokeMemberExpressionAst' {
                # The existing age cutoff is the sole method call in the reviewed prefixes.
                if ($n.Extent.Text -cne '(Get-Date).AddHours(-24)') { return $false }
            }
            'MemberExpressionAst' {
                if ($n.Member -isnot [System.Management.Automation.Language.StringConstantExpressionAst]) { return $false }
                if ($n.Static -and $n.Extent.Text -cne '[IO.FileAttributes]::ReparsePoint') { return $false }
            }
            'AssignmentStatementAst' {
                if ($n.Operator -notin 'Equals','PlusEquals' -or $n.Left.Extent.Text -notmatch '^(?:\[int64\])?\$\w+$') { return $false }
            }
            'VariableExpressionAst' {
                if ($n.VariablePath.UserPath -ceq 'env:SystemRoot' -and !$n.Splatted -and
                    $n.Parent.Extent.Text -ceq '"$env:SystemRoot\System32\spool\PRINTERS"') { break }
                if ($n.Splatted -or $n.VariablePath.UserPath -notin $allowedVariables) { return $false }
            }
            'ExpandableStringExpressionAst' {
                if ($n.Extent.Text -cne '"$env:SystemRoot\System32\spool\PRINTERS"' -or
                    $n.Parent.Extent.Text -cne 'Get-ChildItem -LiteralPath "$env:SystemRoot\System32\spool\PRINTERS" -File -Force') { return $false }
            }
            'TypeExpressionAst' { if ($n.TypeName.FullName -ne 'IO.FileAttributes') { return $false } }
            'TypeConstraintAst' { if ($n.TypeName.FullName -notin 'int64','string','ordered') { return $false } }
            'BinaryExpressionAst' { if ($n.Operator -notin 'Format','And','Or','Band','Ieq','Igt','Ilt','Cne','Cnotin','Cnotmatch') { return $false } }
            'UnaryExpressionAst' { if ($n.TokenKind -ne 'Not') { return $false } }
        }
    }
    return $true
}

$cases = [Console]::In.ReadToEnd() | ConvertFrom-Json
foreach ($case in $cases) {
    if ((Test-RecipeBody $case.body) -ne $case.expected) { throw "Unexpected pre-state guard result for $($case.label)" }
}
"Checked $($cases.Count) bodies"
