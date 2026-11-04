<?php
/** Hardware evidence is separate from command permission and recovery. No model prose is proof. */
declare(strict_types=1);
const MP_HW_CONTACT_PATH='/api/svc/westy_hardware_contact.php';
const MP_HW_CONTACT_CONTEXT='milepost-westy-hardware-contact-v1';
const MP_HW_CODES=['storage_capacity','memory_capacity','hardware_failure','unsupported_hardware'];

function mp_hw_keys(array $value,array $keys): bool
{ $actual=array_keys($value);sort($actual);sort($keys);return $actual===$keys; }
function mp_hw_uuid(mixed $v): bool
{ return is_string($v)&&preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D',$v)===1; }
function mp_hw_hash(mixed $v): bool
{ return is_string($v)&&preg_match('/^[a-f0-9]{64}$/D',$v)===1; }
function mp_hw_stamp(mixed $v): ?int
{
    if(!is_string($v)||preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D',$v)!==1)return null;
    $t=strtotime($v);return $t!==false&&gmdate('Y-m-d\TH:i:s\Z',$t)===$v?$t:null;
}
function mp_hw_text(mixed $v,int $max): bool
{ return is_string($v)&&trim($v)!==''&&mb_check_encoding($v,'UTF-8')&&mb_strlen($v,'UTF-8')<=$max&&preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$v)!==1; }
function mp_hw_json(string $body,int $max=16384): array
{
    if(strlen($body)>$max||!str_starts_with(ltrim($body),'{'))throw new InvalidArgumentException('invalid_request');
    $v=json_decode($body,true,16,JSON_THROW_ON_ERROR);
    // These closed envelopes are flat; escaped spellings of duplicate keys are rejected too.
    preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"\s*:/s',$body,$m);$seen=[];
    foreach($m[1] as $key){$key=json_decode('"'.$key.'"',true,2,JSON_THROW_ON_ERROR);if(isset($seen[$key]))throw new InvalidArgumentException('invalid_request');$seen[$key]=true;}
    if(!is_array($v)||array_is_list($v))throw new InvalidArgumentException('invalid_request');return $v;
}
function mp_hw_binding(array $w,array $a): string
{
    return hash('sha256',json_encode(['milepost-westy-device-binding-v1',(int)$w['tenant_id'],$w['tenant_slug'],
        (int)$a['client_id'],$w['customer_id'],(int)$a['id'],$a['agent_uid'],$w['id'],(int)$w['alert_id'],(int)$w['ticket_id']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
}
function mp_hw_contact_request(array $r): array
{
    if(!mp_hw_keys($r,['schema_version','tenant_slug','customer_id','workflow_key','alert_key','ticket_id','device_id','device_binding_key','finding_key','issue_key','decision_revision','request_key'])
        ||$r['schema_version']!==1||!is_string($r['tenant_slug'])||preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D',$r['tenant_slug'])!==1
        ||!mp_hw_uuid($r['customer_id'])||!mp_hw_uuid($r['workflow_key'])||!mp_hw_uuid($r['finding_key'])||!mp_hw_uuid($r['issue_key'])
        ||!is_string($r['alert_key'])||preg_match('/^alert:[1-9][0-9]{0,9}$/D',$r['alert_key'])!==1||!mp_hw_hash($r['device_binding_key'])
        ||!is_string($r['request_key'])||preg_match('/^[a-f0-9]{32}$/D',$r['request_key'])!==1)throw new InvalidArgumentException('invalid_request');
    foreach(['ticket_id','device_id','decision_revision'] as $k)if(!is_int($r[$k])||$r[$k]<1||$r[$k]>2147483647)throw new InvalidArgumentException('invalid_request');
    return $r;
}
function mp_hw_contact_signature(string $body,string $ts,string $secret,bool $response=false): string
{
    $prefix=$response?MP_HW_CONTACT_CONTEXT.'-response':MP_HW_CONTACT_CONTEXT."\nPOST\n".MP_HW_CONTACT_PATH;
    return hash_hmac('sha256',$prefix."\n".$ts."\n".$body,$secret);
}
function mp_hw_contact_auth(string $body,array $server,string $secret,int $now): void
{
    $ts=$server['HTTP_X_8W_TIMESTAMP']??'';$sig=$server['HTTP_X_8W_SIGNATURE']??'';
    if(strlen($secret)<32||($server['REQUEST_METHOD']??'')!=='POST'||($server['REQUEST_URI']??'')!==MP_HW_CONTACT_PATH
        ||($server['HTTP_X_8W_SERVICE']??'')!=='safeharbor-workflow'||!is_string($ts)||preg_match('/^[1-9][0-9]{8,10}$/D',$ts)!==1
        ||abs($now-(int)$ts)>30||!mp_hw_hash($sig)||!hash_equals(mp_hw_contact_signature($body,$ts,$secret),$sig))throw new RuntimeException('unauthorized');
}
function mp_hw_options(string $code,string $choice): string
{
    $options=match($code){
        'storage_capacity'=>'Have a technician verify the drive interface, serviceability and supported capacity before selecting a larger SSD. Preserve required data with a verified backup and a planned migration. If the device cannot accept a suitable drive, compare a replacement computer.',
        'memory_capacity'=>'Have a technician verify memory slots, supported modules and maximum capacity before selecting more RAM. If the memory cannot be upgraded to the required capacity, compare a replacement computer.',
        'hardware_failure'=>'Have a technician confirm the affected component and replacement compatibility, retain a verified backup, and plan component replacement. Compare a replacement computer if the component is not serviceable.',
        'unsupported_hardware'=>'Verify the required software or device capability against the manufacturer requirements. Compare a compatible component upgrade with a replacement computer after checking support and serviceability.',
        default=>throw new InvalidArgumentException('invalid_constraint'),
    };
    return ($choice==='replace_computer'?'Preferred option: compare a replacement computer. ':'Preferred option: assess a compatible component upgrade. ').$options.' No compatibility, price, purchase or installation has been confirmed.';
}

/** Plain-language measurements for the ticket/client; full structured facts stay in evidence. */
function mp_hw_fact_summary(array $facts): string
{
    $rows=array_is_list($facts)?$facts:[$facts];$parts=[];
    foreach(array_slice($rows,0,4) as $row){
        if(isset($row['drive'],$row['total_bytes'],$row['free_bytes'])){
            $parts[]=$row['drive'].' has '.number_format($row['free_bytes']/1_000_000_000,1).' GB free of '.number_format($row['total_bytes']/1_000_000_000,1).' GB.';
            if(isset($row['temp_eligible_files'],$row['temp_eligible_logical_bytes']))$parts[]='The inspected Windows Temp selection contains '.number_format($row['temp_eligible_files']).' files totaling '.number_format($row['temp_eligible_logical_bytes']/1_000_000,1).' MB in logical lengths. Actual reclaimable space and other storage were not established.';
        }elseif(isset($row['total_kib'],$row['free_kib']))$parts[]='Memory measured '.number_format($row['total_kib']/1_048_576,1).' GiB total and '.number_format($row['free_kib']/1_048_576,1).' GiB free.';
        elseif(($row['disk_status']??null)==='Pred Fail')$parts[]='The physical disk reported predicted failure.';
        elseif(($row['processor_data_width']??null)===32)$parts[]='The physical processor reported a 32-bit data width.';
    }
    return $parts?implode(' ',$parts):'The completed device check is retained for the technician assessment.';
}

/** The legacy runner can interleave one metadata JSON line with one benign PowerShell progress document. */
function mp_hw_metadata_progress_output(string $output): ?array
{
    if(strlen($output)>16384||!class_exists(DOMDocument::class))return null;
    $lines=array_values(array_filter(array_map('trim',preg_split('/\r\n|\r|\n/',trim($output))),static fn($line)=>$line!==''));
    if(count($lines)!==3||count(array_keys($lines,'#< CLIXML',true))!==1)return null;
    $value=null;$progress=null;
    foreach($lines as $line){
        if($line==='#< CLIXML')continue;
        if(str_starts_with($line,'{')&&$value===null){
            try{$value=mp_hw_json($line,4096);}catch(Throwable){return null;}
            if(($value['schema']??null)!=='westy-system-temp-metadata/v2'||count(array_filter($value,'is_array'))>0)return null;
        }elseif(str_starts_with($line,'<Objs')&&$progress===null)$progress=$line;
        else return null;
    }
    if($value===null||$progress===null||array_search('#< CLIXML',$lines,true)>array_search($progress,$lines,true)
        ||preg_match('/<!DOCTYPE|<!ENTITY/i',$progress))return null;
    $xml=new DOMDocument();$xml->resolveExternals=false;$xml->substituteEntities=false;
    if(!@$xml->loadXML($progress,LIBXML_NONET|LIBXML_NOBLANKS))return null;
    $root=$xml->documentElement;$namespace='http://schemas.microsoft.com/powershell/2004/04';
    if(!$root||$root->localName!=='Objs'||$root->namespaceURI!==$namespace||$root->getAttribute('Version')!=='1.1.0.1'
        ||$xml->getElementsByTagName('*')->length>256)return null;
    $records=0;
    foreach($root->childNodes as $node){
        if(!$node instanceof DOMElement||$node->localName!=='Obj'||$node->namespaceURI!==$namespace||$node->getAttribute('S')!=='progress')return null;
        $records++;
    }
    return $records>0?$value:null;
}

/** Extract only measured facts. Ordinary high utilization alone cannot establish an upgrade. */
function mp_hw_measurement(array $job,string $kind): ?array
{
    if(($job['status']??'')!=='done'||!isset($job['exit_code'])||(int)$job['exit_code']!==0||empty($job['finished_at'])
        ||!is_string($job['output']??null)||strlen($job['output'])>1048576)return null;
    try{$v=json_decode(trim($job['output']),true,16,JSON_THROW_ON_ERROR);}catch(Throwable){
        $v=$kind==='storage_capacity'?mp_hw_metadata_progress_output($job['output']):null;
    }
    if(!is_array($v))return null;
    $at=strtotime($job['finished_at'].' UTC');if($at===false)return null;
    $facts=[];
    if($kind==='storage_capacity'&&($v['schema']??null)==='westy-system-temp-metadata/v2'){
        if(($v['deletion_attempted']??null)!==false||($v['file_contents_opened']??null)!==false||($v['scan_complete']??null)!==true
            ||($v['root_verified_non_reparse']??null)!==true||($v['metadata_errors']??null)!==0)return null;
        foreach(['total_bytes','free_bytes','eligible_logical_bytes','eligible_files'] as $k)if(!is_int($v[$k]??null)||$v[$k]<0)return null;
        if($v['total_bytes']<1||$v['free_bytes']>$v['total_bytes'])return null;
        // The endpoint's UTC sample retains its source precision in the digest; wire time is seconds.
        $sample=is_string($v['sampled_utc']??null)?strtotime($v['sampled_utc']):false;
        if($sample===false||$sample>$at+30)return null;$at=$sample;
        $facts=['drive'=>'C:','total_bytes'=>$v['total_bytes'],'free_bytes'=>$v['free_bytes'],
            'temp_eligible_logical_bytes'=>$v['eligible_logical_bytes'],'temp_eligible_files'=>$v['eligible_files'],
            'scope'=>'direct Windows Temp metadata only; logical lengths are not guaranteed reclaimable bytes; other storage was not assessed'];
    }else{
        $rows=array_is_list($v)?$v:[$v];if(count($rows)>256)return null;
        foreach($rows as $row){if(!is_array($row))continue;
            if($kind==='storage_capacity'&&is_string($row['DeviceID']??null)&&preg_match('/^[A-Z]:$/D',$row['DeviceID'])===1
                &&is_int($row['Size']??null)&&$row['Size']>0&&is_int($row['FreeSpace']??null)&&$row['FreeSpace']>=0&&$row['FreeSpace']<=$row['Size'])
                $facts[]=['drive'=>$row['DeviceID'],'total_bytes'=>$row['Size'],'free_bytes'=>$row['FreeSpace']];
            if($kind==='memory_capacity'&&is_int($row['TotalVisibleMemorySize']??null)&&$row['TotalVisibleMemorySize']>0
                &&is_int($row['FreePhysicalMemory']??null)&&$row['FreePhysicalMemory']>=0&&$row['FreePhysicalMemory']<=$row['TotalVisibleMemorySize'])
                $facts[]=['total_kib'=>$row['TotalVisibleMemorySize'],'free_kib'=>$row['FreePhysicalMemory']];
            if($kind==='hardware_failure'&&($row['Status']??null)==='Pred Fail')$facts[]=['disk_status'=>'Pred Fail'];
            if($kind==='unsupported_hardware'){
                // AddressWidth=32 may mean a 32-bit OS on a 64-bit CPU. Only physical DataWidth proves this limit.
                if(($row['DataWidth']??null)!==32)return null;
                $facts[]=['processor_data_width'=>32];
            }
        }
    }
    if(!$facts)return null;
    return ['measured_at'=>gmdate('Y-m-d\TH:i:s\Z',$at),'facts'=>$facts,'source_job_id'=>(int)$job['id'],
        'source_script_sha256'=>hash('sha256',(string)$job['payload']),'source_output_sha256'=>hash('sha256',$job['output'])];
}

/** Eligibility for automatic evidence recognition, never a restriction on other diagnostics. */
function mp_hw_source_kind(string $script): ?string
{
    $known=[
        'Get-CimInstance Win32_LogicalDisk -Filter "DriveType=3" | Select-Object DeviceID,Size,FreeSpace | ConvertTo-Json -Compress'=>'storage_capacity',
        'Get-CimInstance Win32_OperatingSystem | Select-Object TotalVisibleMemorySize,FreePhysicalMemory,LastBootUpTime | ConvertTo-Json -Compress'=>'memory_capacity',
        'Get-CimInstance Win32_DiskDrive | Select-Object Model,Status | ConvertTo-Json -Compress'=>'hardware_failure',
        'Get-CimInstance Win32_Processor | Select-Object DataWidth,AddressWidth | ConvertTo-Json -Compress'=>'unsupported_hardware'];
    if(isset($known[$script]))return $known[$script];
    if(!function_exists('endpoint_shell_script_plan'))return null;
    $plan=endpoint_shell_script_plan($script);if(!$plan||$plan[0]['command']!=='Get-CimInstance')return null;
    foreach($plan[0]['parameters'] as $p)if($p['name']==='ClassName')return match($p['values'][0]??''){
        'Win32_LogicalDisk'=>'storage_capacity','Win32_OperatingSystem'=>'memory_capacity','Win32_DiskDrive'=>'hardware_failure','Win32_Processor'=>'unsupported_hardware',default=>null};
    return null;
}

/** A current explicit per-device update selection supplies the required workload; no invented RAM/SSD minimum. */
function mp_hw_native_requirement(array $agent): ?array
{
    $config=cfg('agent_update',[]);$target=$agent['target_version']??null;$current=$agent['agent_version']??null;
    if(!is_array($config)||empty($config['enabled'])||!is_string($target)||preg_match('/^\d+\.\d+\.\d+$/D',$target)!==1
        ||($config['target_version']??null)!==$target||!is_string($current)||$current===''||!version_compare($target,$current,'>')
        ||!version_compare($target,'1.21.1','>=')||!in_array($agent['update_held']??null,[0,'0'],true)
        ||!str_contains(strtolower((string)($agent['os_name']??'')),'windows'))return null;
    // agent/installer/Product.wxs enforces -arch x64 and VersionNT64 for 1.21.1+.
    return ['capability'=>'selected_milepost_windows_agent','target_version'=>$target,'required_processor_data_width'=>64,'requirement_source'=>'agent/installer/Product.wxs:VersionNT64'];
}
