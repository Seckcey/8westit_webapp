<?php
/** Setup for the current alert case. The only caller inputs used to select work are two row IDs. */
declare(strict_types=1);
require_once __DIR__.'/westy_admin_actions.php';
require_once __DIR__.'/ai_staff.php';
require_once __DIR__.'/policy_admin.php';
require_once __DIR__.'/westy_case_log.php';
require_once __DIR__.'/westy_routes.php';

enum WestySetupStep: string
{
    case Import = 'import';
    case Create = 'create';
    case Enable = 'enable';
    case Monitor = 'monitor';

    public function action(): string
    {
        return match ($this) {
            self::Import => 'catalog_import',
            self::Create => 'automation_create',
            self::Enable => 'automation_enable',
            self::Monitor => 'policy_monitor_add',
        };
    }
}

/** The optional case-log API may report a recoverable write failure as an empty result. */
final class WestySetupLogUnavailable extends RuntimeException {}

final class WestyCaseSetup
{
    private static function recipe(string $rule): ?array
    {
        $recipe = westy_repair_recipe($rule);
        return ($recipe['action_class'] ?? null) === 'C1' && !westy_route_diagnose_only($rule) ? $recipe : null;
    }

    private static function monitorService(string $rule): ?string
    {
        $recipe = self::recipe($rule);
        $service = $recipe ? mp_catalog_restart_service_name($recipe['catalog_key']) : null;
        return $service !== null && isset(MP_RESTART_SERVICES[$service]) && $rule === 'svc_running:'.$service ? $service : null;
    }

    /** Pure. Even the planner takes the catalog key and title from the exact stored rule's recipe. */
    public static function plan(string $rule, array $facts): ?array
    {
        $recipe = self::recipe($rule);
        if (!$recipe) return null;
        if (array_key_exists('monitor_policy', $facts)) {
            $service = self::monitorService($rule);
            if ($service === null) return null;
            $policy = $facts['monitor_policy'];
            $plan = ['step'=>WestySetupStep::Monitor];
            if (!$policy) return $plan + ['note'=>'This client needs one monitoring policy assigned only to it.'];
            $services = json_decode($policy['doc_json'], true)['monitor_services'] ?? [];
            if (is_array($services)) {
                foreach ($services as $listed) {
                    if (is_string($listed) && strcasecmp($service, $listed) === 0) return null;
                }
            }
            return $plan + ['args'=>['policy'=>(int)$policy['id'],'list'=>'monitor_services','values'=>[$service]]];
        }
        $key = $recipe['catalog_key'];
        if ($facts['created'] !== null) {
            $own = $facts['own_fix'];
            if (!$own || (int)$own['is_enabled'] !== 0) return null;
            $plan = ['step'=>WestySetupStep::Enable];
            if ((int)$facts['created']['script_id'] !== $facts['script_id'] || (int)$own['script_id'] !== $facts['script_id']
                || $own['scope_type'] !== 'client' || (int)$own['scope_id'] !== $facts['client_id'] || $own['match_rule'] !== $rule) {
                return $plan + ['note'=>'The fix this case created has changed. Review it in Scripts and fixes.'];
            }
            return $plan + ['args'=>['automation'=>(int)$own['id']]];
        }
        if ($facts['status'] !== 'up_to_date' || ($facts['rollback_status']??'up_to_date')!=='up_to_date') {
            // The same locked import executor used by chat names the conflicting row and refuses it.
            return ['step'=>WestySetupStep::Import,'args'=>['keys'=>$recipe['value_kind']==='service_startable'?[$key,$recipe['rollback']]:[$key]]];
        }
        if ($facts['covered']) return null;
        $plan = ['step'=>WestySetupStep::Create];
        if ($facts['name_taken']) return $plan + ['note'=>'A fix already has this name. Review it in Scripts and fixes.'];
        return $plan + ['args'=>['name'=>self::name($recipe, $facts['client_name']), 'automation_mode'=>'v2',
            'match_rule'=>$rule,'scope_type'=>'client','scope'=>$facts['client_id'],'script'=>$facts['script_id']]];
    }

    private static function name(array $recipe, string $client): string
    {
        return mb_substr('Westy: '.$recipe['title'].' ('.$client.')', 0, 160);
    }

