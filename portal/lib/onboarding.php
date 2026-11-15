<?php
/** Computed first-run checklist for automatically provisioned MSP tenants. */
declare(strict_types=1);

const MP_ONBOARDING_TUTORIAL_KEY = 'first_endpoint';
const MP_ONBOARDING_TUTORIAL_VERSION = 1;
const MP_ONBOARDING_TUTORIAL_STATUSES = ['active', 'paused', 'skipped', 'completed'];
const MP_ONBOARDING_TUTORIAL_SCENES = [
    'welcome',
    'add_client',
    'create_deployment',
    'connect_computer',
    'complete',
];

/**
 * Read the durable facts that define onboarding progress.
 *
 * No progress flag is stored: refresh, logout, and retry all derive the same answer from the
 * tenant-owned rows that the real product uses.
 *
 * @return array{eligible:bool,client_created:bool,deployment_created:bool,agent_seen:bool,complete:bool}
 */
function mp_onboarding_snapshot(PDO $pdo, int $tenantId): array
{
    $empty = [
        'eligible' => false,
        'client_created' => false,
        'deployment_created' => false,
        'agent_seen' => false,
        'complete' => false,
    ];
    if ($tenantId <= 0 || $tenantId === MP_SINGLE_TENANT_ID) return $empty;

    $receipt = $pdo->prepare('SELECT 1 FROM tenant_provision_requests WHERE tenant_id = ? LIMIT 1');
    if (!$receipt instanceof PDOStatement || $receipt->execute([$tenantId]) !== true || !$receipt->fetchColumn()) {
        return $empty;
    }

    $clients = tenant_query(
        $pdo,
        'SELECT COUNT(*) FROM clients c WHERE c.tenant_id = ?',
        [$tenantId],
        $tenantId
    );
    $clientCreated = (int)$clients->fetchColumn() > 0;

    $deployments = tenant_query(
        $pdo,
        'SELECT COUNT(*) FROM enrollment_keys k
           JOIN clients c ON c.id = k.client_id AND c.tenant_id = ?
          WHERE c.tenant_id = ?
            AND k.is_active = 1
            AND (k.expires_at IS NULL OR k.expires_at > CURRENT_TIMESTAMP)',
        [$tenantId, $tenantId],
        $tenantId
    );
    $deploymentCreated = (int)$deployments->fetchColumn() > 0;

    // `agents` carries a direct tenant stamp but is intentionally outside tenant_scoped_tables().
    // A lifecycle reclaim moves a suspended MSP's computer to the house tenant while preserving its
    // original owner. Count that exact house-held provenance so a completed checklist stays complete
    // after suspension/reactivation, without allowing another external tenant's agent to advance it.
    $agents = $pdo->prepare(
        'SELECT COUNT(*) FROM agents a
          WHERE (a.tenant_id = ? OR (a.tenant_id = ? AND a.origin_tenant_id = ?))
            AND a.last_seen_at IS NOT NULL'
    );
    if (!$agents instanceof PDOStatement
        || $agents->execute([$tenantId, MP_SINGLE_TENANT_ID, $tenantId]) !== true) {
        throw new RuntimeException('onboarding agent check failed');
    }
    $agentSeen = (int)$agents->fetchColumn() > 0;

    return [
        'eligible' => true,
        'client_created' => $clientCreated,
        'deployment_created' => $deploymentCreated,
        'agent_seen' => $agentSeen,
        'complete' => $agentSeen,
    ];
}

/** @return array{version:int,status:string,last_scene:string,persisted:bool} */
function mp_onboarding_tutorial_default_state(): array
{
    return [
        'version' => MP_ONBOARDING_TUTORIAL_VERSION,
        'status' => 'active',
        'last_scene' => 'welcome',
        'persisted' => false,
    ];
}

function mp_onboarding_tutorial_state_valid(int $version, string $status, string $scene): bool
{
    return $version === MP_ONBOARDING_TUTORIAL_VERSION
        && in_array($status, MP_ONBOARDING_TUTORIAL_STATUSES, true)
        && in_array($scene, MP_ONBOARDING_TUTORIAL_SCENES, true);
}

