<?php
/** Print a customer-bound Apple User Enrollment discovery artifact. Never publishes or enrolls. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/../../portal/lib/intune_management.php';
$options=getopt('', ['provider:','customer:','domain:']);
try{
    define('MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG',true);
    require_once __DIR__.'/../../portal/lib/bootstrap.php';
    foreach(['provider','customer','domain']as$key)if(!is_string($options[$key]??null))throw new RuntimeException();
    if(preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D',$options['provider'])!==1||!mp_intune_uuid($options['customer']))throw new RuntimeException();
    $binding=mp_intune_binding(['provider_slug'=>$options['provider'],'customer_id'=>$options['customer']],cfg('intune_management',[]));
    // Artifact preparation precedes publishing and the final readiness review.
    // The protected binding must already name the approved domain, but need not assert readiness.
    $domain=$binding['enrollment_review']['account_domain']??null;
    if(!is_string($domain)||preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$domain)!==1
        ||!hash_equals($domain,$options['domain']))throw new RuntimeException();
    echo json_encode(mp_intune_discovery($binding['entra_tenant_id']),JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable){fwrite(STDERR,"Refused: provide the exact approved provider, customer and account domain from the protected binding.\n");exit(1);}
