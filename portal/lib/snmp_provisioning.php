<?php
/**
 * Owner-operated SNMPv3 pilot provisioning boundary.
 *
 * This file performs no network I/O and never enables discovery, polling, a credential, a profile,
 * or a collector. It exists so a plaintext secret can move directly from a protected CLI prompt
 * into the existing AES-256-GCM envelope without entering argv, logs, receipts, or browser state.
 */
declare(strict_types=1);
require_once __DIR__ . '/snmp_polling.php';

const MP_SNMP_PROVISION_CONFIRMATION = 'PROVISION_DISABLED_SNMPV3_PILOT';

/** @return array<string,mixed>|null */
function snmp_provisioning_spec_sanitize(array $raw): ?array
{
    $positiveInt = static function ($value): ?int {
        if (is_int($value)) $n = $value;
        elseif (is_string($value) && ctype_digit($value)) $n = (int)$value;
        else return null;
        return $n > 0 ? $n : null;
    };
    $cleanText = static function ($value, int $max): ?string {
        if (!is_string($value)) return null;
        $value = trim($value);
        if ($value === '' || strlen($value) > $max || preg_match('//u', $value) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $value)) return null;
        return $value;
    };

    $tenantId = $positiveInt($raw['tenant_id'] ?? null);
    $clientId = $positiveInt($raw['client_id'] ?? null);
    $agentId = $positiveInt($raw['agent_id'] ?? null);
    $clientName = $cleanText($raw['client_name'] ?? null, 128);
    $siteName = $cleanText($raw['site_name'] ?? null, 128);
    $agentHostname = $cleanText($raw['agent_hostname'] ?? null, 128);
    $credentialLabel = $cleanText($raw['credential_label'] ?? null, 64);
    $profileName = $cleanText($raw['profile_name'] ?? null, 128);
    $username = $cleanText($raw['username'] ?? null, 64);
    $cidrs = snmp_profile_cidrs_sanitize([$raw['cidr'] ?? null], 1);
    $metadata = snmp_credential_metadata_sanitize([
        'protocol' => 'v3',
        'security_level' => 'auth_priv',
        'username' => $username,
        'auth_protocol' => 'sha1',
        'privacy_protocol' => 'aes128',
    ], false);

    if ($tenantId === null || $clientId === null || $agentId === null || $clientName === null
        || $siteName === null || $agentHostname === null || $credentialLabel === null
        || $profileName === null || $username === null || $cidrs === null || $metadata === null) return null;

    return [
        'tenant_id' => $tenantId,
        'client_id' => $clientId,
        'client_name' => $clientName,
        'site_name' => $siteName,
        'agent_id' => $agentId,
        'agent_hostname' => $agentHostname,
        'cidr' => $cidrs[0],
        'credential_label' => $credentialLabel,
        'profile_name' => $profileName,
        'username' => $metadata['username'],
        'protocol_version' => 'v3',
        'security_level' => 'auth_priv',
        'auth_protocol' => 'sha1',
        'privacy_protocol' => 'aes128',
    ];
}

/** @return array<string,mixed> */
function snmp_provisioning_runtime_preflight(array $settings): array
{
    // Provisioning requires the stored switches themselves to be false. Effective normalization
    // deliberately masks polling/v2c while discovery is off, which is useful at runtime but would
    // hide a latent enablement from this owner gate.
    $discovery = ($settings['discovery_enabled'] ?? false) === true;
    $polling = ($settings['polling_enabled'] ?? false) === true;
    $allowV2c = ($settings['allow_v2c'] ?? false) === true;
    $keyReady = snmp_polling_master_secret($settings) !== null;
    return [
        'ok' => !$discovery && !$polling && !$allowV2c && $keyReady,
        'discovery_enabled' => $discovery,
        'polling_enabled' => $polling,
        'allow_v2c' => $allowV2c,
        'credential_key_ready' => $keyReady,
    ];
}