/** A presentation may say "completed" only after the fact-derived onboarding snapshot agrees. */
function mp_onboarding_tutorial_request_valid(
    array $facts,
    int $version,
    string $status,
    string $scene
): bool {
    return mp_onboarding_tutorial_state_valid($version, $status, $scene)
        && ($status !== 'completed' || !empty($facts['complete']));
}

/** Recognize only the expected rolling-deploy condition; unrelated database faults still surface. */
function mp_onboarding_tutorial_table_missing(Throwable $error): bool
{
    if (!$error instanceof PDOException) return false;
    if ((string)$error->getCode() === '42S02') return true;
    $info = $error->errorInfo;
    if (is_array($info) && ((string)($info[0] ?? '') === '42S02' || (int)($info[1] ?? 0) === 1146)) {
        return true;
    }
    return stripos($error->getMessage(), 'no such table') !== false
        || stripos($error->getMessage(), "doesn't exist") !== false;
}

/**
 * Read one user's presentation position with both ownership coordinates in the predicate.
 * During a code-before-migration rollout, absence of the new table means a fresh active tutorial.
 *
 * @return array{version:int,status:string,last_scene:string,persisted:bool}
 */
function mp_onboarding_tutorial_state(PDO $pdo, int $tenantId, int $userId): array
{
    $default = mp_onboarding_tutorial_default_state();
    if ($tenantId <= 0 || $userId <= 0) return $default;

    try {
        $stmt = tenant_prepare(
            $pdo,
            'SELECT tutorial_version, status, last_scene
               FROM onboarding_tutorial_state
              WHERE tenant_id = ? AND user_id = ? AND tutorial_key = ?
              LIMIT 1',
            $tenantId
        );
        if (!$stmt instanceof PDOStatement
            || $stmt->execute([$tenantId, $userId, MP_ONBOARDING_TUTORIAL_KEY]) !== true) {
            throw new RuntimeException('onboarding tutorial state lookup failed');
        }
        $row = $stmt->fetch();
    } catch (Throwable $error) {
        if (mp_onboarding_tutorial_table_missing($error)) return $default;
        throw $error;
    }

    if (!is_array($row)) return $default;
    $version = (int)($row['tutorial_version'] ?? 0);
    $status = (string)($row['status'] ?? '');
    $scene = (string)($row['last_scene'] ?? '');
    if (!mp_onboarding_tutorial_state_valid($version, $status, $scene)) return $default;

    return ['version' => $version, 'status' => $status, 'last_scene' => $scene, 'persisted' => true];
}

/** Page-facing name kept intentionally short; persistence remains presentation-only. */
function mp_onboarding_presentation(PDO $pdo, int $tenantId, int $userId): array
{
    try {
        return mp_onboarding_tutorial_state($pdo, $tenantId, $userId);
    } catch (Throwable $error) {
        // This row only controls whether Westy opens. A drifted/temporarily unavailable optional
        // presentation table must not take the dashboard, Clients, or Add Computers offline.
        return mp_onboarding_tutorial_default_state();
    }
}

/**
 * Persist one validated presentation position under the active-tenant lifecycle lock.
 * The authenticated user must belong to that exact tenant. Missing rollout storage degrades to the
 * same fresh state as the reader; no presentation write is allowed to affect product progress.
 *
 * @return array{version:int,status:string,last_scene:string,persisted:bool}
 */
