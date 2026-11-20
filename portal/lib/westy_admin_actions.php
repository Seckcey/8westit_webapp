<?php
/** Settings available in the signed-in chat. No request or provider field supplies a class or a writer. */
declare(strict_types=1);

final class WestySettingsRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message) { parent::__construct($message); }
}

function westy_admin_actions(): array
{
    static $actions = null;
    if ($actions !== null) return $actions;
    $scope = ['script'=>'target','scope_type'=>'scope','scope'=>'target'];
    $monitor = ['policy'=>'target','list'=>'monitor','values'=>'names'];
    $recipe = ['catalog_key'=>'key'];
    $definitions = [
        'list_policies'=>['A0','List policies',[],'westy_admin_list',null],
        'list_automations'=>['A0','List alert-triggered fixes',[],'westy_admin_list',null],
        'list_schedules'=>['A0','List scheduled tasks',[],'westy_admin_list',null],
        'list_catalog'=>['A0','List built-in scripts',[],'westy_admin_list',null],
        'policy_monitor_add'=>['A1','Add monitored services or processes',$monitor,'westy_admin_monitor','policy_save'],
        'policy_monitor_remove'=>['A1','Remove monitored services or processes',$monitor,'westy_admin_monitor','policy_save'],
        'policy_event_logs_set'=>['A1','Change event log monitoring',['policy'=>'target','enabled'=>'bool','interval_minutes'=>'?minutes'],'westy_admin_monitor','policy_save'],
        'automation_create'=>['A1','Create an alert-triggered fix turned off',['name'=>'name']+$scope+['match_rule'=>'rule','match_severity'=>'?severity','cooldown_min'=>'?cooldown','max_per_day'=>'?limit','automation_mode'=>'?mode'],'westy_admin_save_rule','automation_save'],
        'automation_rename'=>['A1','Rename an alert-triggered fix',['automation'=>'target','name'=>'name'],'westy_admin_save_rule','automation_save'],
        'schedule_create'=>['A1','Create a scheduled task turned off',['name'=>'name']+$scope+['recurrence'=>'cadence','interval_min'=>'?interval','at_time'=>'?time','dow'=>'?day'],'westy_admin_save_rule','schedule_save'],
        'schedule_rename'=>['A1','Rename a scheduled task',['schedule'=>'target','name'=>'name'],'westy_admin_save_rule','schedule_save'],
        'automation_disable'=>['A1','Turn off an alert-triggered fix',['automation'=>'target'],'westy_admin_disable','automation_toggle'],
        'schedule_disable'=>['A1','Turn off a scheduled task',['schedule'=>'target'],'westy_admin_disable','schedule_toggle'],
        'catalog_import'=>['A1','Import built-in scripts by catalog key',['keys'=>'keys'],'westy_admin_import','catalog_import'],
        'builtin_fix_off'=>['A1','Turn off a built-in fix',$recipe,'westy_admin_recipe','westy_recipe_override'],
        'builtin_fix_on'=>['A2','Allow a built-in fix within the current settings',$recipe,'westy_admin_recipe','westy_recipe_override'],
        'automation_enable'=>['A2','Turn on an alert-triggered fix',['automation'=>'target'],'westy_admin_enable','automation_toggle'],
        'schedule_enable'=>['A2','Turn on a scheduled task',['schedule'=>'target'],'westy_admin_enable','schedule_toggle'],
        'other'=>['A3','Suggest a change for an administrator',[],null,null],
    ];
    $actions = [];
    foreach ($definitions as $key => [$class,$label,$fields,$executor,$audit]) {
        $validator = static fn(array $args, bool $ids = false): array => westy_admin_arguments($fields, $args, $ids);
        $actions[$key] = compact('key','class','label','fields','validator','executor','audit');
    }
    return $actions;
}

