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
    $lines = @($body -split '\r?\n')
    $position = [Array]::IndexOf($lines,$marker)
    if ($position -lt 0 -or [Array]::LastIndexOf($lines,$marker) -ne $position) { return $false }
    $prefix = $lines[0..$position] -join [Environment]::NewLine
    $ast = [System.Management.Automation.Language.Parser]::ParseInput($prefix,[ref]$tokens,[ref]$errors)
    if ($errors.Count -or $ast.ScriptRequirements) { return $false }
    foreach ($n in $ast.FindAll({$true},$true)) {
        $type = $n.GetType().Name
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
