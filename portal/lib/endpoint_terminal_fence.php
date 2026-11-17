<?php
/** S0b: the customer/Companion terminal path follows the S0 fence (westy_autonomy.php).
 *
 * A model-written command runs without a person only when the server can rebuild its exact bytes
 * (a catalog check or a compiled plan) and the command runs in the customer's own user context.
 * Everything else needs the customer's single-use approval of the exact request. The reviewer can
 * only tighten. A saved YOLO choice is a standing preference, not an approval of exact bytes, so it
 * no longer unlocks anything. A customer can never send a model-written SYSTEM command without a
 * server identity, approved or not: a standard Windows user who can sign in to Companion must not
 * be able to turn the model into a SYSTEM shell. Frank decides whether that should ever change.
 */
declare(strict_types=1);
require_once __DIR__.'/westy_autonomy.php';

/** Identity from exact bytes, recorded on the row when it is created. Null means none. */
function endpoint_terminal_fence_identity(string $script):?string
{
    $key=westy_autonomy_identity($script)['key']??null;
    return is_string($key)?$key:null;
}

/** A recorded identity counts only if it still matches the row's exact script hash. */
function endpoint_terminal_fence_recorded(array $meta,string $scriptSha):?string
{
    $key=$meta['server_identity']??null;
    if(($meta['authority_kind']??null)!=='customer'||!is_string($key)||!preg_match('/\A[a-f0-9]{64}\z/D',$scriptSha))return null;
    if(preg_match('/\Aplan:([a-f0-9]{64})\z/D',$key,$m))return hash_equals($m[1],$scriptSha)?$key:null;
    if(str_starts_with($key,'check:')){
        $script=westy_workflow_checks()[substr($key,6)]??null;
        return is_string($script)&&hash_equals(hash('sha256',$script),$scriptSha)?$key:null;
    }
    return null;
}

/** Delivery recheck from the exact bytes leaving the server: a recorded identity must rebuild. */
function endpoint_terminal_fence_bytes_hold(array $meta,string $script):bool
{
    if(!array_key_exists('server_identity',$meta))return true;
    $key=endpoint_terminal_fence_recorded($meta,hash('sha256',$script));
    return $key!==null&&$key===endpoint_terminal_fence_identity($script);
}

/** 'run', 'prompt' or 'refuse' for one customer-authority action.
 * $input is a write to a running process. Those bytes have no server identity, so they always
 * prompt, and a SYSTEM process never takes input from this path.
 */
function endpoint_terminal_fence_decision(array $meta,string $scriptSha,bool $tenantAutomatic,
    bool $personalAutomatic,?array $review,bool $input=false):string
{
    $identity=endpoint_terminal_fence_recorded($meta,$scriptSha);
    $user=($meta['execution_context']??null)==='user';
    if(!$user&&($identity===null||$input))return 'refuse';
    $base=$user&&!$input&&$identity!==null&&$tenantAutomatic&&$personalAutomatic?'run':'prompt';
    return westy_autonomy_review_gate($base,$review??['decision'=>'approval','review_available'=>false]);
}