/** Target IDs are accepted only by the server-side writer. Both model outputs use names exclusively. */
function westy_admin_arguments(array $fields, array $args, bool $ids): array
{
    $invalid = new WestySettingsRefused('invalid_arguments', 'The settings request has an unknown or invalid value.');
    if ($ids) {
        foreach ($fields as $field => $type) {
            $idKey = $field . '_id';
            if ($type !== 'target' || !array_key_exists($idKey, $args)) continue;
            if (array_key_exists($field, $args) || !is_int($args[$idKey]) || $args[$idKey] < 1) throw $invalid;
            $args[$field] = $args[$idKey];
            unset($args[$idKey]);
        }
    }
    if (array_diff_key($args, $fields)) throw $invalid;
    $enums = ['scope'=>['client','site','group','device','global'], 'cadence'=>['interval','daily','weekly'],
        'severity'=>['any','warning','critical'], 'mode'=>['legacy','v2'], 'monitor'=>['monitor_services','monitor_processes']];
    $ranges = ['minutes'=>[1,60], 'interval'=>[1,43200], 'day'=>[0,6], 'limit'=>[0,1000], 'cooldown'=>[0,10080]];
    $clean = [];
    foreach ($fields as $field => $type) {
        if (!array_key_exists($field, $args)) {
            if (str_starts_with($type, '?') || ($field === 'scope' && ($args['scope_type'] ?? null) === 'global')) continue;
            throw $invalid;
        }
        $type = ltrim($type, '?');
        $v = $args[$field];
        if (isset($enums[$type])) {
            if (!in_array($v, $enums[$type], true)) throw $invalid;
        } elseif (isset($ranges[$type])) {
            [$min,$max] = $ranges[$type];
            if (!is_int($v) || $v < $min || $v > $max) throw $invalid;
        } elseif ($type === 'bool') {
            if (!is_bool($v)) throw $invalid;
        } elseif ($type === 'keys' || $type === 'names') {
            if (!is_array($v) || !array_is_list($v) || !$v || count($v) > 32) throw $invalid;
            $v = array_map(static fn($item) => westy_admin_string($item, $type === 'keys' ? 'key' : 'value'), $v);
            $v = array_values(array_unique($v));
        } elseif (!($type === 'target' && $ids && is_int($v) && $v > 0)) {
            $v = westy_admin_string($v, $type);
        }
        $clean[$field] = $v;
    }
    if (isset($clean['recurrence'])) {
        $cadenceFields = match ($clean['recurrence']) {
            'interval'=>['interval_min'], 'daily'=>['at_time'], 'weekly'=>['at_time','dow']
        };
        if (array_keys(array_intersect_key($clean, array_flip(['interval_min','at_time','dow']))) !== $cadenceFields) throw $invalid;
    }
    return $clean;
}

