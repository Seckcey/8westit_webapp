<?php
/** Signed-in client settings. Evidence records never participate in execution decisions. */
declare(strict_types=1);
require_once __DIR__.'/westy_autonomy.php';

const CLIENT_AUTONOMY_UPLOAD_MAX=20*1024*1024;

function client_autonomy_labels():array
{
    return [
        'C0'=>['Checks (read only)','Read computer details and check for problems.'],
        'C1'=>['Reviewed low-risk fixes','Use a reviewed fix, such as print-service recovery.'],
        'C2-updates'=>['Windows and driver updates','Install the exact updates found by this case.'],
        'C2'=>['Maintenance fixes','Use a reviewed maintenance fix that cannot be undone. Westy can clear a stuck print queue and discard pending jobs, restart an overdue computer and close open programs, or clean up older Windows components on a critically low system drive. With “Ask first” or “Automatic when the reviewer clears it”, a person approves each run. Only “Automatic unless the reviewer refuses” allows it to run unattended.'],
        'C3'=>['System changes','Use supported recipes that change the system when available.'],
        'C4'=>['Commands Westy writes itself','Run a command Westy creates for the task.'],
    ];
}
function client_autonomy_level_labels():array
{
    return ['off'=>'Off','propose'=>'Ask first','auto_notify'=>'Automatic when the reviewer clears it','auto'=>'Automatic unless the reviewer refuses'];
}
function client_autonomy_find(PDO $pdo,int $client):?array
{
    // The presence of the zone column distinguishes an installed UTC default from an older schema.
    $row = tenant_query($pdo,'SELECT * FROM clients WHERE tenant_id=? AND id=?',[tenant_require(),$client])->fetch(PDO::FETCH_ASSOC);
    return $row ? array_intersect_key($row, ['id'=>true,'name'=>true,'update_time_zone'=>true]) : null;
}

/** Only this page accepts a preview parameter alongside the canonical client id. */
function client_autonomy_requested_id(array $query, ?string $rawQuery): ?int
{
    if (array_key_exists('preview_zone', $query)) {
        if (!is_string($query['preview_zone']) || strlen($query['preview_zone']) > 64) return null;
        if ($rawQuery !== null) {
            $parts = explode('&', $rawQuery);
            if (count($parts) !== 2) return null;
            [$idPart, $zonePart] = str_starts_with($parts[0], 'id=') ? $parts : array_reverse($parts);
            $prefix = 'preview_zone=';
            if (!str_starts_with($zonePart, $prefix) || urldecode(substr($zonePart, strlen($prefix))) !== $query['preview_zone']) return null;
            $rawQuery = $idPart;
        }
        unset($query['preview_zone']);
    }
    return client_dashboard_requested_id($query, $rawQuery);
}
function client_autonomy_reason(string $reason):string
{
    $reason=trim($reason);
    if($reason===''||mb_strlen($reason)>255)throw new DomainException('Give a short reason, up to 255 characters.');
    return $reason;
}

/** Every act owns its tenant transaction. Identity is taken only from the signed-in session and
 * rechecked under lock. Recipe Stop's cancellation UPDATE can hold shared agent membership locks
 * alongside the client policy lock until commit.
 */