/** @return array<string,mixed> */
function snmp_provisioning_db_preflight(PDO $pdo, array $spec, bool $lock = false): array
{
    $tenantId = (int)$spec['tenant_id'];
    $run = static function () use ($pdo, $spec, $tenantId, $lock): array {
        $suffix = $lock ? ' FOR UPDATE' : '';
        // tenants.id is the tenant boundary itself; it has no tenant_id column to predicate.
        $tenant = $pdo->prepare('SELECT id,status FROM tenants WHERE id=?' . $suffix);
        $tenant->execute([$tenantId]);
        $tenantRow = $tenant->fetch();

        $client = tenant_prepare($pdo,
            'SELECT id,name,tenant_id FROM clients WHERE id=? AND tenant_id=?' . $suffix, $tenantId);
        $client->execute([(int)$spec['client_id'], $tenantId]);
        $clientRow = $client->fetch();

        // agents inherits tenancy; it is intentionally outside the direct-tenant scoped-table seam.
        $agent = $pdo->prepare(
            'SELECT id,tenant_id,client_id,site_id,site,hostname,is_archived,os_name,agent_version,last_seen_at,capabilities_json'
            . ' FROM agents WHERE id=? AND tenant_id=? AND client_id=? AND hostname=?' . $suffix);
        $agent->execute([(int)$spec['agent_id'], $tenantId, (int)$spec['client_id'], (string)$spec['agent_hostname']]);
        $agentRow = $agent->fetch();

        $site = tenant_prepare($pdo,
            'SELECT s.id,s.client_id,s.name FROM sites s JOIN clients c ON c.id=s.client_id AND c.tenant_id=?'
            . ' WHERE s.client_id=? AND s.name=?' . $suffix, $tenantId);
        $site->execute([$tenantId, (int)$spec['client_id'], (string)$spec['site_name']]);
        $siteRow = $site->fetch();

        $credential = tenant_prepare($pdo,
            'SELECT id FROM network_credentials WHERE tenant_id=? AND client_id=? AND label=?' . $suffix, $tenantId);
        $credential->execute([$tenantId, (int)$spec['client_id'], (string)$spec['credential_label']]);
        $credentialExists = $credential->fetch() !== false;

        $profile = tenant_prepare($pdo,
            'SELECT id FROM network_scan_profiles WHERE tenant_id=? AND client_id=? AND name=?' . $suffix, $tenantId);
        $profile->execute([$tenantId, (int)$spec['client_id'], (string)$spec['profile_name']]);
        $profileExists = $profile->fetch() !== false;

        $agentOk = is_array($agentRow)
            && (int)$agentRow['is_archived'] === 0
            && (string)$agentRow['site'] === (string)$spec['site_name']
            && snmp_polling_agent_supported($agentRow);
        $siteCompatible = !is_array($siteRow) || !is_array($agentRow)
            || $agentRow['site_id'] === null || (int)$agentRow['site_id'] === (int)$siteRow['id'];

        return [
            'ok' => is_array($tenantRow) && (string)$tenantRow['status'] === 'active'
                && is_array($clientRow) && (string)$clientRow['name'] === (string)$spec['client_name']
                && $agentOk && $siteCompatible && !$credentialExists && !$profileExists,
            'tenant_active' => is_array($tenantRow) && (string)$tenantRow['status'] === 'active',
            'client_match' => is_array($clientRow) && (string)$clientRow['name'] === (string)$spec['client_name'],
            'agent_match' => $agentOk,
            'site_action' => is_array($siteRow) ? 'reuse' : 'create',
            'site_compatible' => $siteCompatible,
            'credential_available' => !$credentialExists,
            'profile_available' => !$profileExists,
            'site_id' => is_array($siteRow) ? (int)$siteRow['id'] : null,
        ];
    };
    if (tenant_bound() === $tenantId) return $run();
    return tenant_scope($tenantId, $run);
}

