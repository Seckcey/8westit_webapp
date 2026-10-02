<?php
/** Staff-reviewed website enrollment into the exact existing 8west provider. */
declare(strict_types=1);
require_once __DIR__ . '/managed_customer_web_onboarding.php';

function mp_support_enrollment_enabled(): bool {
    $config = cfg('support_enrollment', []);
    return is_array($config) && ($config['enabled'] ?? null) === true;
}

function mp_support_enrollment_store(): array {
    if (!mp_support_enrollment_enabled()) throw new RuntimeException('Business enrollment is not enabled.');
    $config = cfg('support_enrollment', []);
    $library = $config['library_path'] ?? '/srv/8west/www/8westit.com/current/private/support-enrollment.php';
    if (!is_string($library) || !is_file($library)) throw new RuntimeException('Business enrollment inbox is unavailable.');
    require_once $library;
    return support_enrollment_config();
}

function mp_support_enrollment_access(PDO $pdo, int $tenantId, array $user): void {
    if (($user['role'] ?? null) !== 'admin' || (int)($user['id'] ?? 0) < 1
        || (int)($user['tenant_id'] ?? 0) !== $tenantId || tenant_require() !== $tenantId
        || mp_managed_customer_active_tenant_slug($pdo,$tenantId) !== '8west') {
        throw new RuntimeException('Only an 8 West IT administrator can review business enrollments.');
    }
}

function mp_support_enrollment_plan(PDO $pdo, array $store, int $tenantId, array $user, string $id, string $slug, ?callable $signer = null): array {
    mp_support_enrollment_access($pdo,$tenantId,$user);
    return support_enrollment_locked($store, static function() use ($pdo,$store,$tenantId,$user,$id,$slug,$signer): array {
        $row = support_enrollment_read($store,$id);
        if ($row['review']['state'] !== 'pending') throw new RuntimeException('This request already has a review outcome.');
        $plan = mp_managed_customer_web_onboarding_plan($pdo,$tenantId,(int)$user['id'],[
            'name'=>$row['business'],'identity_tenant_slug'=>$slug,'weekly_report_email'=>$row['email'],'invite_owner'=>'1',
        ],$signer);
        return ['request_id'=>$id,'fingerprint'=>$row['fingerprint'],'customer_plan'=>$plan];
    });
}

/** Only adopt our exact transaction's marker, frozen facts and v1/v2 identity evidence. */
function mp_support_enrollment_recover(PDO $pdo, int $tenantId, array $row): ?array {
    return mp_active_tenant_write($pdo,$tenantId,static fn(PDO $transaction): ?array => mp_support_enrollment_recover_locked($transaction,$tenantId,$row));
}