function client_autonomy_write(PDO $pdo,int $client,bool $admin,callable $write):mixed
{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new DomainException('Use the signed-in form to change these settings.');
    $user=current_user();
    if(!$user||(int)($user['tenant_id']??0)!==tenant_require())throw new DomainException('Sign in to this MSP to continue.');
    csrf_check();
    if($pdo->inTransaction())throw new LogicException('Client settings require their own transaction');
    return mp_active_tenant_write($pdo,tenant_require(),static function()use($pdo,$client,$admin,$write,$user):mixed{
        $suffix=westy_stop_lock($pdo);
        $actor=tenant_query($pdo,"SELECT id,role FROM users WHERE tenant_id=? AND id=? AND is_active=1 AND role IN ('admin','tech')".$suffix,
            [tenant_require(),$user['id']])->fetch(PDO::FETCH_ASSOC);
        if(!$actor||($admin&&$actor['role']!=='admin'))throw new DomainException('Only a current MSP administrator can do that.');
        return $write($actor,client_autonomy_locked_row($pdo,$client));
    });
}
/** The client lock also serializes concurrent creation of the first policy row. */
function client_autonomy_locked_row(PDO $pdo,int $client):array
{
    if(!$pdo->inTransaction())throw new LogicException('Client settings need a transaction.');
    $owned=tenant_query($pdo,'SELECT id FROM clients WHERE tenant_id=? AND id=?'.westy_stop_lock($pdo),
        [tenant_require(),$client])->fetchColumn();
    if(!$owned)throw new DomainException('Client unavailable.',404);
    $read=westy_client_policy_row($pdo,$client);
    if(!$read['installed'])throw new DomainException('Autonomy settings are not installed yet.');
    if($read['row']!==null)return $read['row'];
    $old=['tenant_id'=>tenant_require(),'client_id'=>$client,'revision'=>0,'stopped_at'=>null,'stopped_by'=>null,
        'updates_paused_at'=>null,'updates_paused_until'=>null,'updates_paused_by'=>null,'updates_stopped_at'=>null,'updates_stopped_by'=>null,
        'updated_by'=>null,'reason'=>'Existing defaults','updated_at'=>null];
    foreach(westy_autonomy_columns() as $class=>$column)$old[$column]=westy_autonomy_defaults()[$class];
    return $old;
}
function client_autonomy_revision(array $old,int $revision):void
{
    if($revision<0||(int)$old['revision']!==$revision)throw new DomainException('These settings changed. Reload before saving.');
}
function client_autonomy_store(PDO $pdo,array $old,array $next,array $actor,string $reason,?int $now=null):array
{
    $next['revision']=(int)$old['revision']+1;$next['updated_by']=$actor['id']===null?null:(int)$actor['id'];
    $next['reason']=client_autonomy_reason($reason);$next['updated_at']=gmdate('Y-m-d H:i:s',$now);
    $columns=[...array_values(westy_autonomy_columns()),'revision','stopped_at','stopped_by','updates_paused_at','updates_paused_until',
        'updates_paused_by','updates_stopped_at','updates_stopped_by','updated_by','reason','updated_at'];
    $params=array_map(static fn(string $column):mixed=>$next[$column],$columns);
    if((int)$old['revision']===0){
        $write=tenant_query($pdo,'INSERT INTO client_autonomy_policies(tenant_id,client_id,level_c0,level_c1,level_c2_updates,level_c2,level_c3,level_c4,
            revision,stopped_at,stopped_by,updates_paused_at,updates_paused_until,updates_paused_by,updates_stopped_at,updates_stopped_by,updated_by,reason,updated_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[tenant_require(),$old['client_id'],...$params]);
    }else{
        $write=tenant_query($pdo,'UPDATE client_autonomy_policies SET '.implode(',',array_map(static fn(string $column):string=>$column.'=?',$columns))
            .' WHERE tenant_id=? AND client_id=? AND revision=?',[...$params,tenant_require(),$old['client_id'],$old['revision']]);
    }
    if($write->rowCount()!==1)throw new DomainException('These settings changed. Reload before saving.');
    return $next;
}
function client_autonomy_audit_detail(array $old,array $next):string
{
    return json_encode(['client_id'=>(int)$old['client_id'],'old'=>$old,'new'=>$next],JSON_THROW_ON_ERROR);
}