/** @return array<string,mixed> */
function snmp_provisioning_apply(PDO $pdo, array $spec, string $secretJson, string $masterSecret): array
{
    if (strlen($masterSecret) !== 32) throw new InvalidArgumentException('invalid credential key');
    $metadata = [
        'protocol' => (string)$spec['protocol_version'],
        'security_level' => (string)$spec['security_level'],
        'username' => (string)$spec['username'],
        'auth_protocol' => (string)$spec['auth_protocol'],
        'privacy_protocol' => (string)$spec['privacy_protocol'],
    ];
    if (snmp_secret_payload_sanitize(json_decode($secretJson, true), $metadata) !== $secretJson) {
        throw new InvalidArgumentException('invalid credential payload');
    }

    $tenantId = (int)$spec['tenant_id'];
    $clientId = (int)$spec['client_id'];
    $agentId = (int)$spec['agent_id'];
    $bound = tenant_bound();
    if ($bound !== null && $bound !== $tenantId) throw new TenantBindInvalid('different tenant is already bound');
    $ownsBinding = $bound === null;
    if ($ownsBinding) tenant_bind($tenantId);
    try {
        $pdo->beginTransaction();
        $preflight = snmp_provisioning_db_preflight($pdo, $spec, true);
        if (empty($preflight['ok'])) throw new RuntimeException('provisioning preflight changed');

        $siteId = $preflight['site_id'];
        if ($siteId === null) {
            // sites inherits tenancy through its already locked client row; it has no tenant_id column.
            $siteInsert = $pdo->prepare('INSERT INTO sites (client_id,name) VALUES (?,?)');
            $siteInsert->execute([$clientId, (string)$spec['site_name']]);
            $siteId = (int)$pdo->lastInsertId();
        }
        if ($siteId <= 0) throw new RuntimeException('site identity unavailable');

        $agentUpdate = $pdo->prepare(
            'UPDATE agents SET site_id=? WHERE id=? AND tenant_id=? AND client_id=? AND hostname=?'
            . ' AND is_archived=0 AND (site_id IS NULL OR site_id=?)');
        $agentUpdate->execute([$siteId, $agentId, $tenantId, $clientId, (string)$spec['agent_hostname'], $siteId]);
        if ($agentUpdate->rowCount() > 1) throw new RuntimeException('agent site update widened');

        $sealed = snmp_secret_encrypt($secretJson, $masterSecret, $tenantId, $clientId, 'v3', 1);
        $credential = tenant_prepare($pdo,
            'INSERT INTO network_credentials (tenant_id,client_id,label,protocol_version,security_level,username,'
            . 'auth_protocol,privacy_protocol,secret_enc,key_version,is_active,last_test_status,created_by)'
            . " VALUES (?,?,?,?,?,?,?,?,?,1,0,'never',NULL)", $tenantId);
        $credential->execute([$tenantId,$clientId,(string)$spec['credential_label'],'v3','auth_priv',
            (string)$spec['username'],'sha1','aes128',$sealed]);
        $credentialId = (int)$pdo->lastInsertId();

        $cidrsJson = json_encode([(string)$spec['cidr']], JSON_UNESCAPED_SLASHES);
        if (!is_string($cidrsJson)) throw new RuntimeException('profile CIDR encoding failed');
        $profile = tenant_prepare($pdo,
            'INSERT INTO network_scan_profiles (tenant_id,client_id,site_id,credential_id,name,cidrs_json,'
            . 'protocol_policy,discovery_interval_min,polling_interval_sec,max_hosts,is_enabled,created_by)'
            . " VALUES (?,?,?,?,?,?,'v3_only',10080,86400,1,0,NULL)", $tenantId);
        $profile->execute([$tenantId,$clientId,$siteId,$credentialId,(string)$spec['profile_name'],$cidrsJson]);
        $profileId = (int)$pdo->lastInsertId();

        $collector = tenant_prepare($pdo,
            'INSERT INTO network_collectors (tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)'
            . " VALUES (?,?,?,'primary',1,0)", $tenantId);
        $collector->execute([$tenantId,$profileId,$agentId]);
        $collectorId = (int)$pdo->lastInsertId();

        $verify = tenant_prepare($pdo,
            'SELECT p.id AS profile_id,p.tenant_id,p.client_id,p.site_id,p.credential_id,p.name,p.cidrs_json,'
            . 'p.protocol_policy,p.max_hosts,p.is_enabled AS profile_enabled,p.lease_owner_agent_id,'
            . 'c.id AS credential_id_check,c.protocol_version,c.security_level,c.username,c.auth_protocol,'
            . 'c.privacy_protocol,c.is_active,c.last_test_status,nc.id AS collector_id,nc.agent_id,'
            . 'nc.collector_role,nc.priority_rank,nc.is_enabled AS collector_enabled'
            . ' FROM network_scan_profiles p'
            . ' JOIN network_credentials c ON c.tenant_id=p.tenant_id AND c.client_id=p.client_id AND c.id=p.credential_id'
            . ' JOIN network_collectors nc ON nc.tenant_id=p.tenant_id AND nc.profile_id=p.id'
            . ' WHERE p.tenant_id=? AND p.client_id=? AND p.id=? AND c.id=? AND nc.id=? AND nc.agent_id=?', $tenantId);
        $verify->execute([$tenantId,$clientId,$profileId,$credentialId,$collectorId,$agentId]);
        $row = $verify->fetch();
        $storedCidrs = is_array($row) ? json_decode((string)$row['cidrs_json'], true) : null;
        if (!is_array($row) || (int)$row['site_id'] !== $siteId || (string)$row['name'] !== (string)$spec['profile_name']
            || $storedCidrs !== [(string)$spec['cidr']] || (string)$row['protocol_policy'] !== 'v3_only'
            || (int)$row['max_hosts'] !== 1 || (int)$row['profile_enabled'] !== 0 || $row['lease_owner_agent_id'] !== null
            || (string)$row['protocol_version'] !== 'v3' || (string)$row['security_level'] !== 'auth_priv'
            || (string)$row['username'] !== (string)$spec['username'] || (string)$row['auth_protocol'] !== 'sha1'
            || (string)$row['privacy_protocol'] !== 'aes128' || (int)$row['is_active'] !== 0
            || (string)$row['last_test_status'] !== 'never' || (string)$row['collector_role'] !== 'primary'
            || (int)$row['priority_rank'] !== 1 || (int)$row['collector_enabled'] !== 0) {
            throw new RuntimeException('disabled pilot verification failed');
        }

        audit(null, $agentId, 'snmp_pilot_provisioned', json_encode([
            'client_id'=>$clientId,'site_id'=>$siteId,'credential_id'=>$credentialId,
            'profile_id'=>$profileId,'collector_id'=>$collectorId,'cidr'=>(string)$spec['cidr'],
            'protocol'=>'v3','all_rows_enabled'=>false,
        ], JSON_UNESCAPED_SLASHES) ?: '');
        $pdo->commit();
        return [
            'site_id'=>$siteId,'credential_id'=>$credentialId,'profile_id'=>$profileId,
            'collector_id'=>$collectorId,'agent_id'=>$agentId,'cidr'=>(string)$spec['cidr'],
            'protocol'=>'v3','credential_active'=>false,'profile_enabled'=>false,'collector_enabled'=>false,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        if ($ownsBinding) tenant_unbind();
    }
}