function westy_admin_string(mixed $value, string $type): string
{
    if (is_string($value)) {
        $value = trim($value);
        $max = match ($type) { 'rule'=>80, 'value'=>68, 'key'=>96, 'target'=>255, default=>160 };
        if ($value !== '' && mb_strlen($value) <= $max && !preg_match('/[\p{C}]/u', $value)
            && ($type !== 'key' || preg_match('/\A[a-z0-9_]+\z/D', $value))
            && ($type !== 'time' || preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?\z/D', $value))) return $value;
    }
    throw new WestySettingsRefused('invalid_arguments', 'Use a complete name or value for this setting.');
}

/** A code-owned query for each entity. Sites and groups inherit tenancy through their client. */
function westy_admin_target(PDO $pdo, string $kind, string|int $value, bool $lock = true, ?string $expectedName = null): array
{
    $name = $kind === 'device' ? "COALESCE(NULLIF(t.display_name,''),t.hostname)" : 't.name';
    $read = static function (string $columns, string $where, array $bind) use ($pdo, $kind): PDOStatement {
        if ($kind === 'device') {
            // Agents inherit access directly through their tenant_id, outside the tenancy seam.
            $st = $pdo->prepare("SELECT $columns FROM agents t WHERE t.tenant_id=? AND t.is_archived=0" . $where);
            $st->execute($bind);
            return $st;
        }
        return match ($kind) {
            'policy'=>tenant_query($pdo, "SELECT $columns FROM policies t WHERE t.tenant_id=?" . $where, $bind),
            'automation'=>tenant_query($pdo, "SELECT $columns FROM automations t WHERE t.tenant_id=?" . $where, $bind),
            'schedule'=>tenant_query($pdo, "SELECT $columns FROM script_schedules t WHERE t.tenant_id=?" . $where, $bind),
            'script'=>tenant_query($pdo, "SELECT $columns FROM scripts t WHERE t.tenant_id=?" . $where, $bind),
            'client'=>tenant_query($pdo, "SELECT $columns FROM clients t WHERE t.tenant_id=?" . $where, $bind),
            'site'=>tenant_query($pdo, "SELECT $columns FROM sites t JOIN clients c ON c.id=t.client_id WHERE c.tenant_id=?" . $where, $bind),
            'group'=>tenant_query($pdo, "SELECT $columns FROM device_groups t JOIN clients c ON c.id=t.client_id WHERE c.tenant_id=?" . $where, $bind),
        };
    };

    $tenant = tenant_require();
    $missing = "No $kind matched \"$value\" in this MSP.";
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $sameName = $mysql ? "BINARY LOWER($name)=BINARY LOWER(?)" : "LOWER($name)=LOWER(?)";
    $columns = match ($kind) {
        'policy'=>$lock ? 't.*' : 't.id,t.name',
        'automation','schedule'=>$lock ? 't.*' : 't.id,t.name,t.scope_type,t.scope_id',
        'script'=>'t.id,t.name',
        'client'=>'t.id,t.name,t.id AS client_id',
        'site','group','device'=>"t.id,$name AS name,t.client_id",
    };
    if (is_string($value)) {
        $matches = $read($lock ? "t.id,$name AS name" : $columns, " AND $sameName ORDER BY t.id LIMIT 6", [$tenant,$value])->fetchAll(PDO::FETCH_ASSOC);
        if (!$matches) throw new WestySettingsRefused('target_missing', $missing);
        if (count($matches) > 1) {
            $names = array_map(static fn(array $r) => $r['name'] . ' (#' . (int)$r['id'] . ')', $matches);
            throw new WestySettingsRefused('target_ambiguous', 'Several names matched: ' . implode(', ', $names) . '. Choose the intended item on its settings page.');
        }
        if (!$lock) return $matches[0];
        $expectedName = $value;
        $value = (int)$matches[0]['id'];
    }
    $where = ' AND t.id=?';
    $bind = [$tenant,$value];
    if ($expectedName !== null) {
        $where .= " AND $sameName";
        $bind[] = $expectedName;
        $missing = "No $kind matched \"$expectedName\" in this MSP.";
    }
    $row = $read($columns, $where . ($lock ? westy_stop_lock($pdo) : ''), $bind)->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new WestySettingsRefused('target_missing', $missing);
    return $row;
}

/** Discover without locks. With a discovery result, read current rows by primary key and verify every binding. */
function westy_admin_context(PDO $pdo, string $key, array $args, ?array $discovered = null): array
{
    $lock = $discovered !== null;
    $ctx = ['clients'=>[], 'scopes'=>[]];
    $target = static function (string $kind, string|int $value, ?array $prior) use ($pdo,$lock): array {
        return westy_admin_target($pdo, $kind, $prior === null ? $value : (int)$prior['id'], $lock, $prior['name'] ?? null);
    };
    $scopes = [];
    foreach (['policy','automation','schedule','script'] as $kind) {
        if (!isset($args[$kind])) continue;
        $ctx[$kind] = $target($kind, $args[$kind], $discovered[$kind] ?? null);
    }
    if (isset($ctx['policy'])) {
        $scopes = policy_admin_enabled_scopes($pdo, (int)$ctx['policy']['id'], $lock);
        $ctx['assignments'] = array_map(static fn(array $s) => $s['scope_type'] . ':' . $s['scope_id'], $scopes);
        sort($ctx['assignments'], SORT_STRING);
    } elseif (isset($args['scope_type'])) {
        $scopes[] = ['scope_type'=>$args['scope_type'], 'scope_id'=>$args['scope'] ?? null];
    } else {
        $row = $ctx['schedule'] ?? $ctx['automation'] ?? null;
        if ($row) $scopes[] = ['scope_type'=>$row['scope_type'],'scope_id'=>(int)$row['scope_id']];
    }
    if (in_array('global', array_column($scopes, 'scope_type'), true)) {
        // A global assignment covers everyone even if an older, narrower assignment is orphaned.
        $scopes = [['scope_type'=>'global','scope_id'=>null]];
    }
    foreach ($scopes as $s) {
        $type = $s['scope_type'];
        if ($type === 'global') {
            $ctx['scopes']['global'] = null;
            continue;
        }
        if (!in_array($type, ['client','site','group','device'], true)) throw new WestySettingsRefused('target_missing','The saved scope is unavailable.');
        $value = isset($args['scope_type']) ? $s['scope_id'] : (int)$s['scope_id'];
        $priorId = isset($args['scope_type']) ? ($discovered['scope_id'] ?? null) : $value;
        $scope = $target($type, $value, $discovered['scopes'][$type . ':' . $priorId] ?? null);
        $ctx['scope_id'] = (int)$scope['id'];
        $ctx['scopes'][$type . ':' . $ctx['scope_id']] = $scope;
        if ($type === 'device' && $scope['client_id'] !== null) {
            // An agent has its own tenant column. Also prove its client belongs to this tenant.
            westy_admin_target($pdo, 'client', (int)$scope['client_id'], $lock);
        }
        if ($scope['client_id'] !== null) $ctx['clients'][] = (int)$scope['client_id'];
    }
    $ctx['clients'] = array_values(array_unique($ctx['clients']));
    sort($ctx['clients'], SORT_NUMERIC);
    ksort($ctx['scopes'], SORT_STRING);
    if ($lock && (($ctx['assignments'] ?? null) !== ($discovered['assignments'] ?? null)
        || array_keys($ctx['scopes']) !== array_keys($discovered['scopes'])
        || array_column($ctx['scopes'], 'client_id') !== array_column($discovered['scopes'], 'client_id'))) {
        // The write is already refused. Stop setters hold this same tenant lock. Classify any newly
        // affected client without acquiring another Stop lock after the subject or changing the lock order.
        westy_admin_check_client_stops($pdo, array_diff($ctx['clients'], $discovered['clients']), false);
        throw new WestySettingsRefused('target_missing', 'The scope changed. Check the current item before requesting the change again.');
    }
    if ($lock && array_key_exists('global', $ctx['scopes']) && !in_array($key, ['automation_disable','schedule_disable'], true)) {
        throw new WestySettingsRefused('suggest_only', 'This change affects everyone. Review it on the settings page.');
    }
    return $ctx;
}

function westy_admin_check_client_stops(PDO $pdo, array $clients, bool $lock): void
{
    foreach ($clients as $client) {
        $state = westy_client_policy_row($pdo, $client, $lock);
        if (!$state['installed']) throw new WestySettingsRefused('stop_unavailable', 'The client Stop could not be checked.');
        if (($state['row']['stopped_at'] ?? null) !== null) throw new WestySettingsRefused('client_stopped', 'Westy is stopped for one of the clients this change affects.');
    }
}

function westy_admin_require_staff(PDO $pdo, array $clients, bool $requireReadableSponsor = false): array
{
    westy_admin_check_client_stops($pdo, $clients, true);
    $sponsor = $requireReadableSponsor ? ai_staff_read_sponsor($pdo) : ai_staff_sponsor_now($pdo);
    if ($sponsor === null) throw new WestySettingsRefused('sponsor_missing', 'Please ask an administrator to name a sponsor.');
    $member = ai_staff_member($pdo, 'l1_tech', true);
    if (!$member || $member['status'] !== 'active') throw new WestySettingsRefused('role_stopped', 'The Westy technician is stopped or unavailable.');
    ai_staff_caps($pdo, true);
    $overrides = cfg('ai_staff', [])['caps'] ?? [];
    $limit = array_key_exists('settings_tenant_day', $overrides) ? $overrides['settings_tenant_day'] : 20;
    if (!is_int($limit) || $limit < 0 || $limit > 1000) throw new WestySettingsRefused('cap_unavailable', 'The daily settings limit could not be checked.');
    $count = tenant_query($pdo, "SELECT COUNT(*) FROM ai_actions WHERE tenant_id=? AND phase='recorded'
        AND action_class IN ('A1','A2') AND created_at>=?" . ai_staff_share_lock($pdo),
        [tenant_require(), gmdate('Y-m-d H:i:s', time()-86400)])->fetchColumn();
    if ((int)$count >= min(20, $limit)) throw new WestySettingsRefused('settings_cap', 'Westy has reached the daily settings limit.');
    return $member;
}

/** Only the current chat request calls this, after independent confirmation. All settings writes have one transaction owner. */
function westy_admin_action_run(PDO $pdo, array $admin, string $key, array $args): array
{
    require_once __DIR__.'/ai_staff.php';
    require_once __DIR__.'/policy_admin.php';
    require_once __DIR__.'/automation.php';
    require_once __DIR__.'/automation_approval.php';
    require_once __DIR__.'/repair_recipes.php';
    require_once __DIR__.'/westy_capability_policy.php';
    try {
        $action = westy_admin_actions()[$key] ?? null;
        if (!$action) throw new WestySettingsRefused('unknown_action', 'Review this change on its settings page.');
        $args = $action['validator']($args, true);
        if ($action['class'] === 'A3') throw new WestySettingsRefused('suggest_only', 'Review this change on its settings page.');
        $signed = current_user();
        if (($admin['role'] ?? '') !== 'admin' || ($signed['role'] ?? '') !== 'admin' || empty($admin['id'])
            || (int)$admin['id'] !== (int)$signed['id'] || (int)($admin['tenant_id'] ?? 0) !== tenant_require()
            || (int)($signed['tenant_id'] ?? 0) !== tenant_require() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            throw new WestySettingsRefused('admin_required', 'A signed-in administrator can make this change.');
        }
        csrf_check();
        if ($pdo !== db() || $pdo->inTransaction()) throw new LogicException('Settings require the request database and their own transaction');
        try {
            $discovered = westy_admin_context($pdo, $key, $args);
        } catch (WestySettingsRefused $refusal) {
            // Only return a discovery refusal after the live administrator and staff checks.
            $discovered = $refusal;
        }
        return mp_active_tenant_write($pdo, tenant_require(), static function () use ($pdo,$admin,$action,$key,$args,$discovered): array {
            $uid = (int)$admin['id'];
            $user = tenant_query($pdo, "SELECT id FROM users WHERE tenant_id=? AND id=? AND role='admin' AND is_active=1"
                . westy_stop_lock($pdo), [tenant_require(), $uid])->fetchColumn();
            if (!$user) throw new WestySettingsRefused('admin_required', 'An active administrator must request this change.');
            if ($action['class'] === 'A0') return $action['executor']($pdo, $key);
            if (westy_stop_config()) throw new WestySettingsRefused('staff_stopped', 'Westy staff is turned off.');
            if (westy_intake_state($pdo, true)['stopped']) throw new WestySettingsRefused('intake_stopped', 'Westy intake is stopped.');
            $clients = is_array($discovered) ? $discovered['clients'] : [];
            $actor = westy_admin_require_staff($pdo, $clients);
            if ($discovered instanceof WestySettingsRefused) throw $discovered;
            $ctx = westy_admin_context($pdo, $key, $args, $discovered);
            $result = westy_admin_save_setting($pdo, $key, $args, $ctx, $actor,
                ['actor_user_id'=>$uid,'client_id'=>count($ctx['clients']) === 1 ? $ctx['clients'][0] : null], "asked_by=$uid");
            return ['ok'=>true,'changed'=>true,'reason'=>'saved','message'=>$result['message']];
        });
    } catch (WestySettingsRefused $e) {
        return ['ok'=>false,'changed'=>false,'reason'=>$e->reason,'message'=>$e->getMessage()];
    } catch (Throwable $e) {
        return ['ok'=>false,'changed'=>false,'reason'=>'storage_unavailable','message'=>'The settings request could not be saved. Check the current settings before trying again.'];
    }
}

/** Both transaction owners have checked their own authority and revalidated the named targets. */
function westy_admin_save_setting(PDO $pdo, string $key, array $args, array $ctx, array $actor, array $record, string $attribution): array
{
    if (!$pdo->inTransaction() || $pdo !== db()) throw new LogicException('A settings transaction is required');
    $action = westy_admin_actions()[$key] ?? null;
    if (!in_array($action['class'] ?? null, ['A1','A2'], true)) throw new LogicException('A listed settings write is required');
    return ai_staff_scope($pdo, $actor, static function () use ($pdo,$key,$action,$args,$ctx,$actor,$record,$attribution): array {
        if (ai_staff_stamp($pdo, tenant_require()) !== (int)$actor['id']) {
            throw new WestySettingsRefused('role_stopped', 'The Westy technician is unavailable.');
        }
        $result = $action['executor']($pdo, $key, $args, $ctx);
        $record['detail'] = ($record['detail'] ?? []) + $result['detail'];
        ai_staff_action($pdo, $actor, 'recorded', $key, ['action_class'=>$action['class']] + $record);
        $audit = ($result['audit'] ?? mb_substr($result['message'], 0, 370)) . " via=westy action=$key $attribution";
        mp_audit_write($pdo, tenant_require(), null, $record['agent_id'] ?? null, $action['audit'], $audit, null, true);
        return $result;
    });
}

/** Read only library rows that can participate in the selected built-in entries' import plan. */
function westy_admin_catalog_index(PDO $pdo, array $entries): array
{
    $marks = implode(',', array_fill(0, count($entries), '?'));
    $tid = tenant_require();
    $rows = tenant_query($pdo, "SELECT * FROM scripts WHERE tenant_id=? AND (catalog_key IN ($marks) OR name IN ($marks))"
        . westy_stop_lock($pdo), [$tid, ...array_column($entries,'key'), ...array_column($entries,'name')]);
    return mp_catalog_owned_rows_index($rows, $tid);
}

function westy_admin_list(PDO $pdo, string $key): array
{
    $names = [];
    if ($key === 'list_catalog') {
        $entries = array_slice(mp_builtin_script_catalog(), 0, 25);
        $index = westy_admin_catalog_index($pdo, $entries);
        foreach ($entries as $entry) {
            $match = mp_catalog_entry_resolution($entry, $index['by_key'], $index['by_name']);
            $text = $entry['name'] . ' (' . $entry['key'] . ')';
            if ($match['row'] && in_array($match['status'], ['up_to_date','differs','legacy_exact'], true)) {
                $id = (int)$match['row']['id'];
                $state = automation_approval_state('script', $id);
                $text .= ' #' . $id . ', ' . automation_approval_label($state['state'], $state['standing_approval']['script'] ?? null);
            } else {
                $text .= $match['status'] === 'not_imported' ? ', available to import' : ', library conflict';
            }
            $names[] = $text;
        }
    } else {
        $bind = [tenant_require()];
        $rows = match ($key) {
            'list_policies'=>tenant_query($pdo, 'SELECT id,name FROM policies WHERE tenant_id=? ORDER BY name,id LIMIT 25', $bind),
            'list_schedules'=>tenant_query($pdo, 'SELECT id,name,is_enabled FROM script_schedules WHERE tenant_id=? ORDER BY name,id LIMIT 25', $bind),
            'list_automations'=>tenant_query($pdo, 'SELECT id,name,is_enabled FROM automations WHERE tenant_id=? ORDER BY name,id LIMIT 25', $bind),
        };
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = $row['name'] . ' (#' . (int)$row['id'] . ')';
            if (isset($row['is_enabled'])) {
                $state = automation_approval_state($key === 'list_schedules' ? 'schedule' : 'automation', (int)$row['id']);
                $name .= ($row['is_enabled'] ? ', on' : ', off') . ', ' . automation_approval_label($state['state'], $state['standing_approval']['item'] ?? null)
                    . ', script: ' . automation_approval_label($state['script_state'], $state['standing_approval']['script'] ?? null);
            }
            $names[] = $name;
        }
    }
    return ['ok'=>true,'changed'=>false,'reason'=>'listed','message'=>$names
        ? "Showing up to 25 items:\n" . implode("\n", $names) : 'There are no matching items in this MSP.'];
}

function westy_admin_monitor(PDO $pdo, string $key, array $args, array $ctx): array
{
    $row = $ctx['policy'];
    $doc = json_decode($row['doc_json'], true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($doc) || !str_starts_with(ltrim($row['doc_json']), '{')) throw new WestySettingsRefused('invalid_policy','The saved policy could not be read.');
    $field = $args['list'] ?? 'monitor_event_logs';
    $before = $doc[$field] ?? null;
    $previousDetail = null;
    if ($field === 'monitor_event_logs') {
        if ($before !== null) {
            $prior = policy_validate_doc([$field=>$before]);
            $previousDetail = $prior['ok'] ? $prior['doc'][$field] : 'unrecognized setting';
        }
        $value = ['enabled'=>$args['enabled']];
        if (isset($args['interval_minutes'])) $value['interval_minutes'] = $args['interval_minutes'];
    } else {
        $old = $before ?? [];
        $checked = policy_validate_doc([$field=>$args['values']]);
        $saved = policy_validate_doc([$field=>$old]);
        if (!is_array($old) || !array_is_list($old) || !$saved['ok'] || !$checked['ok']) {
            throw new WestySettingsRefused('invalid_policy', 'Use valid service or process names from the policy editor.');
        }
        $old = $saved['doc'][$field];
        if ($before !== null) $previousDetail = $old;
        $requested = $checked['doc'][$field];
        $value = $old;
        if ($key === 'policy_monitor_add') {
            foreach ($requested as $name) if (!in_array(strtolower($name), array_map('strtolower',$value), true)) $value[] = $name;
        } else {
            $remove = array_map('strtolower', $requested);
            $value = array_values(array_filter($old, static fn($name) => !in_array(strtolower($name), $remove, true)));
        }
        if ($old === $value) throw new WestySettingsRefused('unchanged','The policy already has the requested monitor settings.');
    }
    $authorable = array_intersect_key($doc, array_flip(policy_admin_authorable_keys()));
    $authorable[$field] = $value;
    $validated = policy_validate_doc($authorable);
    if (!$validated['ok']) throw new WestySettingsRefused('invalid_policy', 'The updated policy did not pass the policy editor checks.');
    $after = $validated['doc'][$field];
    if ($after === $before) throw new WestySettingsRefused('unchanged','The policy already has the requested monitor settings.');
    if (!policy_admin_update((int)$row['id'], $row['name'], (string)$row['description'], [$field=>$after], $field)) {
        throw new WestySettingsRefused('target_missing','The policy could not be found.');
    }
    if ($field === 'monitor_event_logs') {
        $description = $after['enabled'] ? 'on, every ' . $after['interval_minutes'] . ' minutes' : 'off';
        $message = 'Set event log monitoring for "' . $row['name'] . '" to ' . $description . '.';
    } else {
        $added = $key === 'policy_monitor_add';
        $changed = $added ? array_diff($after,$old) : array_diff($old,$after);
        $message = ($added ? 'Added ' : 'Removed ') . implode(', ', $changed) . ($added ? ' to ' : ' from ')
            . ($field === 'monitor_services' ? 'monitored services' : 'monitored processes') . ' in "' . $row['name'] . '".';
    }
    return ['message'=>$message,'detail'=>['policy'=>$row['name'],'field'=>$field,'before'=>$previousDetail,'after'=>$after]];
}

function westy_admin_save_rule(PDO $pdo, string $key, array $args, array $ctx): array
{
    $automation = str_starts_with($key, 'automation_');
    $kind = $automation ? 'automation' : 'schedule';
    $row = $ctx[$kind] ?? null;
    $before = $row['name'] ?? null;
    $policy = null;
    if ($row) {
        if ((int)$row['is_enabled'] !== 0) {
            throw new WestySettingsRefused('rename_enabled', '"' . $before . '" is turned on. Rename it in Scripts and fixes; it will need approval again afterwards.');
        }
        if ($before === $args['name']) throw new WestySettingsRefused('unchanged','The item already has that name.');
        $input = $row;
        $input['name'] = $args['name'];
        if ($automation) {
            $policy = self_healing_v2_policy_fetch($pdo, (int)$row['id']);
            if ($policy !== null) {
                $input['automation_mode'] = 'v2';
                $input['match_rule_key'] = $policy['match_rule_key'];
                $script = script_get((int)$row['script_id']);
                if (!$script || !automation_v2_contract($row+['v2_policy'=>$policy], $script)['ok']) {
                    throw new WestySettingsRefused('writer_refused','Review this fix and its saved script before renaming it.');
                }
            }
        }
    } else {
        $input = $args;
        if ($automation) $input['match_severity'] ??= 'any';
        $input['script_id'] = (int)$ctx['script']['id'];
        $input['scope_id'] = $ctx['scope_id'];
        if (($input['automation_mode'] ?? null) === 'v2' && (isset($input['cooldown_min']) || isset($input['max_per_day']))) {
            throw new WestySettingsRefused('invalid_arguments','A reviewed fix uses the limits saved with its built-in script.');
        }
    }
    $saved = $automation ? automation_save_routed($input, null, $pdo) : schedule_save($input, null);
    if (!$saved['ok']) throw new WestySettingsRefused('writer_refused', $saved['error']);
    $current = westy_admin_target($pdo, $kind, (int)$saved['id']);
    if ($row) {
        $unchanged = array_diff_key($row, ['name'=>true,'updated_at'=>true]);
        if ($unchanged !== array_intersect_key($current, $unchanged)
            || ($policy !== null && $policy !== self_healing_v2_policy_fetch($pdo, (int)$row['id']))) {
            throw new WestySettingsRefused('writer_refused','Renaming this item would also change another setting.');
        }
    } elseif ((int)$current['is_enabled'] !== 0) {
        throw new RuntimeException('New settings must be off');
    }
    $name = $current['name'];
    $type = $automation ? 'alert-triggered fix' : 'scheduled task';
    $message = $row ? 'Renamed the ' . $type . ' "' . $before . '" to "' . $name . '".'
        : 'Created the ' . $type . ' "' . $name . '" turned off.';
    $detail = ['before'=>$before,'after'=>$name];
    if ($key === 'automation_create') $detail += ['automation_id'=>(int)$current['id'],'script_id'=>(int)$current['script_id']];
    return ['message'=>$message, 'detail'=>$detail];
}

function westy_admin_disable(PDO $pdo, string $key, array $args, array $ctx): array
{
    $automation = $key === 'automation_disable';
    $row = $ctx[$automation ? 'automation' : 'schedule'];
    $id = (int)$row['id'];
    $result = $automation ? automation_set_enabled($id, false) : schedule_set_enabled($id, false);
    if (!$result['ok']) throw new WestySettingsRefused('writer_refused', $result['error']);
    if (!$result['changed']) throw new WestySettingsRefused('unchanged','This item is already off.');
    return ['message'=>'Turned off "' . $row['name'] . '".','detail'=>['name'=>$row['name'],'before'=>'on','after'=>'off']];
}

function westy_admin_enable(PDO $pdo, string $key, array $args, array $ctx): array
{
    $kind = $key === 'automation_enable' ? 'automation' : 'schedule';
    $row = $ctx[$kind];
    $id = (int)$row['id'];
    $result = $kind === 'automation' ? automation_enable_locked($pdo, $id) : schedule_enable_locked($pdo, $id);
    if (!$result['ok']) throw new WestySettingsRefused($result['reason'] ?? 'writer_refused', $result['error']);
    if (!$result['changed']) throw new WestySettingsRefused('unchanged', '"' . $row['name'] . '" is already on.');
    $use = $result['standing_approval'] ?? null;
    $approval = ['item'=>$use['item'] ?? 'person', 'script'=>$use['script'] ?? 'person'];
    $audit = "$kind#$id enabled";
    if ($use !== null) {
        $approval['revision'] = (int)$use['revision'];
        $audit .= ' approval=standing_policy rev=' . $approval['revision'];
    }
    $audit .= ' item=' . $approval['item'] . ' script=' . $approval['script'];
    $label = $kind === 'automation' ? 'alert-triggered fix' : 'scheduled task';
    return ['message'=>'Turned on the ' . $label . ' "' . $row['name'] . '".', 'audit'=>$audit,
        'detail'=>['name'=>$row['name'],'before'=>'off','after'=>'on','approval'=>$approval]];
}

function westy_admin_import(PDO $pdo, string $key, array $args, array $ctx): array
{
    $catalog = mp_builtin_script_catalog();
    if (mp_catalog_validate($catalog)) throw new WestySettingsRefused('invalid_catalog','The built-in catalog could not be verified.');
    $entries = array_intersect_key(array_column($catalog,null,'key'), array_flip($args['keys']));
    if (count($entries) !== count($args['keys'])) throw new WestySettingsRefused('target_missing','Unknown catalog keys: '
        . implode(', ', array_diff($args['keys'],array_keys($entries))) . '.');
    $plan = mp_catalog_import_plan($catalog, $args['keys'], westy_admin_catalog_index($pdo, $entries));
    if ($plan['update']) {
        $name = $plan['update'][0][0]['name'];
        throw new WestySettingsRefused('catalog_conflict', 'The library copy of "' . $name
            . '" differs from the built-in version. Review and update it in Fix library.');
    }
    foreach ($plan['skip'] as [$item,$reason]) {
        if ($reason !== 'up_to_date') throw new WestySettingsRefused('catalog_conflict','The library has a conflicting copy of "' . $item . '". Review it in Fix library.');
    }
    $result = mp_catalog_import_locked($pdo, $plan, null, tenant_require());
    if (!$result['created'] && !$result['claimed']) throw new WestySettingsRefused('unchanged','The selected scripts are already up to date.');
    $current = array_column($plan['skip'],0);
    $changed = array_values(array_diff($args['keys'],$current));
    return ['message'=>'Imported ' . implode(', ', $changed) . ' into Fix library.',
        'detail'=>['before'=>['current'=>$current, 'replaced'=>[], 'linked'=>array_column(array_column($plan['claim'],0),'key')],
            'after'=>$args['keys']]];
}

function westy_admin_recipe(PDO $pdo, string $key, array $args, array $ctx): array
{
    $catalogKey = $args['catalog_key'];
    $recipe = array_column(westy_repair_recipes(),null,'catalog_key')[$catalogKey] ?? null;
    if (!$recipe) throw new WestySettingsRefused('target_missing','No built-in fix matched "' . $catalogKey . '".');
    $disabled = $key === 'builtin_fix_off';
    if (!$disabled && !westy_repair_recipe_config_allows($recipe, $pdo)) {
        throw new WestySettingsRefused('fix_restricted','Your settings keep this built-in fix off.');
    }
    if (westy_recipe_override_disabled($pdo, $catalogKey) === $disabled) throw new WestySettingsRefused('unchanged','The built-in fix already has that setting.');
    westy_recipe_override_write($pdo, $catalogKey, $disabled, null, (int)ai_staff_current()['id']);
    return ['message'=>'Set the built-in fix "' . $catalogKey . '" to ' . ($disabled ? 'off' : 'on') . ' for Westy.',
        'detail'=>['catalog_key'=>$catalogKey,'before'=>$disabled?'allowed':'disabled','after'=>$disabled?'disabled':'allowed']];
}