function client_autonomy_lower_step(string $level):?string
{
    return match($level){'auto'=>'auto_notify','auto_notify'=>'propose','propose','off'=>null,
        default=>throw new DomainException('Unknown saved autonomy level.')};
}
/** Recheck the trusted actor and the locked policy before either cron writer stores a change. */
function client_autonomy_supervisor_row(PDO $pdo,int $client):array
{
    $actor=ai_staff_current();
    $old=client_autonomy_locked_row($pdo,$client);
    ai_staff_sponsor_now($pdo);
    $member=ai_staff_member($pdo,'supervisor',true);
    if(!$actor || !$member || $member['status']!=='active' || $actor['role_key']!=='supervisor'
        || ai_staff_stamp($pdo,tenant_require())!==(int)$member['id'] || !ai_staff_enabled($pdo)
        || (cfg('westy_supervisor',[])['enabled']??true)===false)throw new DomainException('Supervisor unavailable.');
    return $old;
}
function client_autonomy_supervisor_demote(PDO $pdo,int $client,string $class,string $reason,?int $now=null):?array
{
    if($class==='C0')throw new DomainException('The Supervisor cannot lower read-only checks.');
    $old=client_autonomy_supervisor_row($pdo,$client);
    $column=westy_autonomy_columns()[$class]??throw new DomainException('Unknown action class.');
    $from=$old[$column];
    $to=client_autonomy_lower_step($from);
    if($to===null)return null;
    $next=$old;
    $next[$column]=$to;
    if(array_diff_assoc($next,$old)!==[$column=>$to] || !in_array($to,['auto_notify','propose'],true)
        || array_search($to,westy_autonomy_levels(),true)!==array_search($from,westy_autonomy_levels(),true)-1)
        throw new LogicException('A Supervisor demotion must lower exactly one class by one step.');
    $stored=client_autonomy_store($pdo,$old,$next,['id'=>null],$reason,$now);
    return ['from'=>$from,'to'=>$to,'revision'=>$stored['revision']];
}
function client_autonomy_supervisor_stop(PDO $pdo,int $client,string $reason,?int $now=null):?array
{
    $old=client_autonomy_supervisor_row($pdo,$client);
    if($old['stopped_at']!==null)return null;
    $next=$old;
    $next['stopped_at']=gmdate('Y-m-d H:i:s',$now);
    $next['stopped_by']=null;
    $stored=client_autonomy_store($pdo,$old,$next,['id'=>null],$reason,$now);
    return ['from'=>'running','to'=>'stopped','revision'=>$stored['revision']];
}
function client_autonomy_save_levels(PDO $pdo,int $client,int $revision,array $levels,string $reason):array
{
    if(count($levels)!==count(westy_autonomy_classes())||array_diff(array_keys($levels),westy_autonomy_classes()))
        throw new DomainException('Choose a level for each kind of work.');
    foreach($levels as $level)if(!in_array($level,westy_autonomy_levels(),true))throw new DomainException('Choose a listed level.');
    $reason=client_autonomy_reason($reason);
    return client_autonomy_write($pdo,$client,true,static function(array $actor,array $old)use($pdo,$revision,$levels,$reason):array{
        client_autonomy_revision($old,$revision);$next=$old;$raises=[];$sponsored=false;
        foreach(westy_autonomy_columns() as $class=>$column){
            $before=array_search($old[$column],westy_autonomy_levels(),true);$after=array_search($levels[$class],westy_autonomy_levels(),true);
            if($before===false)throw new DomainException('The saved levels need review before they can be changed.');
            if($after>$before){
                if($actor['role']!=='admin')throw new DomainException('Only a current MSP administrator can raise a level.');
                // Every raise above Ask first goes in the AI ledger with who raised it.
                if($after>1)$raises[$class]=['old'=>$old[$column],'new'=>$levels[$class]];
                // Going above what this kind of work does today needs someone responsible. Putting a
                // lowered level back to today's default does not: with no sponsor the gate holds
                // each kind of work at that default anyway (westy_autonomy_tenant_limits).
                if($after>array_search(westy_autonomy_defaults()[$class],westy_autonomy_levels(),true))$sponsored=true;
            }
            $next[$column]=$levels[$class];
        }
        if($sponsored&&!westy_sponsor_active($pdo,true))throw new DomainException('An active sponsor must accept responsibility before you raise these levels.');
        $next=client_autonomy_store($pdo,$old,$next,$actor,$reason);
        mp_audit_write($pdo,tenant_require(),(int)$actor['id'],null,'client_autonomy_levels',client_autonomy_audit_detail($old,$next),'',true);
        if($raises){
            require_once __DIR__.'/ai_staff.php';
            if(ai_staff_installed($pdo)&&($member=ai_staff_member($pdo,'l1_tech',true))){
                foreach($raises as $class=>$change)ai_staff_action($pdo,$member,'recorded','autonomy_raised',
                    ['actor_user_id'=>(int)$actor['id'],'client_id'=>(int)$old['client_id'],'client_policy_rev'=>$next['revision'],
                        'action_class'=>$class,'detail'=>['class'=>$class]+$change]);
            }
        }
        return $next;
    });
}
function client_autonomy_stop(PDO $pdo,int $client):array
{
    return client_autonomy_write($pdo,$client,false,static function(array $actor,array $old)use($pdo):array{
        $next=$old;$next['stopped_at']=gmdate('Y-m-d H:i:s');$next['stopped_by']=(int)$actor['id'];
        $next=client_autonomy_store($pdo,$old,$next,$actor,'Stopped by signed-in staff');
        mp_audit_write($pdo,tenant_require(),(int)$actor['id'],null,'client_autonomy_stop',client_autonomy_audit_detail($old,$next),'',true);
        return $next;
    });
    // S1 cancellation depends on an entire queue being stopped. The client delivery fence is the
    // guarantee here; a separate cancellation path must not stop other clients in the same queue.
}
function client_autonomy_resume(PDO $pdo,int $client,int $revision):array
{
    return client_autonomy_write($pdo,$client,true,static function(array $actor,array $old)use($pdo,$revision):array{
        client_autonomy_revision($old,$revision);$next=$old;$next['stopped_at']=null;$next['stopped_by']=null;
        $next=client_autonomy_store($pdo,$old,$next,$actor,'Resumed by signed-in administrator');
        mp_audit_write($pdo,tenant_require(),(int)$actor['id'],null,'client_autonomy_resume',client_autonomy_audit_detail($old,$next),'',true);
        return $next;
    });
}
function client_updates_blocked(array $policy, int $nowTs): ?string
{
    if (isset($policy['stopped_at'])) return 'client_stopped';
    if (isset($policy['updates_stopped_at'])) return 'updates_stopped';
    $pauseEnd = $policy['updates_paused_until'] ?? null;
    if (($pauseEnd === null && isset($policy['updates_paused_at']))
        || ($pauseEnd !== null && $pauseEnd > gmdate('Y-m-d H:i:s', $nowTs))) return 'updates_paused';
    return null;
}