function mp_onboarding_tutorial_save(
    PDO $pdo,
    int $tenantId,
    int $userId,
    int $version,
    string $status,
    string $scene
): array {
    if ($tenantId <= 0 || $userId <= 0 || !mp_onboarding_tutorial_state_valid($version, $status, $scene)) {
        throw new InvalidArgumentException('invalid onboarding tutorial state');
    }

    try {
        return mp_active_tenant_write(
            $pdo,
            $tenantId,
            static function (PDO $transactionPdo) use ($tenantId, $userId, $version, $status, $scene): array {
                $owner = tenant_prepare(
                    $transactionPdo,
                    'SELECT 1 FROM users WHERE id = ? AND tenant_id = ? LIMIT 1',
                    $tenantId
                );
                if (!$owner instanceof PDOStatement || $owner->execute([$userId, $tenantId]) !== true
                    || !$owner->fetchColumn()) {
                    throw new RuntimeException('onboarding tutorial user scope mismatch');
                }

                if ((string)$transactionPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                    $write = tenant_prepare(
                        $transactionPdo,
                        'INSERT INTO onboarding_tutorial_state
                            (tenant_id, user_id, tutorial_key, tutorial_version, status, last_scene)
                         VALUES (?,?,?,?,?,?)
                         ON CONFLICT(tenant_id, user_id, tutorial_key) DO UPDATE SET
                            tutorial_version = excluded.tutorial_version,
                            status = excluded.status,
                            last_scene = excluded.last_scene,
                            updated_at = CURRENT_TIMESTAMP',
                        $tenantId
                    );
                } else {
                    $write = tenant_prepare(
                        $transactionPdo,
                        'INSERT INTO onboarding_tutorial_state
                            (tenant_id, user_id, tutorial_key, tutorial_version, status, last_scene)
                         VALUES (?,?,?,?,?,?)
                         ON DUPLICATE KEY UPDATE
                            tutorial_version = VALUES(tutorial_version),
                            status = VALUES(status),
                            last_scene = VALUES(last_scene),
                            updated_at = CURRENT_TIMESTAMP',
                        $tenantId
                    );
                }
                if (!$write instanceof PDOStatement || $write->execute([
                    $tenantId,
                    $userId,
                    MP_ONBOARDING_TUTORIAL_KEY,
                    $version,
                    $status,
                    $scene,
                ]) !== true) {
                    throw new RuntimeException('onboarding tutorial state write failed');
                }

                $saved = mp_onboarding_tutorial_state($transactionPdo, $tenantId, $userId);
                if (!$saved['persisted']) throw new RuntimeException('onboarding tutorial state verification failed');
                return $saved;
            }
        );
    } catch (Throwable $error) {
        if (mp_onboarding_tutorial_table_missing($error)) return mp_onboarding_tutorial_default_state();
        throw $error;
    }
}

/**
 * Safe wire payload. `complete` and every step boolean come only from durable product facts; the
 * presentation status can pause or dismiss Westy, but can never manufacture onboarding completion.
 *
 * @param array{eligible:bool,client_created:bool,deployment_created:bool,agent_seen:bool,complete:bool} $facts
 * @param array{version:int,status:string,last_scene:string,persisted:bool} $presentation
 * @return array{ok:bool,eligible:bool,client_created:bool,deployment_created:bool,agent_seen:bool,complete:bool,persisted:bool,version:int,status:string,last_scene:string}
 */
function mp_onboarding_tutorial_payload(array $facts, array $presentation): array
{
    return [
        'ok' => true,
        'eligible' => (bool)($facts['eligible'] ?? false),
        'client_created' => (bool)($facts['client_created'] ?? false),
        'deployment_created' => (bool)($facts['deployment_created'] ?? false),
        'agent_seen' => (bool)($facts['agent_seen'] ?? false),
        'complete' => (bool)($facts['complete'] ?? false),
        'persisted' => (bool)($presentation['persisted'] ?? false),
        'version' => MP_ONBOARDING_TUTORIAL_VERSION,
        'status' => (string)($presentation['status'] ?? 'active'),
        'last_scene' => (string)($presentation['last_scene'] ?? 'welcome'),
    ];
}

/**
 * The MSP's first computer, for the end of Get set up: the first of this MSP's own computers that has
 * checked in and is still in use, with its client. Read with the tenant in the predicate (`agents` is
 * outside the tenancy seam's scoped tables). Null when there is none, as when the first computer was
 * moved to the house during a suspension: the page then opens the computer list instead.
 *
 * 'agent' is the computer's whole row, for its remote-access decision (mp_remote_access_decision()),
 * the same row the computer's own page decides from. It is read on the server only and never printed.
 *
 * @return array{id:int,client_id:int,agent:array}|null
 */
function mp_onboarding_first_computer(PDO $pdo, int $tenantId): ?array
{
    if ($tenantId <= 0) return null;
    $stmt = $pdo->prepare(
        'SELECT a.* FROM agents a
          WHERE a.tenant_id = ? AND a.is_archived = 0 AND a.last_seen_at IS NOT NULL
          ORDER BY a.id LIMIT 1'
    );
    if (!$stmt instanceof PDOStatement || $stmt->execute([$tenantId]) !== true) return null;
    $row = $stmt->fetch();
    return is_array($row) ? ['id' => (int)$row['id'], 'client_id' => (int)($row['client_id'] ?? 0), 'agent' => $row] : null;
}