    /** The alert inherits its tenant through the agent. No free text is selected from any case input. */
    private static function current(PDO $pdo, int $sid, string $workflow, bool $monitor, bool $lock): ?array
    {
        $tid = tenant_require();
        $beforeRepair = " AND s.status='active' AND al.status='open' AND w.remote_state='working'
            AND w.pending_payload IS NULL AND w.attempts<10 AND w.created_at>=?";
        $params = [$tid,$tid,$tid,$sid,$workflow];
        if (!$monitor) $params[] = gmdate('Y-m-d H:i:s', time() - WESTY_QUEUE_ITEM_SECONDS);
        $case = tenant_query($pdo, "SELECT s.id,s.tenant_id,s.user_id,s.agent_id,s.ai_staff_id,s.workflow_key,
                w.alert_id,w.customer_id,w.ticket_id,c.id AS client_id,c.name AS client_name,al.rule_key
            FROM westy_diag_sessions s JOIN westy_alert_workflows w ON w.tenant_id=s.tenant_id AND w.session_id=s.id
                AND w.agent_id=s.agent_id AND w.id=s.workflow_key
            JOIN westy_alert_queue_items qi ON qi.tenant_id=s.tenant_id AND qi.session_id=s.id
            JOIN agents ag ON ag.id=s.agent_id AND ag.tenant_id=s.tenant_id AND ag.is_archived=0
            JOIN clients c ON c.tenant_id=ag.tenant_id AND c.id=ag.client_id AND c.suite_customer_id=w.customer_id
            JOIN alerts al ON al.id=w.alert_id AND al.agent_id=ag.id
            WHERE s.tenant_id=? AND w.tenant_id=? AND c.tenant_id=? AND s.id=? AND w.id=?"
            .($monitor ? '' : $beforeRepair).($lock ? westy_stop_lock($pdo) : ''), $params)->fetch(PDO::FETCH_ASSOC);
        if (!$case) return null;
        if ($monitor) {
            $attempt = westy_repair_current_attempt($pdo, ['id'=>$workflow,'session_id'=>$sid,'ticket_id'=>$case['ticket_id']], $lock);
            if (($attempt['state'] ?? null) !== 'verified' || $attempt['workflow_id'] !== $workflow) return null;
            $case['verified_run_id'] = (int)$attempt['automation_run_id'];
            $rule = tenant_query($pdo, 'SELECT o.trigger_rule_key FROM westy_repair_attempts r
                JOIN automation_runs ar ON ar.id=r.automation_run_id JOIN automation_run_outcomes o ON o.automation_run_id=ar.id
                WHERE r.tenant_id=? AND r.workflow_id=? AND ar.id=? AND ar.alert_id=? AND ar.agent_id=?'
                .($lock ? ai_staff_share_lock($pdo) : ''), [$tid,$workflow,$case['verified_run_id'],$case['alert_id'],$case['agent_id']])->fetchColumn();
            if ($rule !== $case['rule_key']) return null;
        }
        return $case;
    }

