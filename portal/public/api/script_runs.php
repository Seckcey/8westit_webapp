<?php
declare(strict_types=1);
require_once __DIR__ . '/../../lib/script_run_web.php';
$user=script_run_web_user(); $pdo=db();
$json = str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''),'application/json');
try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $data=script_run_public_snapshot(script_run_snapshot($pdo,script_run_id($_GET['id'] ?? null)));
        header('Content-Type: application/json; charset=utf-8'); echo json_encode($data,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE); exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { header('Allow: GET, POST'); http_response_code(405); exit('Use the run form.'); }
    csrf_check();
    $action=$_POST['action'] ?? '';
    if (!is_string($action) || !in_array($action,['create','cancel','pause','resume','release'],true)) throw new InvalidArgumentException('Choose an action from the run page.');
    $allowed=$action==='create'?['action','csrf','request_key','request_hash']:['action','csrf','id','revision','acknowledge'];
    if(array_diff(array_keys($_POST),$allowed)) throw new InvalidArgumentException('Unexpected run fields. Refresh the form.');
    if ($action==='create') {
        $key=$_POST['request_key'] ?? null; $hash=$_POST['request_hash'] ?? null;
        if(!is_string($key)||!is_string($hash)) throw new InvalidArgumentException('Invalid review request.');
        session_start_secure(); $review=$_SESSION['script_run_reviews'][$key] ?? null;
        $presence=$review?script_run_presence(array_column($review['targets'],'agent_id')):[];
        $id=script_run_create($pdo,(int)$user['id'],$key,$hash,$review,$presence);
    } else {
        $id=script_run_id($_POST['id'] ?? null);
        // Give inaccessible IDs the same response for reads and every control, including Cancel.
        script_run_snapshot($pdo,$id);
        $revision=script_run_id($_POST['revision'] ?? null);
        $result=match($action) {
            'cancel'=>script_run_cancel($pdo,$id,(int)$user['id']),
            'pause'=>script_run_pause($pdo,$id,(int)$user['id'],$revision),
            'resume'=>script_run_resume($pdo,$id,(int)$user['id'],$revision),
            'release'=>script_run_release($pdo,$id,(int)$user['id'],$revision,($_POST['acknowledge'] ?? '')==='1'),
        };
        if(isset($result['ok']) && !$result['ok']) throw new ScriptRunRefused($result['error']);
    }
    if($json) { header('Content-Type: application/json; charset=utf-8'); echo json_encode(['ok'=>true,'url'=>'script_run.php?id='.$id]); }
    else header('Location: ../script_run.php?id='.$id, true, 303);
    exit;
} catch(ScriptRunNotFound $e) { http_response_code(404); $error=$e->getMessage(); }
catch(InvalidArgumentException|ScriptRunRefused $e) { http_response_code(409); $error=script_run_control_error($e->getMessage()); }
catch(ScriptRunUnavailable $e) { http_response_code(503); $error='Script runs are temporarily unavailable. Retry this same request to check whether it was accepted.'; }
catch(Throwable $e) { http_response_code(503); $error='Could not confirm the request. Retry this same request to check whether it was accepted.'; }
if($json || ($_SERVER['REQUEST_METHOD'] ?? 'GET')==='GET') {
    header('Content-Type: application/json; charset=utf-8'); echo json_encode(['error'=>$error]);
} else {
    // No script body, database exception or submitted identity is reflected in the error page.
    header('Content-Type: text/plain; charset=utf-8');
    echo $error . "\nReturn to the review and retry the same request, or open Script runs to check its results.";
}
