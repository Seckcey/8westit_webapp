<?php
/** Personal execution preferences. Missing guard means Allow; missing YOLO means on. */
declare(strict_types=1);

function endpoint_execution_preferences_decode(?string $json): array
{
    if ($json === null) return ['restrictions'=>endpoint_terminal_restriction_defaults(),'execution_guard'=>'allow','yolo'=>true];
    $value=json_decode($json,true,8,JSON_THROW_ON_ERROR);
    if (!is_array($value)) throw new InvalidArgumentException('Invalid tool preferences');
    $guard=$value['execution_guard']??'allow';
    // Stored null follows the specified null-coalescing default; API writes require a bool.
    $yolo=$value['yolo']??true;
    unset($value['execution_guard'],$value['yolo']);
    if (!in_array($guard,['allow','deny'],true)) throw new InvalidArgumentException('Invalid execution guard preference');
    if (!is_bool($yolo)) throw new InvalidArgumentException('Invalid YOLO preference');
    return ['restrictions'=>endpoint_terminal_restrictions($value),'execution_guard'=>$guard,'yolo'=>$yolo];
}

/** Callers pass an authenticated customer actor, never tool-supplied preference data.
 * Staff/background execution ownership has no customer preference override.
 */
function endpoint_execution_guard_allows(PDO $pdo, ?array $actor): bool
{
    if ($actor===null || !empty($actor['job_id']) || ($actor['origin_channel']??'portal')==='alert') return false;
    $scope=isset($actor['actor_scope_json'])?json_decode($actor['actor_scope_json'],true,16,JSON_THROW_ON_ERROR):$actor;
    $tenant=(int)($actor['tenant_id']??$scope['tenant_id']??0);
    $client=(int)($actor['client_id']??$scope['client_id']??0);
    $subject=$scope['subject']??null;
    if ($tenant!==tenant_require() || $client<1 || !is_string($subject) || $subject==='')
        throw new LogicException('Execution preference requires authenticated customer scope');
    return endpoint_execution_guard_subject_allows($pdo,$client,$subject);
}

/** Read only. The caller has already authenticated this subject for the current tenant/client. */
function endpoint_execution_guard_subject_allows(PDO $pdo,int $client,string $subject): bool
{
    $tenant=tenant_require();
    if($client<1||$subject==='')throw new LogicException('Execution preference requires an identified subject');
    try {
        $json=tenant_query($pdo,'SELECT tool_restrictions_json FROM endpoint_shell_preferences WHERE tenant_id=? AND client_id=? AND subject=?'
            .($pdo->inTransaction()?' FOR UPDATE':''),[$tenant,$client,$subject])->fetchColumn();
    } catch (PDOException $error) {
        // A deployment predating optional preferences has never saved a Deny.
        if (in_array($error->errorInfo[1]??0,[1054,1146],true)) return true;
        throw $error;
    }
    if ($json===false || $json===null) return true;
    $value=json_decode($json,true,8,JSON_THROW_ON_ERROR);
    $guard=$value['execution_guard']??'allow';
    if (!in_array($guard,['allow','deny'],true)) throw new RuntimeException('Invalid execution guard preference');
    return $guard==='allow';
}
