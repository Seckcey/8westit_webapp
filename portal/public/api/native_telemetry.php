<?php
declare(strict_types=1);
require_once __DIR__ . '/../../lib/auth.php';
require_once __DIR__ . '/../../lib/native_management.php';
require_once __DIR__ . '/../../lib/native_telemetry.php';
enforce_https();
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_err('POST required', 405);
$agent = require_agent();
tenant_bind(tenant_of_agent($agent));
if (!mp_native_scope_allowed($agent, mp_native_config()) || !mp_agent_supports_capability($agent, 'native_telemetry_' . mp_agent_platform($agent))) json_err('Native telemetry is not authorized', 403);
try {
    $raw = file_get_contents('php://input', false, null, 0, 65537);
    if (!is_string($raw) || strlen($raw) > 65536) throw new LengthException();
    $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    $data = mp_native_telemetry_normalize($input['native_telemetry'] ?? null);
    $samples = mp_native_telemetry_store(db(), $agent, $data);
} catch (JsonException|InvalidArgumentException|LengthException $e) { json_err('Invalid native telemetry', 400); }
catch (Throwable $e) { json_err('Native telemetry unavailable', 503); }
if ($samples !== []) {
    try {
        require_once __DIR__ . '/../../lib/alerts.php';
        if (alerts_enabled()) mp_active_tenant_write(db(), tenant_require(), static function (PDO $pdo) use ($agent,$samples,$data): void {
            // A lifecycle reclaim between storage and alert evaluation must not attach stale observations to a new owner.
            $q=$pdo->prepare('SELECT client_id FROM agents WHERE tenant_id=? AND id=? AND is_archived=0 AND auth_token_hash=? FOR UPDATE');
            $q->execute([tenant_require(),(int)$agent['id'],(string)$agent['auth_token_hash']]);
            $clientId=$q->fetchColumn();
            if ($clientId===false || (int)$clientId!==(int)$agent['client_id']) throw new RuntimeException('Telemetry alert ownership changed.');
            $capacities=[];
            foreach ($data['disks'] ?? [] as $disk) if (mp_native_capacity_disk($disk)) {
                $mount=$disk['mountpoint'];
                $instance=strlen($mount)<=64?$mount:substr($mount,0,48).'-'.substr(hash('sha256',$mount),0,12);
                $capacities[$instance]=$disk['total_bytes']/1073741824;
            }
            alerts_evaluate($pdo,(int)$agent['id'],$samples,gmdate('Y-m-d H:i:s'),$capacities);
        });
    } catch (Throwable $e) { error_log('native telemetry: alert evaluation unavailable'); }
}
json_out(['ok' => true, 'sampled' => $samples !== []]);