function mp_support_enrollment_recover_locked(PDO $pdo, int $tenantId, array $row): ?array {
    $review = $row['review']; $plan = $review['plan'] ?? null;
    if (!is_array($plan) || ($plan['tenant_id'] ?? null) !== $tenantId) throw new RuntimeException('Enrollment review evidence is unavailable.');
    $query = tenant_prepare($pdo,
        'SELECT c.id, c.name, c.notes, c.suite_customer_id, c.suite_customer_version,
                b.identity_tenant_slug, b.weekly_report_email, b.owner_invite_email, b.owner_role
           FROM managed_customer_identity_bindings b JOIN clients c
             ON c.tenant_id=b.tenant_id AND c.suite_customer_id=b.suite_customer_id
          WHERE b.tenant_id=? AND b.identity_tenant_slug=?', $tenantId);
    $query->execute([$tenantId,$plan['identity_tenant_slug']]);
    $matches = $query->fetchAll();
    if ($matches === []) return null;
    if (count($matches) !== 1) throw new RuntimeException('Enrollment customer evidence conflicts.');
    $client = $matches[0];
    if ($client['notes'] !== 'Support enrollment: ' . $row['id']
        || $client['weekly_report_email'] !== $plan['weekly_report_email']
        || $client['owner_invite_email'] !== $plan['owner_invite_email']
        || $client['owner_role'] !== 'client_owner') throw new RuntimeException('Enrollment customer evidence conflicts.');
    $event = mp_managed_customer_identity_v1_event($pdo,$tenantId,'8west',$client['suite_customer_id'],1,$plan['display_name'],'active');
    mp_managed_customer_identity_assert_bound_event($pdo,$tenantId,$client,$event);
    return ['client_id'=>(int)$client['id'],'customer_id'=>$client['suite_customer_id'],'identity_tenant_slug'=>$plan['identity_tenant_slug']];
}

function mp_support_enrollment_apply(PDO $pdo, array $store, int $tenantId, array $user, array $reviewPlan, ?callable $signer = null): array {
    mp_support_enrollment_access($pdo,$tenantId,$user);
    return support_enrollment_locked($store, static function() use ($pdo,$store,$tenantId,$user,$reviewPlan,$signer): array {
        $id = (string)($reviewPlan['request_id'] ?? '');
        $row = support_enrollment_read($store,$id);
        if (!hash_equals($row['fingerprint'],(string)($reviewPlan['fingerprint'] ?? ''))) throw new RuntimeException('Request changed. Review it again.');
        if (in_array($row['review']['state'],['creating','created'],true)) {
            $existing = mp_support_enrollment_recover($pdo,$tenantId,$row);
            if ($existing !== null) {
                $row['review']['state']='created'; $row['review']['customer']=$existing;
                support_enrollment_save($store,$row);
                return $existing;
            }
            // No committed binding: retain the original intent; only its same reviewed facts may resume.
            if ($row['review']['state'] === 'created') throw new RuntimeException('Created customer needs operator inspection.');
        } elseif ($row['review']['state'] !== 'pending') {
            throw new RuntimeException('This enrollment has been declined.');
        }
        $plan = $reviewPlan['customer_plan'] ?? [];
        mp_managed_customer_web_onboarding_assert_plan($plan,$tenantId,(int)$user['id']);
        if ($plan['display_name'] !== $row['business'] || $plan['weekly_report_email'] !== $row['email']
            || $plan['owner_invite_email'] !== $row['email']) throw new RuntimeException('Enrollment contact evidence conflicts.');
        if ($row['review']['state'] === 'creating' && $row['review']['plan'] !== $plan) throw new RuntimeException('Recover the previous approval before changing its details.');
        $expected = mp_managed_customer_operator_identity_confirmation($tenantId,'8west',$plan['display_name'],$plan['identity_tenant_slug'],$plan['weekly_report_email'],$plan['owner_invite_email'],$signer);
        if (!hash_equals($expected,$plan['confirmation'])) throw new RuntimeException('Enrollment review is invalid.');
        $row['review']=['state'=>'creating','approved_by'=>(int)$user['id'],'approved_at'=>time(),'plan'=>$plan];
        support_enrollment_save($store,$row); // Durable intent precedes the database transaction.
        $created = mp_active_tenant_write($pdo,$tenantId,static function(PDO $transaction) use ($tenantId,$plan,$id): array {
            if (mp_managed_customer_active_tenant_slug($transaction,$tenantId) !== '8west'
                || mp_managed_customer_operator_clients_by_name($transaction,$tenantId,$plan['display_name']) !== []
                || mp_managed_customer_operator_identity_slug_exists($transaction,$tenantId,$plan['identity_tenant_slug'])) {
                throw new RuntimeException('Customer already exists or provider changed. Resolve the existing record first.');
            }
            return mp_managed_customer_identity_create_client($transaction,$tenantId,$plan['display_name'],$plan['identity_tenant_slug'],$plan['weekly_report_email'],$plan['owner_invite_email'],'Support enrollment: '.$id);
        });
        $result=['client_id'=>$created['client_id'],'customer_id'=>$created['customer_id'],'identity_tenant_slug'=>$created['identity_tenant_slug']];
        $row['review']['state']='created'; $row['review']['customer']=$result;
        support_enrollment_save($store,$row);
        return $result;
    });
}

/** Recover a lost commit acknowledgment; never creates a client without a fresh review. */
function mp_support_enrollment_resume(PDO $pdo, array $store, int $tenantId, array $user, string $id): ?array {
    mp_support_enrollment_access($pdo,$tenantId,$user);
    return support_enrollment_locked($store,static function() use($pdo,$store,$tenantId,$id): ?array {
        $row=support_enrollment_read($store,$id);
        if (!in_array($row['review']['state'],['creating','created'],true)) throw new RuntimeException('There is no approval to recover.');
        $result=mp_support_enrollment_recover($pdo,$tenantId,$row);
        if ($result === null && $row['review']['state']==='created') throw new RuntimeException('Created customer needs operator inspection.');
        $row['review']=$result === null ? ['state'=>'pending'] : $row['review'];
        if ($result !== null) { $row['review']['state']='created'; $row['review']['customer']=$result; }
        support_enrollment_save($store,$row);
        return $result;
    });
}

function mp_support_enrollment_decline(PDO $pdo, array $store, int $tenantId, array $user, string $id): void {
    mp_support_enrollment_access($pdo,$tenantId,$user);
    support_enrollment_locked($store,static function() use($store,$user,$id): void {
        $row=support_enrollment_read($store,$id);
        if ($row['review']['state']!=='pending') throw new RuntimeException('Only a pending request can be declined.');
        $row['review']=['state'=>'declined','reviewed_by'=>(int)$user['id'],'reviewed_at'=>time()];
        support_enrollment_save($store,$row);
    });
}
