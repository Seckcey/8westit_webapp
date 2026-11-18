# Parse every statement. Neither a catalog body nor a planted negative is executed.
$ErrorActionPreference = 'Stop'
$nodes = @('ScriptBlockAst','NamedBlockAst','TryStatementAst','CatchClauseAst','StatementBlockAst',
    'IfStatementAst','AssignmentStatementAst','CommandAst','CommandExpressionAst','CommandParameterAst',
    'VariableExpressionAst','StringConstantExpressionAst','ConstantExpressionAst','ExitStatementAst',
    'BinaryExpressionAst','MemberExpressionAst','InvokeMemberExpressionAst','TypeExpressionAst','PipelineAst')
function Test-UndoBody([string]$body) {
    $tokens = $null; $errors = $null
    $ast = [System.Management.Automation.Language.Parser]::ParseInput($body,[ref]$tokens,[ref]$errors)
    if ($errors.Count -or $ast.ScriptRequirements) { return $false }
    $starts = 0
    foreach ($node in $ast.FindAll({$true},$true)) {
        $type = $node.GetType().Name
        if ($type -notin $nodes) { return $false }
        $source = $node.Extent.Text
        switch ($type) {
            'CommandAst' {
                if ($node.InvocationOperator -ne 'Unknown') { return $false }
                if ($source -ceq 'Start-Service -Name Spooler') { $starts++ }
                elseif ($source -cne 'Get-Service -Name Spooler') { return $false }
            }
            'InvokeMemberExpressionAst' {
                if ($source -cnotin '[TimeSpan]::FromSeconds(30)',
                    '$service.WaitForStatus([System.ServiceProcess.ServiceControllerStatus]::Running, [TimeSpan]::FromSeconds(30))') { return $false }
            }
            'MemberExpressionAst' {
                if ($source -cnotin '$service.Status','[System.ServiceProcess.ServiceControllerStatus]::Running') { return $false }
            }
            'TypeExpressionAst' {
                if ($node.TypeName.FullName -cnotin 'TimeSpan','System.ServiceProcess.ServiceControllerStatus') { return $false }
            }
            'AssignmentStatementAst' {
                if ($source -cnotin ('$ErrorActionPreference = ' + "'Stop'"),'$service = Get-Service -Name Spooler') { return $false }
            }
            'VariableExpressionAst' {
                if ($node.Splatted -or $node.VariablePath.UserPath -cnotin 'ErrorActionPreference','service') { return $false }
            }
            'BinaryExpressionAst' { if ($source -cne ('$service.Status -eq ' + "'Running'")) { return $false } }
            'ExitStatementAst' { if ($source -cnotin 'exit 0','exit 1') { return $false } }
        }
    }
    return $starts -eq 1
}
foreach ($case in ([Console]::In.ReadToEnd() | ConvertFrom-Json)) {
    if ((Test-UndoBody $case.body) -ne $case.expected) { throw "Unexpected undo guard result for $($case.label)" }
}
'All undo controls passed'