    /** Continuations retain the same workflow_key. Chat rows cannot establish ownership of a fix. */
    private static function history(PDO $pdo, array $case, bool $lock): array
    {
        $tid = tenant_require();
        $key = ai_staff_case_key($case);
        $share = $lock ? ai_staff_share_lock($pdo) : '';
        $rows = tenant_query($pdo, "SELECT a.action,a.action_class,a.client_id,a.detail FROM ai_actions a
            JOIN westy_diag_sessions s ON s.id=a.session_id AND s.tenant_id=a.tenant_id
            WHERE a.tenant_id=? AND s.tenant_id=? AND s.workflow_key=? AND a.phase='recorded'
            AND a.action_class IN ('A1','A2') AND a.actor_user_id IS NULL ORDER BY a.id".$share, [$tid,$tid,$key]);
        $taken = [];
        $created = null;
        foreach ($rows as $row) {
            $detail = json_decode($row['detail'], true, 32, JSON_THROW_ON_ERROR);
            $step = WestySetupStep::tryFrom($detail['step'] ?? '');
            if (!$step || $step->action() !== $row['action'] || ($detail['case'] ?? null) !== $key) continue;
            $taken[$step->value] = true;
            if ($step === WestySetupStep::Create && $row['action_class'] === 'A1'
                && (int)$row['client_id'] === (int)$case['client_id'] && is_int($detail['automation_id'] ?? null)
                && $detail['automation_id'] > 0 && is_int($detail['script_id'] ?? null) && $detail['script_id'] > 0) {
                $created = $detail;
            }
        }
        return [$taken,$created];
    }

    private static function monitorPolicy(PDO $pdo, int $client, bool $lock): ?array
    {
        $tid = tenant_require();
        // Discover the candidate without taking assignment locks ahead of its policy. During
        // the locked pass the tenant already serializes changes to the client's assignments.
        $assigned = tenant_query($pdo, "SELECT id,policy_id FROM policy_assignments WHERE tenant_id=?
            AND scope_type='client' AND scope_id=? AND is_enabled=1 ORDER BY id LIMIT 2", [$tid,$client])->fetchAll(PDO::FETCH_ASSOC);
        if (count($assigned) !== 1) return null;
        $suffix = $lock ? westy_stop_lock($pdo) : '';
        $policy = tenant_query($pdo, 'SELECT id,doc_json FROM policies WHERE tenant_id=? AND id=?'.$suffix,
            [$tid,$assigned[0]['policy_id']])->fetch(PDO::FETCH_ASSOC);
        if (!$policy) return null;
        // Count rows, including duplicate scopes that the chat scope display intentionally groups.
        $rows = tenant_query($pdo, 'SELECT id,scope_type,scope_id FROM policy_assignments WHERE tenant_id=?
            AND policy_id=? AND is_enabled=1 ORDER BY id LIMIT 2'.$suffix, [$tid,$policy['id']])->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1 || $rows[0]['id'] !== $assigned[0]['id'] || $rows[0]['scope_type'] !== 'client'
            || (int)$rows[0]['scope_id'] !== $client) return null;
        return $policy;
    }

    /** The policy and its assignments are locked first, just as in policy_admin_update's etag refresh. */
    private static function monitorFleetNote(PDO $pdo, int $client): ?string
    {
        $agents = $pdo->prepare('SELECT os_name FROM agents WHERE tenant_id=? AND client_id=? AND is_archived=0
            ORDER BY id'.westy_stop_lock($pdo));
        $agents->execute([tenant_require(),$client]);
        foreach ($agents as $agent) {
            $os = trim((string)$agent['os_name']);
            $platform = mp_agent_platform($agent);
            // The native agents ignore this directive. Require a recognizable OS label, not a
            // family mentioned somewhere in unrelated text. Enrollment sends Linux or macOS.
            if ($platform === 'linux' && preg_match('~\A(Red Hat|GNU/Linux|[a-z]+)'
                .'(?: (?:GNU/Linux|Linux|Enterprise|Server|Stream|Leap|LTS|release|[0-9]+(?:[.-][0-9]+)*))*\z~i', $os, $label)
                && mp_platform_from_os_name($label[1]) === 'linux') continue;
            if ($platform === 'macos' && preg_match('/\A(?:macOS|Mac OS(?: X)?|OS X|Darwin(?: Kernel Version)?|Macintosh)'
                .'(?: (?:Tahoe|Sequoia|Sonoma|Ventura|Monterey|Big Sur|Catalina|Mojave|High Sierra|Sierra))?'
                .'(?: [0-9]+(?:\.[0-9]+)*)?\z/i', $os)) continue;
            if (mp_os_name_is_server($os)) return 'This client has servers.';
            // A bare "Windows" is also what the Windows agent reports when WMI cannot read
            // the caption. Only a complete desktop caption establishes a workstation.
            if ($platform !== 'windows' || !preg_match('/\A(?:Microsoft )?Windows (?:XP|Vista|7|8(?:\.1)?|10|11)'
                .'(?: (?:Home(?: Basic| Premium| Single Language)?|Starter|Business|Ultimate|Pro(?:fessional)?(?: for Workstations| Education)?'
                .'|Education|(?:IoT )?Enterprise(?: (?:LTSC|LTSB)(?: 20[0-9]{2})?)?|SE))?(?: (?:N|K|KN))?\z/i', $os)) {
                return 'This client has computers whose operating system is unknown.';
            }
        }
        return null;
    }

    private static function checkMonitorTarget(array $case, array $args, array $ctx): void
    {
        $service = self::monitorService($case['rule_key']);
        if ($service === null || $args['list'] !== 'monitor_services' || $args['values'] !== [$service]) {
            throw new WestySettingsRefused('target_changed','The service to monitor changed.');
        }
        $client = (int)$case['client_id'];
        if ((int)$ctx['policy']['id'] !== $args['policy'] || $ctx['clients'] !== [$client] || $ctx['assignments'] !== ['client:'.$client]) {
            throw new WestySettingsRefused('scope_changed','The monitoring policy assignment changed.');
        }
    }

    private static function decision(PDO $pdo, array $case, ?array $created, bool $lock): ?array
    {
        $rule = $case['rule_key'];
        $recipe = self::recipe($rule);
        if (!$recipe) return null;
        $monitor = isset($case['verified_run_id']);
        if ($monitor && self::monitorService($rule) === null) return null;
        if ($monitor) {
            $plan = self::plan($rule, ['monitor_policy'=>self::monitorPolicy($pdo, (int)$case['client_id'], $lock)]);
        } else {
            $tid = tenant_require();
            $catalog = array_column(mp_builtin_script_catalog(), null, 'key');
            $entry = $catalog[$recipe['catalog_key']];
            $undo = $recipe['value_kind']==='service_startable'?$catalog[$recipe['rollback']]:null;
            // A page edit may hold the parent or script before checking another row (including
            // the creator FK). With the case's authority already locked, never queue behind it.
            $suffix = $lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE NOWAIT' : '';
            $own = $created ? tenant_query($pdo, 'SELECT id,script_id,scope_type,scope_id,is_enabled,match_rule FROM automations
                WHERE tenant_id=? AND id=?'.$suffix, [$tid,$created['automation_id']])->fetch(PDO::FETCH_ASSOC) : null;
            $scripts = $undo ? tenant_query($pdo,'SELECT * FROM scripts WHERE tenant_id=? AND (catalog_key IN (?,?) OR name IN (?,?))'.$suffix,
                [$tid,$entry['key'],$undo['key'],$entry['name'],$undo['name']]) : tenant_query($pdo,
                'SELECT * FROM scripts WHERE tenant_id=? AND (catalog_key=? OR name=?)'.$suffix,[$tid,$entry['key'],$entry['name']]);
            $index = mp_catalog_owned_rows_index($scripts, $tid);
            $library = mp_catalog_entry_resolution($entry, $index['by_key'], $index['by_name']);
            $script = (int)($library['row']['id'] ?? 0);
            $client = (int)$case['client_id'];
            $covered = $nameTaken = false;
            if ($library['status'] === 'up_to_date' && $created === null) {
                $covered = tenant_query($pdo, "SELECT a.id FROM automations a
                    LEFT JOIN sites st ON a.scope_type='site' AND st.id=a.scope_id
                    LEFT JOIN device_groups g ON a.scope_type='group' AND g.id=a.scope_id
                    LEFT JOIN agents d ON a.scope_type='device' AND d.id=a.scope_id AND d.tenant_id=a.tenant_id
                    WHERE a.tenant_id=? AND a.script_id=? AND (a.scope_type='global' OR
                        (a.scope_type='client' AND a.scope_id=?) OR st.client_id=? OR g.client_id=? OR d.client_id=?)
                    LIMIT 1".$suffix, [$tid,$script,$client,$client,$client,$client])->fetchColumn() !== false;
                $nameTaken = tenant_query($pdo, 'SELECT id FROM automations WHERE tenant_id=? AND LOWER(name)=LOWER(?) LIMIT 1'.$suffix,
                    [$tid,self::name($recipe, $case['client_name'])])->fetchColumn() !== false;
            }
            $plan = self::plan($rule, ['created'=>$created,'own_fix'=>$own,'status'=>$library['status'],
                'client_id'=>$client,'client_name'=>$case['client_name'],'script_id'=>$script,'covered'=>$covered,'name_taken'=>$nameTaken,
                'rollback_status'=>$undo?mp_catalog_entry_resolution($undo,$index['by_key'],$index['by_name'])['status']:null]);
            if ($plan && (!mp_catalog_pin_ok($entry) || ($undo && !mp_catalog_pin_ok($undo)))) {
                $plan = ['step'=>$plan['step'],'note'=>'The built-in script could not be verified. Review it in Fix library.'];
            }
        }
        return $plan;
    }

    private static function marked(PDO $pdo, array $case, WestySetupStep $step, array $taken, bool $lock): bool
    {
        if (isset($taken[$step->value])) return true;
        $stepKey = 'setup:'.$step->value;
        return tenant_query($pdo, 'SELECT seq FROM westy_case_log_entries WHERE tenant_id=? AND case_id=?
            AND step_key IN (?,?) LIMIT 1'.($lock ? westy_stop_lock($pdo) : ''),
            [tenant_require(),ai_staff_case_key($case),$stepKey,$stepKey.':suggested'])->fetchColumn() !== false;
    }

    private static function staff(PDO $pdo, array $case): array
    {
        if (!westy_repair_enabled()) throw new WestySettingsRefused('repair_disabled','Automatic repair setup is stopped.');
        if (westy_stop_config()) throw new WestySettingsRefused('staff_stopped','Westy is stopped.');
        if (westy_intake_state($pdo, true)['stopped']) throw new WestySettingsRefused('intake_stopped','Westy intake is stopped.');
        $stop = westy_stop_fence($pdo, $case);
        if ($stop !== null) throw new WestySettingsRefused($stop,'A Westy Stop prevents setup for this case.');
        $client = (int)$case['client_id'];
        $actor = westy_admin_require_staff($pdo, [$client], requireReadableSponsor: true);
        $overrides = cfg('ai_staff', [])['caps'] ?? [];
        $limit = array_key_exists('settings_client_day', $overrides) ? $overrides['settings_client_day'] : 3;
        if (!is_int($limit) || $limit < 0 || $limit > 1000) throw new WestySettingsRefused('cap_unavailable','The daily client settings limit could not be checked.');
        $count = tenant_query($pdo, "SELECT COUNT(*) FROM ai_actions WHERE tenant_id=? AND client_id=? AND phase='recorded'
            AND action_class IN ('A1','A2') AND created_at>=?".ai_staff_share_lock($pdo),
            [tenant_require(),$client,gmdate('Y-m-d H:i:s', time()-86400)])->fetchColumn();
        if ((int)$count >= min(3, $limit)) throw new WestySettingsRefused('client_cap','Westy has reached the daily settings limit for this client.');
        return $actor;
    }

    /** Only a checked refusal is final for this case. A Stop or unavailable check aborts the transaction. */
    private static function refusalNote(WestySettingsRefused $error): string
    {
        return match ($error->reason) {
            'sponsor_missing','settings_cap','client_cap','queue_changed','recipe_unavailable','device_wide_unavailable','policy_restricted',
            'client_authority','notify_only','target_changed','scope_changed','target_missing','target_ambiguous',
            'suggest_only','invalid_arguments','catalog_conflict','writer_refused','prior_rejection','standing_required',
            'approval_blocked','missing_reference','stale','malformed' => $error->getMessage(),
            default => throw $error,
        };
    }

    private static function authority(PDO $pdo, array $case, WestySetupStep $step, array $member): array
    {
        $sid = (int)$case['id'];
        $i = westy_queue_item_for_session($pdo, $sid);
        if (!westy_autonomy_unattended($pdo, $sid, true) || !$i) {
            throw new WestySettingsRefused('queue_unavailable','This case has no current alert queue item.');
        }
        if ((int)$i['alert_id'] !== (int)$case['alert_id']
            || (int)$i['agent_id'] !== (int)$case['agent_id'] || (int)$i['client_id'] !== (int)$case['client_id']
            || $i['customer_id'] !== $case['customer_id'] || $i['rule_key'] !== $case['rule_key']) {
            throw new WestySettingsRefused('queue_changed','The queued alert no longer matches this case.');
        }
        $actor = ai_staff_actor_for_session($pdo, $case, true);
        if (!$actor || (int)$actor['id'] !== (int)$member['id'] || $actor['status'] !== 'active'
            || (isset($case['ai_staff_id']) && (int)$case['ai_staff_id'] !== (int)$actor['id'])) {
            throw new WestySettingsRefused('role_stopped','The Westy technician is unavailable.');
        }
        $alert = westy_workflow_alert($pdo, (int)$case['alert_id']);
        $recipe = westy_repair_recipe($case['rule_key']);
        $allowed = $alert && westy_workflow_allowed($alert, $pdo);
        if (($recipe['value_kind']??null)==='service_startable') {
            $workflow=westy_workflow_for_session($pdo,$sid);
            if (!$workflow || !westy_repair_update_target($pdo,$workflow,$case['rule_key']))
                throw new WestySettingsRefused('recipe_unavailable','This service fix requires a reviewed check on an eligible workstation.');
        }
        if (isset(MP_DEVICE_WIDE_HELPERS[$case['rule_key']]) && $allowed) {
            if (!westy_repair_helper_target($pdo, $alert, $case['rule_key'])) {
                $metric = mp_catalog_device_wide_metric($case['rule_key']) === 'cpu' ? 'CPU' : 'memory';
                throw new WestySettingsRefused('recipe_unavailable',"This fix requires a workstation with a whole-computer $metric alert.");
            }
            if ($recipe['value_kind']==='baseline_band' && !westy_repair_baseline_watched($alert['metric_key']))
                throw new WestySettingsRefused('recipe_unavailable','Baseline monitoring is off for this metric.');
            if (!self_healing_v2_device_wide_ready($pdo, self_healing_v2_empty_instance_form($case['rule_key'], $alert['metric_key']))) {
                throw new WestySettingsRefused('device_wide_unavailable','Whole-computer repair storage is unavailable. A technician must review this alert.');
            }
        }
        if (!$allowed || !$recipe || $recipe['action_class'] !== 'C1'
            || !westy_repair_recipe_enabled($recipe, $pdo, strict: true)) {
            throw new WestySettingsRefused('recipe_unavailable','This built-in fix is unavailable for this case.');
        }
        // These are the same recipe-specific capability keys checked at repair reservation and delivery.
        $key = $recipe['catalog_key'];
        if (($key === 'maint_clear_temp' && !westy_policy_allows($pdo, 'temporary_cleanup'))
            || (mp_catalog_data_drive_letter($key) !== null && !westy_policy_allows($pdo, 'temporary_cleanup'))
            || (in_array($key, ['fix_restart_spooler','maint_clear_print_queue'], true) && !westy_policy_allows($pdo, 'print_repair'))
            || ((mp_catalog_restart_service_name($key) !== null || $key === 'sec_defender_update_sigs' || in_array($key, MP_DEVICE_WIDE_HELPERS, true)) && !westy_policy_allows($pdo, 'low_risk_actions'))) {
            throw new WestySettingsRefused('policy_restricted','The current Westy policy does not allow this repair.');
        }
        $effective = westy_autonomy_effective($pdo, $case, 'C1', $recipe);
        if ($effective['client_id'] === null || isset($effective['limits']['unavailable']) || isset($effective['limits']['storage'])
            || isset($effective['limits']['route'])) {
            // Both stored rules above match this change-eligible recipe. A route fallback
            // here means the effective-level reader could not verify one of its inputs.
            throw new WestySettingsRefused('authority_unavailable','The client settings could not be checked.');
        }
        if ($effective['client_id'] !== (int)$case['client_id'] || !in_array($effective['level'], ['auto_notify','auto'], true)) {
            throw new WestySettingsRefused('client_authority','The client settings must allow automatic repairs before Westy can set up this fix.');
        }
        if ($step === WestySetupStep::Enable && $effective['level'] !== 'auto') {
            throw new WestySettingsRefused('notify_only','This client requires notice before Westy can turn it on. Review it in Scripts and fixes.');
        }
        return [$actor,$effective];
    }

    /** The page reader returns null for both an absent policy and a failed read. A final case
     * refusal needs to distinguish them. The approval gate already took its material locks. */
    private static function standingPolicy(PDO $pdo): ?array
    {
        $policy = automation_standing_read($pdo, true);
        if ($policy === null && tenant_query($pdo, 'SELECT tenant_id FROM automation_standing_policy WHERE tenant_id=?'
            .ai_staff_share_lock($pdo), [tenant_require()])->fetchColumn() !== false) {
            throw new WestySettingsRefused('storage_unavailable','The built-in scripts policy could not be checked.');
        }
        return $policy;
    }

    /** The page also admits personal approvals. Unattended activation additionally needs standing
     * coverage and no rejection anywhere in either history. All these rows were locked by its gate. */
    private static function verifyCoverage(PDO $pdo, array $fix): void
    {
        $script = mp_lock_row($pdo, 'scripts', (int)$fix['script_id']);
        $fix = self_healing_v2_policy_attach($pdo, $fix, true);
        $itemHistory = mp_lock_decisions($pdo, 'automation', (int)$fix['id']);
        $scriptHistory = mp_lock_decisions($pdo, 'script', (int)$fix['script_id']);
        $standing = self::standingPolicy($pdo);
        if (in_array('rejected', array_column($itemHistory, 'decision'), true)
            || in_array('rejected', array_column($scriptHistory, 'decision'), true)) {
            throw new WestySettingsRefused('prior_rejection','A previous review rejected this fix or its script.');
        }
        if (!$standing || !$script || !automation_standing_material_covered('automation', $fix, $script, $standing)) {
            throw new WestySettingsRefused('standing_required','The built-in scripts policy does not cover this fix and its script.');
        }
    }

    private static function line(PDO $pdo, array $case, WestySetupStep $step, string $text, bool $suggested): void
    {
        $key = 'setup:'.$step->value.($suggested ? ':suggested' : '');
        if ($suggested && $step === WestySetupStep::Enable) $text = 'The fix is still off. '.$text;
        if ($suggested && $step === WestySetupStep::Monitor) {
            $text .= ' To monitor '.self::monitorService($case['rule_key']).', add it in the policy editor to a policy for the workstations.';
        }
        $entry = westy_case_log_step($pdo, $case['workflow_key'], $key, $suggested ? 'note' : 'action', $text,
            ['system'=>true,'recipe_rule'=>$case['rule_key']]);
        if (!$entry || $entry['seq'] >= 501 || tenant_query($pdo, 'SELECT entry_sha256 FROM westy_case_log_entries
            WHERE tenant_id=? AND case_id=? AND step_key=?'.westy_stop_lock($pdo),
            [tenant_require(),$case['workflow_key'],$key])->fetchColumn() !== $entry['entry_sha256']) {
            throw new WestySetupLogUnavailable('Setup case line could not be recorded');
        }
    }

    public static function run(PDO $pdo, ?array $session, array $workflow): bool
    {
        try {
            if (func_num_args() !== 3 || $pdo->inTransaction() || $pdo !== db()) return false;
            $monitor = $session === null;
            $sid = (int)($monitor ? ($workflow['session_id'] ?? 0) : ($session['id'] ?? 0));
            $case = self::current($pdo, $sid, (string)($workflow['id'] ?? ''), $monitor, false);
            if (!$case) return false;
            [$taken,$created] = self::history($pdo, $case, false);
            $plan = self::decision($pdo, $case, $created, false);
            if (!$plan || self::marked($pdo, $case, $plan['step'], $taken, false)) return false;
            $step = $plan['step'];
            $action = westy_admin_actions()[$step->action()];
            $discovered = null;
            try {
                if (isset($plan['args'])) {
                    $args = $action['validator']($plan['args'], true);
                    $discovered = westy_admin_context($pdo, $action['key'], $args);
                }
            } catch (WestySettingsRefused $e) { $discovered = $e; }

            return mp_active_tenant_write($pdo, tenant_require(), static function () use ($pdo,$case,$plan,$step,$action,$discovered,$monitor): bool {
                $note = null;
                $handoff = false;
                try { $member = self::staff($pdo, $case); }
                catch (WestySettingsRefused $e) { $note = self::refusalNote($e); }
                $current = self::current($pdo, (int)$case['id'], $case['workflow_key'], $monitor, true);
                if ($current !== $case) return false;
                if (!$monitor && tenant_query($pdo, 'SELECT automation_run_id FROM westy_repair_attempts
                    WHERE tenant_id=? AND workflow_id=? LIMIT 1'.westy_stop_lock($pdo), [tenant_require(),$case['workflow_key']])->fetchColumn() !== false) return false;
                [$taken,$created] = self::history($pdo, $current, true);
                if (self::marked($pdo, $current, $step, $taken, true)) return false;
                if ($note === null) {
                    try { [$actor,$effective] = self::authority($pdo, $current, $step, $member); }
                    catch (WestySettingsRefused $e) {
                        $note = self::refusalNote($e);
                        $handoff = $e->reason === 'device_wide_unavailable';
                        if ($handoff && (!westy_queue_session_can_dispatch($pdo, (int)$current['id'])
                            || westy_diag_probe_executing($pdo, (int)$current['id']))) return false;
                    }
                }
                if ($note === null) {
                    // The queue rule hash can lock assignments. Take the monitor policy before
                    // that check. Scripts and automations are needed only after all authority passes.
                    if ($monitor) {
                        $next = self::decision($pdo, $current, $created, true);
                        if (!$next) return false;
                        $note = self::monitorFleetNote($pdo, (int)$current['client_id']);
                    }
                    if ($note === null && !westy_queue_session_can_dispatch($pdo, (int)$current['id'], true, $monitor)) return false;
                    if (!$monitor) $next = self::decision($pdo, $current, $created, true);
                    if (!$next || $next['step'] !== $step) return false;
                    $note ??= $next['note'] ?? null;
                    if ($note === null && $discovered instanceof WestySettingsRefused) $note = self::refusalNote($discovered);
                    if ($note === null && ($next !== $plan || !is_array($discovered))) $note = 'The setup target changed. Review the current settings.';
                }
                $tail = tenant_query($pdo, 'SELECT seq FROM westy_case_log_entries WHERE tenant_id=? AND case_id=?
                    ORDER BY seq DESC LIMIT 1'.westy_stop_lock($pdo), [tenant_require(),$case['workflow_key']])->fetchColumn();
                if ((int)$tail >= 500) return false; // Entry 501 belongs to the log-full notice.
                if ($note !== null) {
                    self::line($pdo, $current, $step, $note, true);
                    if ($handoff) {
                        // The ordinary workflow hands a closed, unverified session to its technician.
                        if (!westy_diag_session_close($pdo, tenant_require(), (int)$current['id'], 'error', null, 'escalation:gate_refused')) {
                            throw new RuntimeException(mp_catalog_device_wide_metric($current['rule_key'])==='cpu' ? 'CPU case handoff could not be recorded' : 'Memory case handoff could not be recorded');
                        }
                        return true;
                    }
                    return false;
                }
                // On a refusal the only committed write is the suggestion. Keep the case locked
                // across rollback so another tick cannot execute between the refusal and its marker.
                $pdo->exec('SAVEPOINT westy_setup_setting');
                try {
                    $args = $action['validator']($next['args'], true);
                    if ($step === WestySetupStep::Create && ($args['scope_type'] !== 'client' || $args['scope'] !== $effective['client_id'])) {
                        throw new WestySettingsRefused('scope_changed','The client for this fix changed.');
                    }
                    $ctx = westy_admin_context($pdo, $action['key'], $args, $discovered);
                    if ($monitor) {
                        // The chat validator normalizes the list. Check the original values as built.
                        self::checkMonitorTarget($current, $next['args'], $ctx);
                    } elseif ($step !== WestySetupStep::Import && $ctx['clients'] !== [$effective['client_id']]) {
                        throw new WestySettingsRefused('scope_changed','The client for this setting changed.');
                    }
                    $record = ['actor_user_id'=>null,'session_id'=>(int)$case['id'],'agent_id'=>(int)$case['agent_id'],
                        'client_id'=>$effective['client_id'],'effective_level'=>$effective['level'],'client_policy_rev'=>$effective['client_revision'],
                        'detail'=>['step'=>$step->value,'case'=>$case['workflow_key']]];
                    $saved = westy_admin_save_setting($pdo, $step->action(), $args, $ctx, $actor, $record, 'case='.$case['workflow_key']);
                    if ($step === WestySetupStep::Enable) self::verifyCoverage($pdo, $ctx['automation']);
                    $text = match ($step) {
                        WestySetupStep::Import => 'Added the built-in script for '.westy_repair_recipe($case['rule_key'])['title'].'. Remove it in Fix library.',
                        WestySetupStep::Create => 'Created "'.$saved['detail']['after'].'". The fix is off until its approval is checked. Remove it in Scripts and fixes.',
                        WestySetupStep::Enable => 'Turned on "'.$ctx['automation']['name'].'". Turn it off or remove it in Scripts and fixes.',
                        WestySetupStep::Monitor => $saved['message'].' Remove it in the policy editor.',
                    };
                    self::line($pdo, $current, $step, $text, false);
                    $pdo->exec('RELEASE SAVEPOINT westy_setup_setting');
                    return true;
                } catch (WestySettingsRefused $e) {
                    if (!$pdo->inTransaction()) throw $e;
                    if ($step === WestySetupStep::Enable && in_array($e->reason, ['approval_blocked','stale'], true)) {
                        self::standingPolicy($pdo);
                    }
                    // These page helpers erase the database cause. The script already exists under
                    // our lock. An unreadable script or an unconfirmed switch is not a case refusal.
                    if ($e->reason === 'writer_refused'
                        && (($step === WestySetupStep::Create && $e->getMessage() === 'Pick a script.')
                            || ($step === WestySetupStep::Enable && $e->getMessage() === 'Update failed.'))) throw $e;
                    // The page also uses its generic code when its v2 or approval helpers are
                    // unavailable. An untyped enable refusal is conclusive only with the master off.
                    if ($e->reason === 'writer_refused' && (($step === WestySetupStep::Enable && automation_enabled())
                        || ($step === WestySetupStep::Create && (!function_exists('mp_catalog_self_heal_profile_for_script')
                            || !function_exists('self_healing_v2_profile_bind') || !function_exists('self_healing_v2_policy_save'))))) throw $e;
                    $pdo->exec('ROLLBACK TO SAVEPOINT westy_setup_setting');
                    $pdo->exec('RELEASE SAVEPOINT westy_setup_setting');
                    if ($e->reason === 'unchanged') return false;
                    self::line($pdo, $current, $step, self::refusalNote($e), true);
                    return false;
                }
            });
        } catch (Throwable $e) {
            if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 3572) {
                // MySQL NOWAIT. The driver already recognizes serialization failures for retry.
                throw new PDOException('A concurrent edit locked the setup target', 40001, $e);
            }
            if (self::retryable($e)) throw $e;
            return false;
        }
    }

    private static function retryable(Throwable $e): bool
    {
        return westy_stop_retryable_database_error($e) || automation_standing_transient_error($e)
            || ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 3572);
    }
}

function westy_case_setup_before_repair(PDO $pdo, array $session, array $workflow): bool
{
    return func_num_args() === 3 && WestyCaseSetup::run($pdo, $session, $workflow);
}

function westy_case_setup_after_repair(PDO $pdo, array $workflow): bool
{
    return func_num_args() === 2 && WestyCaseSetup::run($pdo, null, $workflow);
}
