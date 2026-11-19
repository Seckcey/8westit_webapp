# Parse only. Both the positive bodies and planted controls come in as data.
$ErrorActionPreference = 'Stop'
$nodes = @('ScriptBlockAst','NamedBlockAst','StatementBlockAst','TryStatementAst','CatchClauseAst',
    'ForEachStatementAst','ForStatementAst','IfStatementAst','BreakStatementAst','ThrowStatementAst',
    'AssignmentStatementAst','BinaryExpressionAst','UnaryExpressionAst','CommandAst','CommandParameterAst',
    'CommandExpressionAst','ConvertExpressionAst','TypeConstraintAst','MemberExpressionAst','ParenExpressionAst',
    'PipelineAst','ArrayLiteralAst','HashtableAst','VariableExpressionAst','ConstantExpressionAst',
    'StringConstantExpressionAst','ExitStatementAst')

function Test-ServiceBody([string]$body,[string]$name) {
    if ($name -cnotin 'Audiosrv','WSearch') { return $false }
    $tokens = $null; $errors = $null
    $ast = [Management.Automation.Language.Parser]::ParseInput($body,[ref]$tokens,[ref]$errors)
    if ($errors.Count -or $ast.ScriptRequirements) { return $false }
    $read = "Get-Service -Name $name -ErrorAction Stop"
    $start = "Start-Service -Name $name -ErrorAction Stop -WarningAction SilentlyContinue"
    $restart = "Restart-Service -Name $name -ErrorAction Stop -WarningAction SilentlyContinue"
    $json = 'ConvertTo-Json -Compress -ErrorAction Stop'
    $commands = @($read,$start,$restart,$json,'Start-Sleep -Seconds 1')
    $members = @('$service.Name','$service.Status','$service.StartType','$prestate.name','$prestate.status',
        '$prestate.start_type',"($read).Status")
    $starts = 0; $restarts = 0
    foreach ($node in $ast.FindAll({$true},$true)) {
        $type = $node.GetType().Name
        $source = $node.Extent.Text
        if ($type -cnotin $nodes) { return $false }
        switch ($type) {
            'CommandAst' {
                # Exact command text also pins parameter names, bare literal targets and values.
                if ($node.InvocationOperator -ne 'Unknown' -or $source -cnotin $commands) { return $false }
                if ($source -ceq $start) { $starts++ }
                if ($source -ceq $restart) { $restarts++ }
            }
            'PipelineAst' {
                if ($node.PipelineElements.Count -gt 1 -and $source -cne ('$prestate | ' + $json)) { return $false }
            }
            'MemberExpressionAst' { if ($source -cnotin $members) { return $false } }
            'VariableExpressionAst' {
                if ($node.Splatted -or $node.VariablePath.UserPath -cnotin 'action','prestate','ProgressPreference','seconds','service','status') { return $false }
            }
            'AssignmentStatementAst' {
                if ($node.Operator -ne 'Equals' -or $node.Left.Extent.Text -cnotin '$prestate','$ProgressPreference','$seconds','$service','$status') { return $false }
            }
            'TypeConstraintAst' { if ($node.TypeName.FullName -cnotin 'string','ordered') { return $false } }
            'BinaryExpressionAst' { if ($node.Operator -notin 'Format','Or','Ieq','Ile','Ceq','Cne','Cnotin') { return $false } }
            'UnaryExpressionAst' { if ($source -cne '$seconds++') { return $false } }
            'ExitStatementAst' { if ($source -cnotin 'exit 0','exit 1') { return $false } }
        }
    }
    return $starts -eq 1 -and $restarts -eq 1
}

foreach ($case in ([Console]::In.ReadToEnd() | ConvertFrom-Json)) {
    if ((Test-ServiceBody $case.body $case.name) -ne $case.expected) { throw "Unexpected whole-service guard result for $($case.label)" }
}
'All service controls passed'