function client_update_time_zone_set(PDO $pdo, int $client, ?string $zone): void
{
    require_once __DIR__.'/patch_schedule.php';
    client_autonomy_write($pdo, $client, true, static function (array $actor) use ($pdo, $client, $zone): void {
        if (!patch_schedule_zone_valid($zone)) throw new DomainException('Time zone not recognised.');
        $tenant = tenant_require();
        $prior = tenant_query($pdo, 'SELECT update_time_zone FROM clients WHERE tenant_id=? AND id=?', [$tenant,$client])->fetchColumn();
        $next = $zone === '' || $zone === 'UTC' ? null : $zone;
        tenant_query($pdo, 'UPDATE clients SET update_time_zone=? WHERE tenant_id=? AND id=?', [$next,$tenant,$client]);
        mp_audit_write($pdo, $tenant, (int)$actor['id'], null, 'client_update_time_zone', json_encode([
            'client_id'=>$client, 'old'=>['update_time_zone'=>$prior], 'new'=>['update_time_zone'=>$next],
        ], JSON_THROW_ON_ERROR), '', true);
    });
}

function client_updates_stop(PDO $pdo,int $client):array
{
    return client_autonomy_write($pdo,$client,false,static function(array $actor,array $old)use($pdo):array{
        $next=$old;$next['updates_stopped_at']=gmdate('Y-m-d H:i:s');$next['updates_stopped_by']=(int)$actor['id'];
        $next=client_autonomy_store($pdo,$old,$next,$actor,'Updates stopped by signed-in staff');
        mp_audit_write($pdo,tenant_require(),(int)$actor['id'],null,'client_updates_stop',client_autonomy_audit_detail($old,$next),'',true);
        return $next;
    });
}
/** Date controls explicitly use UTC. Reject normalized invalid dates and past pause deadlines. */
function client_autonomy_date(string $value,bool $optional=false):?string
{
    if($optional&&$value==='')return null;
    $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,new DateTimeZone('UTC'));
    if(!$date||$date->format('Y-m-d\TH:i')!==$value)throw new DomainException('Enter a valid date and time in UTC.');
    return $date->format('Y-m-d H:i:s');
}
function client_updates_pause(PDO $pdo,int $client,?string $until):array
{
    $date=$until===null?null:DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$until,new DateTimeZone('UTC'));
    if($until!==null&&(!$date||$date->format('Y-m-d H:i:s')!==$until||$until<=gmdate('Y-m-d H:i:s')))
        throw new DomainException('Choose a future time, or leave it blank to pause until resumed.');
    return client_autonomy_write($pdo,$client,false,static function(array $actor,array $old)use($pdo,$until):array{
        if($actor['role']!=='admin'&&$old['updates_paused_at']!==null&&$until!==null
            &&($old['updates_paused_until']===null||$until<$old['updates_paused_until']))
            throw new DomainException('Only a current MSP administrator can shorten a pause.');
        $next=$old;$next['updates_paused_at']=gmdate('Y-m-d H:i:s');$next['updates_paused_until']=$until;$next['updates_paused_by']=(int)$actor['id'];
        $next=client_autonomy_store($pdo,$old,$next,$actor,'Updates paused by signed-in staff');
        mp_audit_write($pdo,tenant_require(),(int)$actor['id'],null,'client_updates_pause',client_autonomy_audit_detail($old,$next),'',true);
        return $next;
    });
}
function client_updates_resume(PDO $pdo,int $client,int $revision):array
{
    return client_autonomy_write($pdo,$client,true,static function(array $actor,array $old)use($pdo,$revision):array{
        client_autonomy_revision($old,$revision);$next=$old;
        foreach(['updates_paused_at','updates_paused_until','updates_paused_by','updates_stopped_at','updates_stopped_by'] as $column)$next[$column]=null;
        $next=client_autonomy_store($pdo,$old,$next,$actor,'Updates resumed by signed-in administrator');
        mp_audit_write($pdo,tenant_require(),(int)$actor['id'],null,'client_updates_resume',client_autonomy_audit_detail($old,$next),'',true);
        return $next;
    });
}
function client_autonomy_document_hash(array $upload):string
{
    if(($upload['error']??null)!==UPLOAD_ERR_OK||!is_string($upload['tmp_name']??null)||!is_uploaded_file($upload['tmp_name']))
        throw new DomainException('Choose a document up to 20 MB.');
    $size=filesize($upload['tmp_name']);
    if($size===false||$size<1||$size>CLIENT_AUTONOMY_UPLOAD_MAX)throw new DomainException('Choose a document up to 20 MB.');
    $hash=hash_file('sha256',$upload['tmp_name']);
    if($hash===false)throw new DomainException('The document could not be read.');
    return $hash;
}
function client_autonomy_consents(PDO $pdo,int $client):array
{
    return tenant_query($pdo,'SELECT * FROM client_autonomy_consents WHERE tenant_id=? AND client_id=? ORDER BY id DESC',
        [tenant_require(),$client])->fetchAll(PDO::FETCH_ASSOC);
}
function client_autonomy_consent_add(PDO $pdo,int $client,string $name,string $email,array $classes,string $effective,?string $expires):int
{
    $name=trim($name);$email=strtolower(trim($email));
    if($name===''||mb_strlen($name)>128)throw new DomainException('Enter the signer name, up to 128 characters.');
    if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))throw new DomainException('Enter a valid signer email, or leave it blank.');
    if(!$classes||array_diff($classes,westy_autonomy_classes())||count(array_unique($classes))!==count($classes))throw new DomainException('Choose the kinds of work named in the document.');
    if($expires!==null&&$expires<=$effective)throw new DomainException('The end date must be after the start date.');
    return client_autonomy_write($pdo,$client,true,static function(array $actor,array $old)use($pdo,$name,$email,$classes,$effective,$expires):int{
        $hash=client_autonomy_document_hash($_FILES['document']??[]);
        tenant_query($pdo,'INSERT INTO client_autonomy_consents(tenant_id,client_id,signer_name,signer_email_sha256,classes,document_sha256,effective_at,expires_at,recorded_by,recorded_at)
            VALUES(?,?,?,?,?,?,?,?,?,?)',[tenant_require(),$old['client_id'],$name,$email===''?null:hash('sha256',$email),json_encode(array_values($classes),JSON_THROW_ON_ERROR),
                $hash,$effective,$expires,$actor['id'],gmdate('Y-m-d H:i:s')]);
        $id=(int)$pdo->lastInsertId();
        mp_audit_write($pdo,tenant_require(),(int)$actor['id'],null,'client_autonomy_consent',json_encode(
            ['client_id'=>$old['client_id'],'old'=>null,'new'=>['consent_id'=>$id,'signer_name'=>$name,
                'signer_email_sha256'=>$email===''?null:hash('sha256',$email),'classes'=>array_values($classes),'document_sha256'=>$hash,
                'effective_at'=>$effective,'expires_at'=>$expires,'recorded_by'=>(int)$actor['id']]],JSON_THROW_ON_ERROR),'',true);
        return $id;
    });
}
function client_autonomy_consent_revoke(PDO $pdo,int $client,int $id):void
{
    client_autonomy_write($pdo,$client,true,static function(array $actor,array $old)use($pdo,$id):void{
        $record=tenant_query($pdo,'SELECT * FROM client_autonomy_consents WHERE tenant_id=? AND client_id=? AND id=?'.westy_stop_lock($pdo),
            [tenant_require(),$old['client_id'],$id])->fetch(PDO::FETCH_ASSOC);
        if(!$record)throw new DomainException('Consent record unavailable.',404);
        if($record['revoked_at']!==null)throw new DomainException('This record has already been revoked.');
        $now=gmdate('Y-m-d H:i:s');
        tenant_query($pdo,'UPDATE client_autonomy_consents SET revoked_at=?,revoked_by=? WHERE tenant_id=? AND client_id=? AND id=?',
            [$now,$actor['id'],tenant_require(),$old['client_id'],$id]);
        mp_audit_write($pdo,tenant_require(),(int)$actor['id'],null,'client_autonomy_consent_revoke',json_encode(
            ['client_id'=>$old['client_id'],'consent_id'=>$id,'old'=>['revoked_at'=>null],'new'=>['revoked_at'=>$now,'revoked_by'=>$actor['id']]],JSON_THROW_ON_ERROR),'',true);
    });
}