/**
 * The words of the end of setup's Connect pointer, exactly as the computer's own page words its button
 * (lib/computer_head.php): Connect when a session may start; Connect (attended) for a Mac whose person
 * accepts; Remote setup for a Mac still being verified; Set up remote access for a Windows computer that
 * has checked in but is not ready yet. '' when the computer's page offers no such button (an unknown or
 * Linux computer, one never seen, or a Mac with nothing to set up): then setup offers none either.
 *
 * @param array $decision mp_remote_access_decision() for this computer
 */
function mp_onboarding_remote_label(array $agent, array $decision): string
{
    $platform = mp_agent_platform($agent);
    if (!empty($decision['launch_allowed'])) return 'Connect';
    if ($platform === 'macos' && !empty($decision['attended_launch_allowed'])) return 'Connect (attended)';
    if ($platform === 'macos'
        && (($decision['state'] ?? 'blocked') === 'verification_required' || !empty($decision['credential_entry_allowed']))) {
        return 'Remote setup';
    }
    if ($platform === 'windows' && !empty($agent['last_seen_at'])) return 'Set up remote access';
    return '';
}

/*
 * Home's one-time "Find your way around" card (audit D, D11). Whether a person has put it away is kept
 * beside the first-run tour's position, in onboarding_tutorial_state under its own key, so neither can
 * read or change the other: the tour's reader asks for MP_ONBOARDING_TUTORIAL_KEY only. Presentation
 * only, like the tour's row: it changes what Home shows this one person, nothing else.
 */
const MP_FIND_YOUR_WAY_KEY = 'find_your_way';

/** Whether this person has put the card away. Unreadable storage counts as not yet: the card shows. */
function mp_find_your_way_seen(PDO $pdo, int $tenantId, int $userId): bool
{
    if ($tenantId <= 0 || $userId <= 0) return false;
    try {
        $stmt = tenant_prepare($pdo,
            'SELECT 1 FROM onboarding_tutorial_state WHERE tenant_id = ? AND user_id = ? AND tutorial_key = ? LIMIT 1', $tenantId);
        return $stmt instanceof PDOStatement && $stmt->execute([$tenantId, $userId, MP_FIND_YOUR_WAY_KEY]) === true
            && (bool)$stmt->fetchColumn();
    } catch (TenantScopeMissing|TenantNotScoped $error) {
        throw $error;
    } catch (Throwable $error) {
        return false;
    }
}

/**
 * Put the card away for this person, for good. The same lock and owner check as the tour's own save:
 * the person must belong to this tenant. Saying it twice is the same as saying it once.
 */
function mp_find_your_way_dismiss(PDO $pdo, int $tenantId, int $userId): void
{
    if ($tenantId <= 0 || $userId <= 0) throw new InvalidArgumentException('invalid person');
    mp_active_tenant_write($pdo, $tenantId, static function (PDO $transactionPdo) use ($tenantId, $userId): void {
        $owner = tenant_prepare($transactionPdo, 'SELECT 1 FROM users WHERE id = ? AND tenant_id = ? LIMIT 1', $tenantId);
        if (!$owner instanceof PDOStatement || $owner->execute([$userId, $tenantId]) !== true || !$owner->fetchColumn()) {
            throw new RuntimeException('find-your-way user scope mismatch');
        }
        $sqlite = (string)$transactionPdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $write = tenant_prepare($transactionPdo,
            'INSERT INTO onboarding_tutorial_state (tenant_id, user_id, tutorial_key, tutorial_version, status, last_scene)
             VALUES (?,?,?,1,\'completed\',\'complete\')'
            . ($sqlite ? ' ON CONFLICT(tenant_id, user_id, tutorial_key) DO NOTHING' : ' ON DUPLICATE KEY UPDATE status = VALUES(status)'),
            $tenantId);
        if (!$write instanceof PDOStatement || $write->execute([$tenantId, $userId, MP_FIND_YOUR_WAY_KEY]) !== true) {
            throw new RuntimeException('find-your-way write failed');
        }
    });
}

/** The already-trusted ID issuer is also the owner/team-management destination. */
function mp_onboarding_team_url(): string
{
    $logout = suite_logout_url();
    return substr($logout, 0, -strlen('/logout.php')) . '/users.php';
}
