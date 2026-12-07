<?php
/** Pure decisions, manual-form parity and public output. No live configuration or Gateway. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/bitdefender_auto_provision.php';
require_once __DIR__ . '/../lib/bitdefender_workspace_view.php';

function auto_check(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
}
function e(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function csrf_token(): string { return str_repeat('c', 64); }

$raw = ['enabled' => true, 'base_url' => 'https://gateway.example.test', 'tenant_slugs' => ['tenant-a'],
    'key_id' => 'reader', 'hmac_secret' => str_repeat('r', 32), 'customer_companies_enabled' => true,
    'customer_tenant_slugs' => ['tenant-a'], 'customer_provisioning_enabled' => true,
    'customer_provisioning_key_id' => 'creator', 'customer_provisioning_hmac_secret' => str_repeat('w', 32)];
auto_check(mp_bd_auto_config($raw) === null, 'absent automation switch is off');
$on = $raw + ['customer_auto_provision_enabled' => true];
auto_check(mp_bd_auto_config($on)['protection_model'] === 'mspSecurePlus', 'coordinator default');
foreach (['', 'other', false] as $invalid) {
    auto_check(mp_bd_auto_config($on + ['customer_auto_provision_protection_model' => $invalid]) === null, 'invalid model is inert');
}
foreach (['mspSecureEssentials', 'mspSecure', 'mspSecurePlus', 'mspSecureExtra'] as $model) {
    auto_check(mp_bd_auto_config($on + ['customer_auto_provision_protection_model' => $model])['protection_model'] === $model, 'supported model');
}
foreach ([['customer_tenant_slugs' => ['foreign']], ['customer_provisioning_enabled' => false],
          ['customer_auto_provision_enabled' => 'true'], ['customer_provisioning_hmac_secret' => $raw['hmac_secret']]] as $bad) {
    auto_check(mp_bd_auto_config(array_replace($on, $bad)) === null, 'all existing gates still apply');
}
$noDb = new class extends PDO { public function __construct() {} };
$calls = 0;
$transport = static function () use (&$calls): void { ++$calls; };
auto_check(array_sum(mp_bd_auto_run_tenant($noDb, 'tenant-a', $raw, 40, $transport)) === 0 && $calls === 0,
    'disabled worker touches neither database nor Gateway');
auto_check(mp_bd_auto_plan($noDb, 'other', $raw, $transport) === [] && $calls === 0, 'non-allowlisted plan makes no request');
auto_check(mp_bd_auto_backfill_options(['--tenant=tenant-a']) === ['slug' => 'tenant-a', 'apply' => false, 'admin' => null], 'CLI defaults to plan');
auto_check(mp_bd_auto_backfill_options(['--apply','--tenant=tenant-a','--admin-user-id=7'])['admin'] === 7, 'apply requires a positive integer admin');
foreach ([[], ['--apply','--tenant=tenant-a'], ['--plan','--apply','--tenant=tenant-a','--admin-user-id=7'],
    ['--tenant=tenant-a','--extra'], ['--tenant=tenant-a','--tenant=tenant-b'], ['--apply','--tenant=tenant-a','--admin-user-id=-1']] as $args) {
    auto_check(mp_bd_auto_backfill_options($args) === null, 'invalid CLI input');
}

$client = ['name' => 'Harbor', 'suite_customer_id' => '01234567-89ab-4def-8123-456789abcdef'];
$unread = mp_bd_auto_plan_client('tenant-a', ['name' => str_repeat('x', 65)] + $client,
    ['ok' => false, 'error' => 'gateway_unavailable'], $raw, mp_bd_provision_config($raw), $transport);
auto_check($unread[1] === 'blocked:catalogue_unavailable' && $calls === 0, 'an unread company catalogue cannot establish that a long-named client needs a company');
$admin = ['id' => 7, 'role' => 'admin'];
$company = mp_bd_auto_company_payload($client, $admin, 'mspSecurePlus');
auto_check($company['name'] === 'Harbor' && $company['actor'] === ['type' => 'milepost_user', 'id' => '7', 'role' => 'admin']
    && $company['protection_model'] === 'mspSecurePlus', 'real administrator and approved model');
$manual = mp_bd_provision_payload(['kind' => 'package', 'name' => 'Harbor - Windows', 'description' => '',
    'confirmation' => 'CREATE BITDEFENDER PACKAGE', 'modules' => [
        'antimalware', 'advancedThreatControl', 'advancedAntiExploit', 'networkAttackDefense', 'edrSensor']], $admin);
$auto = mp_bd_auto_package_payload($client, $admin);
auto_check($auto !== null && $manual !== null && $auto['correlation_id'] !== $manual['correlation_id'], 'each request has its own correlation');
unset($manual['correlation_id'], $auto['correlation_id']);
auto_check($auto === $manual && !$auto['remove_competitors'] && !$auto['scan_before_install'], 'same eight module flags and settings as the form');
$legacyName = '  Harbor  ';
auto_check(mp_bd_auto_package_payload(['name' => $legacyName] + $client, $admin)['name'] === trim($legacyName . ' - Windows'),
    'a legacy display name produces the same subject as submitting the prefilled form');
auto_check(mp_bd_auto_company_payload(['name' => str_repeat('é', 64)] + $client, $admin, 'mspSecure') !== null
    && mp_bd_auto_company_payload(['name' => str_repeat('é', 65)] + $client, $admin, 'mspSecure') === null, '64 Unicode characters');
foreach ([['id' => 0, 'role' => 'admin'], ['id' => 7, 'role' => 'tech']] as $actor) {
    auto_check(mp_bd_auto_company_payload($client, $actor, 'mspSecure') === null && mp_bd_auto_package_payload($client, $actor) === null, 'payload needs an admin');
}

$now = 1800000000;
$row = $client + ['kind' => 'company', 'state' => 'submitted', 'operation_ref' => null, 'requested_by' => 7,
    'attempts' => 1, 'reason_code' => '', 'updated_at' => null, 'next_attempt_at' => null];
$op = ['operation_ref' => 'op_' . str_repeat('a', 32), 'customer_id' => $client['suite_customer_id'],
    'kind' => 'company', 'name' => 'Harbor', 'created_at' => gmdate('c', $now), 'updated_at' => gmdate('c', $now)];
$receipt = static fn(string $state, array $changes = []): array =>
    ['ok' => true, 'data' => ['operation' => $changes + ['state' => $state] + $op]];
$error = static fn(string $error): array => ['ok' => false, 'error' => $error];
foreach (['creating', 'created', 'succeeded', 'failed', 'unknown'] as $state) {
    $decision = mp_bd_auto_next($row, $receipt($state), null, $now);
    $expected = ['creating' => 'submitted', 'created' => 'submitted', 'succeeded' => 'done', 'failed' => 'queued', 'unknown' => 'needs_admin'];
    auto_check($decision['state'] === $expected[$state], 'receipt state ' . $state);
    auto_check(($decision['next_attempt_at'] === null) === in_array($state, ['succeeded', 'unknown'], true), 'only unfinished work is scheduled');
}
auto_check(mp_bd_auto_next(['attempts' => 3] + $row, $receipt('failed'), null, $now)['reason_code'] === 'attempts_exhausted', 'three rejected submissions stop');
foreach (['transport_error', 'transport_unavailable', 'gateway_unavailable', 'rate_limited'] as $failure) {
    $r = $row;
    foreach ([300, 600, 1200, 2400, 3600, 3600] as $delay) {
        $d = mp_bd_auto_next($r, $error($failure), null, $now);
        auto_check($d['state'] === 'submitted' && $d['next_attempt_at'] === gmdate('Y-m-d H:i:s', $now + $delay), 'bounded read-back backoff ' . $failure);
        $r = array_replace($r, $d, ['updated_at' => gmdate('Y-m-d H:i:s', $now)]);
        $now += $delay;
    }
}
$binding = ['bindings' => [$client['suite_customer_id'] => ['company_ref' => 'cmp_' . str_repeat('b', 32)]]];
auto_check(mp_bd_auto_next($row, $error('conflict'), $binding, $now)['state'] === 'done', '409 and this client is bound');
auto_check(mp_bd_auto_next($row, $error('conflict'), ['bindings' => ['other' => []]], $now)['reason_code'] === 'company_name_exists', 'foreign binding cannot complete company');
auto_check(mp_bd_auto_next($row, $error('conflict'), null, $now)['next_attempt_at'] !== null, 'unread catalogue cannot establish a collision or a binding');
auto_check(mp_bd_auto_next(['kind' => 'package'] + $row, $error('conflict'), $binding, $now)['state'] === 'needs_admin',
    'a company binding alone cannot prove the package succeeded');
foreach ([$receipt('succeeded', ['customer_id' => 'foreign']), $receipt('succeeded', ['kind' => 'package']),
          ['ok' => true, 'data' => []], $error('forbidden'), $error('private-provider-error')] as $bad) {
    $d = mp_bd_auto_next($row, $bad, null, $now);
    auto_check($d['state'] === 'needs_admin' && !str_contains($d['reason_code'], 'private'), 'unverified results have fixed reasons');
}
auto_check(mp_bd_auto_next($row, $error('admin_required'), null, $now)['reason_code'] === 'admin_required', 'revoked admin');
foreach (['missing_customer_id','company_name_too_long','name_invalid','client_changed','outcome_unknown','receipt_unavailable','not_bound'] as $reason) {
    auto_check(mp_bd_auto_next($row, $error($reason), null, $now)['reason_code'] === $reason, 'known hold ' . $reason);
}
auto_check(mp_bd_auto_next(['operation_ref' => 'op_' . str_repeat('f', 32)] + $row, $receipt('succeeded'), null, $now)['state'] === 'needs_admin', 'wrong receipt cannot complete a request');
foreach (['Visit www.example.test', "Name\nforged line", 'https://private.invalid/path', $op['operation_ref'],
    $client['suite_customer_id'], $raw['customer_provisioning_hmac_secret'], $raw['customer_provisioning_key_id']] as $privateName) {
    auto_check(mp_bd_auto_output_name($privateName, $raw) === '[name withheld]', 'only safe display names appear in operator output');
}
auto_check(mp_bd_auto_output_name('Harbor Dental', $raw) === 'Harbor Dental', 'ordinary client names remain visible');
$names = ['companies' => [['display_name' => 'Straße']]];
auto_check(mp_bd_auto_name_exists($names, 'STRAẞE') && !mp_bd_auto_name_exists($names, 'Strasse'),
    'company collision uses the simple Unicode fold used by the Gateway');
$emptyLedger = static fn() => ['status' => 200, 'error' => '', 'body' => '{"operations":[]}'];
$unknown = ['kind' => 'package', 'reason_code' => 'outcome_unknown', 'operation_ref' => null, 'state' => 'queued', 'attempts' => 0] + $client;
auto_check(!mp_bd_auto_receipt('tenant-a', $unknown, mp_bd_provision_config($raw), $emptyLedger)['ok'], 'an unknown backfill receipt cannot become a fresh submission after a rename');
$renamed = ['kind' => 'package', 'state' => 'failed', 'name' => 'Former name - Windows'] + $op;
$oldLedger = static fn() => ['status' => 200, 'error' => '', 'body' => json_encode(['operations' => [$renamed]])];
auto_check(!mp_bd_auto_receipt('tenant-a', ['operation_ref' => $op['operation_ref']] + $unknown, mp_bd_provision_config($raw), $oldLedger)['ok'],
    'a rejection for a former package name cannot authorize a different package');
$dotted = ['name' => 'İzmir - Windows', 'state' => 'unknown'] + $renamed;
$knownLedger = static fn() => ['status' => 200, 'error' => '', 'body' => json_encode(['operations' => [$dotted]])];
$matching = mp_bd_auto_receipt('tenant-a', ['name' => 'izmir'] + $unknown, mp_bd_provision_config($raw), $knownLedger);
auto_check(($matching['data']['operation']['state'] ?? null) === 'unknown', 'match the Gateway’s Unicode lowercase package key before creating');
$csrf = csrf_token();
$post = ['action' => 'retry_provision', 'csrf' => $csrf, 'kind' => 'company'];
auto_check(mp_bd_auto_retry_form_valid($post, ['csrf' => $csrf]), 'retry form accepts only the selected kind and session token');
foreach ([['csrf' => 'wrong'] + $post, ['kind' => 'other'] + $post, $post + ['requested_by' => 9]] as $bad) {
    auto_check(!mp_bd_auto_retry_form_valid($bad, ['csrf' => $csrf]), 'tampered retry form');
}
$rows = [['kind' => 'company', 'state' => 'needs_admin', 'reason_code' => 'company_name_exists', 'operation_ref' => $op['operation_ref']],
    ['kind' => 'package', 'state' => 'needs_admin', 'reason_code' => 'https://private.invalid/token']];
foreach ([true, false] as $canRetry) {
    ob_start(); mp_bd_auto_render_queue($rows, 7, $canRetry); $html = ob_get_clean();
    auto_check(str_contains($html, 'Protection') && str_contains($html, 'Retry now') === $canRetry, 'queue status and admin-only retry');
    auto_check(!str_contains($html, 'op_') && !str_contains($html, 'private.invalid'), 'renderer emits only fixed reasons');
}
$portal = dirname(__DIR__);
foreach (['public/clients.php', 'lib/customer_signup.php', 'lib/managed_customer_operator.php'] as $path) {
    $source = file_get_contents($portal . '/' . $path);
    auto_check(str_contains($source, 'mp_bd_auto_enqueue(') && !str_contains($source, 'mp_bd_auto_run_tenant('), 'client add only enqueues in ' . $path);
}
$cron = file_get_contents($portal . '/cron/bitdefender_reconcile.php');
auto_check(str_contains($cron, 'bd_worker_run_tenant(') && str_contains($cron, 'mp_bd_auto_run_tenant('), 'one cron drives both workers');
$page = file_get_contents($portal . '/public/bitdefender.php');
$retry = strpos($page, 'mp_bd_auto_retry(');
auto_check($retry !== false && strpos($page, 'csrf_check();') < $retry && $retry < strpos($page, 'mp_security_gateway_request('),
    'retry is handled after CSRF and before page Gateway reads');
echo "BITDEFENDER AUTO PROVISION TESTS PASSED\n";