function client_autonomy_recipe_allow(PDO $pdo, int $client, int $revision, string $catalogKey, string $reason): void
{
    // Any future unattended rollout needs fresh consent. Earlier allow rows must never count.
    if ($catalogKey === 'fix_compact_os') throw new DomainException('A technician approves each CompactOS run.');
    if (!in_array($catalogKey, WESTY_ALLOW_RECIPES, true) || !isset(MP_SCRIPT_CATALOG_PINS[$catalogKey])) throw new DomainException('Unknown fix.');
    client_autonomy_write($pdo, $client, true, static function (array $actor, array $old) use ($pdo, $client, $revision, $catalogKey, $reason): void {
        if (!function_exists('ai_staff_current')) require_once __DIR__.'/ai_staff.php';
        if (ai_staff_current() !== null) throw new DomainException('A signed-in administrator must allow this fix.');
        client_autonomy_revision($old, $revision);
        client_autonomy_store($pdo, $old, $old, $actor, $reason);
        mp_audit_write($pdo, tenant_require(), (int)$actor['id'], null, 'client_recipe_allow',
            westy_recipe_allow_detail($client, $catalogKey, MP_SCRIPT_CATALOG_PINS[$catalogKey], 'allowed'), '', true);
    });
}

function client_autonomy_recipe_stop(PDO $pdo, int $client, int $revision, string $catalogKey, string $reason): void
{
    if (!in_array($catalogKey, WESTY_ALLOW_RECIPES, true) || !isset(MP_SCRIPT_CATALOG_PINS[$catalogKey])) throw new DomainException('Unknown fix.');
    client_autonomy_write($pdo, $client, false, static function (array $actor, array $old) use ($pdo, $client, $catalogKey, $reason): void {
        client_autonomy_store($pdo, $old, $old, $actor, trim($reason) === '' ? 'Stopped by signed-in staff' : $reason);
        mp_audit_write($pdo, tenant_require(), (int)$actor['id'], null, 'client_recipe_allow',
            westy_recipe_allow_detail($client, $catalogKey, MP_SCRIPT_CATALOG_PINS[$catalogKey], 'stopped'), '', true);
        require_once __DIR__.'/repair_execution.php';
        westy_recipe_allow_cancel_queued($pdo, $client, $catalogKey);
    });
}
