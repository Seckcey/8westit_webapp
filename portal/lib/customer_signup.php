<?php
/** Verified ID signup -> one new customer under the existing literal 8west provider. */
declare(strict_types=1);
require_once __DIR__ . '/managed_customer.php';
require_once __DIR__ . '/managed_customer_identity.php';

function mp_customer_signup_enabled(): bool {
    $config = cfg('customer_signup', []);
    return is_array($config) && ($config['enabled'] ?? null) === true;
}

function mp_customer_signup_manifest(array $input): array {
    $keys=['signup_id','business','email','verified_at'];
    if (array_diff(array_keys($input),$keys) || array_diff($keys,array_keys($input))
        || !is_string($input['signup_id']) || preg_match('/\A[0-9a-f]{64}\z/D',$input['signup_id'])!==1
        || !is_string($input['business']) || !mp_managed_customer_identity_v2_display_name_valid($input['business'])
        || !is_string($input['email']) || mp_managed_customer_identity_v2_email($input['email'])!==$input['email']
        || !is_int($input['verified_at']) || $input['verified_at']<1 || $input['verified_at']>time()+60) {
        throw new RuntimeException('signup_manifest_invalid');
    }
    return $input;
}

/** An immutable, transactionally-created signup row is the only additional dispatch admission. */
function mp_customer_signup_allowed(PDO $pdo,int $tenantId,string $customerId): bool {
    if (!mp_customer_signup_enabled()) return false;
    $q=tenant_prepare($pdo,"SELECT COUNT(*) FROM business_customer_signups s
        JOIN tenants t ON t.id=s.tenant_id
        JOIN managed_customer_identity_bindings b ON b.tenant_id=s.tenant_id AND b.suite_customer_id=s.suite_customer_id
        WHERE s.tenant_id=? AND b.tenant_id=? AND s.suite_customer_id=? AND t.slug='8west' AND t.status='active'
          AND b.identity_tenant_slug=CONCAT('customer-',SUBSTRING(s.signup_id,1,24))
          AND b.owner_invite_email=s.verified_email AND b.weekly_report_email=s.verified_email AND b.owner_role='client_owner'",$tenantId);
    $q->execute([$tenantId,$tenantId,$customerId]);
    return (int)$q->fetchColumn()===1;
}

/** Only the local ID signup worker invokes this CLI seam; no browser selects a provider or UUID. */
function mp_customer_signup_create(PDO $pdo,array $input): array {
    if (!mp_customer_signup_enabled()) throw new RuntimeException('signup_disabled');
    $input=mp_customer_signup_manifest($input);
    // Server-owned provider selection; this is not resolution of a browser/token claim.
    $provider=$pdo->query("SELECT id,slug,status FROM tenants WHERE BINARY slug=BINARY '8west'")->fetch(PDO::FETCH_ASSOC);
    if (!is_array($provider) || $provider['slug']!=='8west' || $provider['status']!=='active') throw new RuntimeException('signup_provider_unavailable');
    $tenantId=(int)$provider['id'];
    return tenant_scope($tenantId,static function() use($pdo,$tenantId,$input): array {
      [$clientId, $result] = mp_active_tenant_write($pdo,$tenantId,static function(PDO $tx) use($tenantId,$input): array {
        if (mp_managed_customer_active_tenant_slug($tx,$tenantId)!=='8west') throw new RuntimeException('signup_provider_changed');
        $q=tenant_prepare($tx,'SELECT * FROM business_customer_signups WHERE tenant_id=? AND signup_id=?',$tenantId);
        $q->execute([$tenantId,$input['signup_id']]); $row=$q->fetch();
        $slug='customer-'.substr($input['signup_id'],0,24);
        if (is_array($row)) {
            if ($row['display_name']!==$input['business'] || $row['verified_email']!==$input['email']
                || $row['verified_at']!==gmdate('Y-m-d H:i:s',$input['verified_at'])
                || !mp_customer_signup_allowed($tx,$tenantId,$row['suite_customer_id'])) throw new RuntimeException('signup_replay_conflict');
            $customerId=$row['suite_customer_id'];
        } else {
            // The active provider row lock serializes absent-key decisions and all customer creation.
            $q=tenant_prepare($tx,'SELECT COUNT(*) FROM clients WHERE tenant_id=? AND name=?',$tenantId);
            $q->execute([$tenantId,$input['business']]);
            $b=tenant_prepare($tx,'SELECT COUNT(*) FROM managed_customer_identity_bindings WHERE tenant_id=? AND (owner_invite_email=? OR identity_tenant_slug=?)',$tenantId);
            $b->execute([$tenantId,$input['email'],$slug]);
            if ((int)$q->fetchColumn()>0 || (int)$b->fetchColumn()>0) throw new RuntimeException('signup_existing_customer');
            $created=mp_managed_customer_identity_create_client($tx,$tenantId,$input['business'],$slug,$input['email'],$input['email'],'Verified customer signup: '.$input['signup_id']);
            $customerId=$created['customer_id'];
            $q=tenant_prepare($tx,'INSERT INTO business_customer_signups (signup_id,tenant_id,suite_customer_id,display_name,verified_email,verified_at) VALUES (?,?,?,?,?,?)',$tenantId);
            $q->execute([$input['signup_id'],$tenantId,$customerId,$input['business'],$input['email'],gmdate('Y-m-d H:i:s',$input['verified_at'])]);
        }
        $q=tenant_prepare($tx,'SELECT id FROM clients WHERE tenant_id=? AND suite_customer_id=?',$tenantId);
        $q->execute([$tenantId,$customerId]);
        $clientId=$q->fetchColumn();
        if ($clientId===false) throw new RuntimeException('signup_customer_removed');
        $q=tenant_prepare($tx,'SELECT delivered_at,dead_lettered_at FROM managed_customer_outbox WHERE tenant_id=? AND suite_customer_id=? AND source_version=1',$tenantId);
        $q->execute([$tenantId,$customerId]); $directory=$q->fetch();
        $q=tenant_prepare($tx,'SELECT event_id,delivered_at,dead_lettered_at FROM managed_customer_identity_outbox WHERE tenant_id=? AND suite_customer_id=? AND source_version=1',$tenantId);
        $q->execute([$tenantId,$customerId]); $identity=$q->fetch();
        if (!is_array($directory) || !is_array($identity)) throw new RuntimeException('signup_source_evidence_missing');
        return [(int)$clientId, ['signup_id'=>$input['signup_id'],'provider'=>'8west','customer_id'=>$customerId,'identity_tenant_slug'=>$slug,
            'event_id'=>$identity['event_id'],'directory_delivered'=>$directory['delivered_at']!==null,
            'identity_delivered'=>$identity['delivered_at']!==null,
            'delivery_failed'=>$directory['dead_lettered_at']!==null || $identity['dead_lettered_at']!==null]];
      });
      if ((cfg('security_gateway', [])['customer_auto_provision_enabled'] ?? false) === true) {
          require_once __DIR__ . '/bitdefender_auto_provision.php';
          mp_bd_auto_enqueue($pdo, $tenantId, $clientId, 'company', null);
      }
      return $result;
    });
}
