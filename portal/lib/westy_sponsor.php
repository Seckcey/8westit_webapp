<?php
/** Responsibility for unattended Westy work is accepted only by a signed-in administrator. */
declare(strict_types=1);
require_once __DIR__.'/westy_stop.php';

function westy_sponsor_active(PDO $pdo,bool $lock=false):?array
{
    try{
        if($lock&&!$pdo->inTransaction())return null;
        $suffix=$lock&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        return tenant_query($pdo,"SELECT s.* FROM westy_tenant_sponsors s
            JOIN users u ON u.id=s.user_id AND u.tenant_id=s.tenant_id
            WHERE s.tenant_id=? AND s.revoked_at IS NULL AND s.accepted_at IS NOT NULL
            AND u.is_active=1 AND u.role='admin'".$suffix,[tenant_require()])->fetch(PDO::FETCH_ASSOC)?:null;
    }catch(Throwable $e){if(westy_stop_retryable_database_error($e))throw $e;return null;}
}

/** The settings POST is the only acceptance writer. No caller can supply an actor or sponsor id.
 * The page holds diag_lock(queue); tests exercise this same authenticated POST seam.
 */
function westy_sponsor_settings_post(PDO $pdo):void
{
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')throw new RuntimeException('Sponsor changes require a signed-in POST.');
    $user=current_user();
    if(!$user||($user['role']??null)!=='admin'||(int)($user['tenant_id']??0)!==tenant_require())
        throw new RuntimeException('Only a current MSP administrator can change the sponsor.');
    csrf_check();
    if(isset($_POST['user_id'])||isset($_POST['sponsor_user_id']))throw new InvalidArgumentException('You can accept responsibility only for yourself.');
    $action=$_POST['action']??null;
    if(!in_array($action,['sponsor_accept','sponsor_withdraw'],true))throw new InvalidArgumentException('Choose a listed sponsor action.');
    mp_active_tenant_write($pdo,tenant_require(),static function()use($pdo,$user,$action):void{
        $tid=tenant_require();$uid=(int)$user['id'];
        $suffix=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $actor=tenant_query($pdo,"SELECT id FROM users WHERE tenant_id=? AND id=? AND is_active=1 AND role='admin'".$suffix,[$tid,$uid])->fetchColumn();
        if($actor===false)throw new RuntimeException('Only a current MSP administrator can change the sponsor.');
        $old=tenant_query($pdo,'SELECT * FROM westy_tenant_sponsors WHERE tenant_id=?'.$suffix,[$tid])->fetch(PDO::FETCH_ASSOC);
        $now=gmdate('Y-m-d H:i:s');
        mp_audit_write($pdo,$tid,$uid,null,$action==='sponsor_accept'?'westy_sponsor_accepted':'westy_sponsor_withdrawn',
            'user='.$uid.' previous_user='.($old['user_id']??'none').' previous_audit='.($old['audit_id']??'none'),'',true);
        $audit=(int)$pdo->lastInsertId();
        if($audit<1)throw new RuntimeException('Sponsor audit was not recorded.');
        if($action==='sponsor_withdraw'){
            if($old)tenant_query($pdo,'UPDATE westy_tenant_sponsors SET revoked_at=?,revoked_by=?,updated_at=? WHERE tenant_id=?',[$now,$uid,$now,$tid]);
        }elseif($old){
            tenant_query($pdo,'UPDATE westy_tenant_sponsors SET user_id=?,accepted_at=?,recorded_by=?,audit_id=?,revoked_at=NULL,revoked_by=NULL,updated_at=? WHERE tenant_id=?',[$uid,$now,$uid,$audit,$now,$tid]);
        }else{
            tenant_query($pdo,'INSERT INTO westy_tenant_sponsors(tenant_id,user_id,accepted_at,recorded_by,audit_id,updated_at) VALUES(?,?,?,?,?,?)',[$tid,$uid,$now,$uid,$audit,$now]);
        }
        if($action==='sponsor_accept'){
            require_once __DIR__.'/ai_staff.php';
            ai_staff_roster_ensure($pdo,$uid);
        }
    });
}
