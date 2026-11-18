# Parse only. The input contains catalog text and deliberately invalid controls.
$ErrorActionPreference = 'Stop'
$nodes = @('ScriptBlockAst','NamedBlockAst','AssignmentStatementAst','VariableExpressionAst','CommandExpressionAst',
    'StringConstantExpressionAst','InvokeMemberExpressionAst','ParenExpressionAst','PipelineAst','CommandAst',
    'ConstantExpressionAst','ForEachStatementAst','CommandParameterAst','ArrayLiteralAst','StatementBlockAst',
    'MemberExpressionAst','IfStatementAst','BinaryExpressionAst','ThrowStatementAst','TypeExpressionAst')
$init = @('$ErrorActionPreference = ''Stop''', '$ProgressPreference = ''SilentlyContinue''',
    '$cutoff = (Get-Date).ToUniversalTime().AddMinutes(-15)', '$count = 0')
$read = 'Get-CimInstance -ClassName Win32_PrintJob -Property TimeSubmitted,StatusMask'
$outputLine = '''MP-METRIC: custom_print_jobs_stuck={0}'' -f [Math]::Min($count, 9999)'
$matchesJob = '$null -ne $job.TimeSubmitted -and $job.TimeSubmitted.ToUniversalTime() -lt $cutoff -and ($mask -band 6) -ne 0 -and ($mask -band 1121) -eq 0'

function Test-PrintCheck([string]$body) {
    $tokens = $null; $errors = $null
    $ast = [System.Management.Automation.Language.Parser]::ParseInput($body,[ref]$tokens,[ref]$errors)
    if ($errors.Count -or $ast.ScriptRequirements -or $body -match '\{\{|\}\}|\$\{|\$args\b|\$input\b|__[A-Z][A-Z_]+__') { return $false }
    foreach ($node in $ast.FindAll({$true},$true)) {
        $type = $node.GetType().Name
        if ($type -cnotin $nodes) { return $false }
        $source = $node.Extent.Text
        switch ($type) {
            'CommandAst' {
                if ($node.InvocationOperator -ne 'Unknown' -or $source -cnotin 'Get-Date',$read) { return $false }
            }
            'CommandParameterAst' { if ($node.ParameterName -cnotin 'ClassName','Property') { return $false } }
            'VariableExpressionAst' {
                if ($node.Splatted -or $node.VariablePath.UserPath -cnotin 'ErrorActionPreference','ProgressPreference','cutoff','count','job','mask','null') { return $false }
            }
            'MemberExpressionAst' { if ($source -cnotin '$job.StatusMask','$job.TimeSubmitted') { return $false } }
            'InvokeMemberExpressionAst' {
                if ($source -cnotin '(Get-Date).ToUniversalTime()','(Get-Date).ToUniversalTime().AddMinutes(-15)',
                    '$job.TimeSubmitted.ToUniversalTime()','[Math]::Min($count, 9999)') { return $false }
            }
            'TypeExpressionAst' { if ($node.TypeName.FullName -cne 'Math') { return $false } }
            'BinaryExpressionAst' { if ($node.Operator -notin 'And','Ieq','Ine','Ilt','Band','Format') { return $false } }
            'NamedBlockAst' { if ($node.BlockKind -ne 'End' -or -not $node.Unnamed) { return $false } }
        }
    }
    # Pin the positions too. An extra pipeline inside a loop could emit a second sample even if
    # every command, variable and expression it contained was independently allowed.
    $statements = $ast.EndBlock.Statements
    if ($statements.Count -ne 6 -or $statements[5].Extent.Text -cne $outputLine) { return $false }
    for ($i=0; $i -lt $init.Count; $i++) {
        if ($statements[$i].Extent.Text -cne $init[$i]) { return $false }
    }
    $loop = $statements[4]
    if ($loop -isnot [System.Management.Automation.Language.ForEachStatementAst] -or $loop.Variable.Extent.Text -cne '$job' -or
        $loop.Flags -ne 'None' -or $loop.Label -or $loop.Condition.Extent.Text -cne "($read)") { return $false }
    $inner = $loop.Body.Statements
    if ($inner.Count -ne 3 -or $inner[0].Extent.Text -cne '$mask = $job.StatusMask') { return $false }
    foreach ($condition in $inner[1..2]) {
        if ($condition -isnot [System.Management.Automation.Language.IfStatementAst] -or $condition.Clauses.Count -ne 1 -or
            $condition.ElseClause -or $condition.Clauses[0].Item2.Statements.Count -ne 1) { return $false }
    }
    return ($inner[1].Clauses[0].Item1.Extent.Text -ceq '$null -eq $mask' -and
        $inner[1].Clauses[0].Item2.Statements[0].Extent.Text -ceq 'throw ''Print job status is unavailable.''' -and
        $inner[2].Clauses[0].Item1.Extent.Text -ceq $matchesJob -and
        $inner[2].Clauses[0].Item2.Statements[0].Extent.Text -ceq '$count += 1')
}

$cases = [Console]::In.ReadToEnd() | ConvertFrom-Json
foreach ($case in $cases) {
    if ((Test-PrintCheck $case.body) -ne $case.expected) { throw "Unexpected check guard result for $($case.label)" }
}
"Checked $($cases.Count) bodies"
