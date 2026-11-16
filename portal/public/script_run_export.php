<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/script_run_web.php';
$user=script_run_web_user();
try {
    $id=script_run_id($_GET['id'] ?? null); $filter=script_run_filter($_GET['filter'] ?? 'all');
    $search=$_GET['search'] ?? ''; if(!is_string($search)||mb_strlen($search)>200) throw new InvalidArgumentException('Invalid filter.');
    $pdo=db();
    $export=script_run_retry_transaction($pdo,static function() use($pdo,$id,$filter,$search,$user): array {
        $data=script_run_read($pdo,$id);
        $rows=array_values(array_filter($data['rows'],static fn(array $row): bool=>($filter==='all'||$row['category']===$filter)
            && ($search===''||mb_stripos($row['name'].' '.$row['client'],$search)!==false)));
        $generated=(string)$pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        script_run_audit($pdo,(int)$user['id'],null,'exported',['run_id'=>$id,'rows'=>count($rows),'scope'=>$filter,
            'generated_at'=>$generated,'search_sha256'=>hash('sha256',$search)]);
        return ['run'=>$data['run'],'rows'=>$rows,'generated'=>$generated];
    });
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="script-run-'.$id.'.csv"');
    $out=fopen('php://output','wb'); fwrite($out,"\xEF\xBB\xBF");
    fputcsv($out,['Run','Script','Version','Client','Computer','Result','Reason','Exit code','Created UTC','Sent UTC','Finished UTC','Output available','Generated UTC'],',','"','');
    foreach($export['rows'] as $row) fputcsv($out,[$id,script_run_csv_text($export['run']['script_name']),(int)$export['run']['script_version'],
        script_run_csv_text($row['client']),script_run_csv_text($row['name']),script_run_csv_text($row['label']),script_run_csv_text($row['reason']),
        $row['exit'],$export['run']['created_at'],$row['sent_at'],$row['finished_at'],$row['output_available']?'Yes':'No',$export['generated']],',','"','');
    fclose($out);
} catch(ScriptRunNotFound $e) { http_response_code(404); echo 'Run not found.'; }
catch(InvalidArgumentException $e) { http_response_code(400); echo 'Choose a result filter from the run page.'; }
catch(Throwable $e) { http_response_code(503); echo 'Could not export results. Try again.'; }
