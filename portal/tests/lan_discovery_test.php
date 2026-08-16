<?php
/**
 * LAN discovery (PR 1): portal unit tests for lib/lan.php. CLI only. FULLY HERMETIC.
 *
 *   php portal/tests/lan_discovery_test.php
 *
 * DB-free, web-server-free, and fully ISOLATED FROM THE CHECKOUT: builds a private portal tree
 * in the OS temp dir, copies the ACTUAL bootstrap.php + capabilities.php + lan.php into it, and writes a test-only
 * config.php INSIDE that tree. The pure surface (gate helpers, MAC/subnet normalization, report
 * sanitization) is proven with injected config and no database; the DB-touching upsert is thin
 * PDO plumbing by design (mp_job_insert philosophy) and is covered by the sanitize contract here.
 * Exit 0 = all pass. NEVER deploy portal/tests/ to the web host (CLI harness only).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-landisc-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $FIXTURE_PREFIX . bin2hex(random_bytes(9));

$hermetic_rmtree = static function (string $dir) use ($tmpParent, $FIXTURE_PREFIX): void {
    if ($dir === '') return;
    if (is_link($dir)) return;
    $real = realpath($dir);
    if ($real === false) return;
    $realN   = str_replace('\\', '/', $real);
    $parentN = str_replace('\\', '/', $tmpParent);
    if (strpos($realN, $parentN . '/') !== 0) return;
    if (strlen($realN) <= strlen($parentN) + 1) return;
    if (strncmp(basename($realN), $FIXTURE_PREFIX, strlen($FIXTURE_PREFIX)) !== 0) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $p) {
        $path = $p->getPathname();
        if (is_link($path) || $p->isFile()) { @unlink($path); }
        elseif ($p->isDir()) { @rmdir($path); }
    }
    @rmdir($real);
};
register_shutdown_function(static function () use ($hermetic_rmtree, $root): void { $hermetic_rmtree($root); });

if (!@mkdir($root, 0700, true) || !@mkdir($root . '/portal/lib', 0700, true) || !@mkdir($root . '/portal/config', 0700, true)) {
    fwrite(STDERR, "could not create the private fixture tree\n"); exit(2);
}
echo "MP_TEMP_ROOT=$root\n";

$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'capabilities.php', 'lan.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}
if (file_put_contents($root . '/portal/config/config.php', "<?php\nreturn [];\n") === false) {
    fwrite(STDERR, "could not write the fixture config\n"); exit(2);
}

// bootstrap.php calls mb_internal_encoding() at include time; shim only when the extension is absent.
if (!function_exists('mb_internal_encoding')) {
    function mb_internal_encoding($encoding = null) { return true; }
    function mb_substr($s, $start, $len = null, $enc = null) { return substr((string)$s, (int)$start, $len === null ? null : (int)$len); }
}

require_once $root . '/portal/lib/lan.php';   // the COPY, confined to the private temp tree

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}
$setCfg = static function ($lan) : void { global $CONFIG; $CONFIG['lan_discovery'] = $lan; };

echo "lan discovery: gates, normalization, sanitize\n";

/* ── Gate helpers (fail closed: missing/malformed = off) ───────────────────── */
$setCfg(null);                                  t('gate absent => off', lan_enabled() === false);
$setCfg('garbage');                             t('gate malformed => off', lan_enabled() === false);
$setCfg(['enabled' => false]);                  t('enabled=false => off', lan_enabled() === false);
$setCfg(['enabled' => true]);                   t('enabled=true => on', lan_enabled() === true);
$setCfg([]);                                    t('interval default 6', lan_scan_interval_hours() === 6);
$setCfg(['scan_interval_hours' => 0]);          t('interval clamps low to 1', lan_scan_interval_hours() === 1);
$setCfg(['scan_interval_hours' => 100]);        t('interval clamps high to 72', lan_scan_interval_hours() === 72);
$setCfg(['scan_interval_hours' => 12]);         t('interval honors value', lan_scan_interval_hours() === 12);

/* ── MAC + subnet normalization ────────────────────────────────────────────── */
t('mac colon ok', lan_normalize_mac('aa:bb:cc:dd:ee:ff') === 'AA:BB:CC:DD:EE:FF');
t('mac dash ok', lan_normalize_mac('aa-bb-cc-dd-ee-ff') === 'AA:BB:CC:DD:EE:FF');
t('mac bare ok', lan_normalize_mac('aabbccddeeff') === 'AA:BB:CC:DD:EE:FF');
t('mac short rejected', lan_normalize_mac('aabbcc') === '');
t('mac non-hex rejected', lan_normalize_mac('zz:bb:cc:dd:ee:ff') === '');
t('mac empty rejected', lan_normalize_mac('') === '');
t('subnet of ip', lan_subnet24('10.0.0.7') === '10.0.0');
t('subnet rejects ipv6', lan_subnet24('fe80::1') === '');
t('subnet rejects garbage', lan_subnet24('hello') === '');

/* ── Report sanitize (untrusted agent input) ───────────────────────────────── */
t('non-array => null', lan_sanitize_report('nope') === null);
t('missing nodes => null', lan_sanitize_report(['x' => 1]) === null);
t('nodes not array => null', lan_sanitize_report(['nodes' => 'x']) === null);
$empty = lan_sanitize_report(['nodes' => []]);
t('empty nodes ok', is_array($empty) && $empty['nodes'] === [] && $empty['truncated'] === false);

$good = lan_sanitize_report(['nodes' => [[
    'ip' => '10.0.0.25', 'mac' => 'aa-bb-cc-dd-ee-ff', 'hostname' => "PC-01\x07",
    'os_guess' => 'windows', 'open_ports' => [3389, 445, 445, 9999, '22'], 'is_gateway' => true,
]]]);
$gn = $good['nodes'][0] ?? null;
t('good node kept', $gn !== null);
t('mac normalized', $gn && $gn['mac'] === 'AA:BB:CC:DD:EE:FF');
t('hostname control chars stripped', $gn && $gn['hostname'] === 'PC-01');
t('ports filtered+deduped+sorted', $gn && $gn['open_ports'] === '22,445,3389');
t('gateway flag kept', $gn && $gn['is_gateway'] === 1);

$bad = lan_sanitize_report(['nodes' => [
    ['ip' => 'not-an-ip'], ['ip' => 'fe80::1'], ['mac' => 'aa:bb:cc:dd:ee:ff'],
    ['ip' => '10.0.0.9', 'os_guess' => 'plan9', 'unknown_key' => 'x'],
]]);
t('bad rows dropped, good kept', is_array($bad) && count($bad['nodes']) === 1);
t('unknown os => empty', $bad['nodes'][0]['os_guess'] === '');
t('missing mac => empty', $bad['nodes'][0]['mac'] === '');
t('missing ports => empty', $bad['nodes'][0]['open_ports'] === '');

$many = ['nodes' => []];
for ($i = 0; $i < 600; $i++) $many['nodes'][] = ['ip' => '10.0.0.' . (($i % 250) + 1)];
$cap = lan_sanitize_report($many);
t('512-node cap + truncated', is_array($cap) && count($cap['nodes']) === 512 && $cap['truncated'] === true);
$tr = lan_sanitize_report(['nodes' => [], 'truncated' => 1]);
t('truncated flag passthrough', $tr['truncated'] === true);

/* ── lan_agent_mac (managed-agent MAC from inventory) ──────────────────────── */
$inv = ['network' => [
    ['ipv4' => '10.0.0.50', 'mac' => 'aa-bb-cc-dd-ee-01'],
    ['ipv4' => '192.168.1.5', 'mac' => 'AABBCCDDEE02'],
]];
t('mac matching local_ip wins', lan_agent_mac(['local_ip' => '192.168.1.5'], $inv) === 'AA:BB:CC:DD:EE:02');
t('mac normalized from any form', lan_agent_mac(['local_ip' => '10.0.0.50'], $inv) === 'AA:BB:CC:DD:EE:01');
t('no ip match => first MAC fallback', lan_agent_mac(['local_ip' => '172.16.0.9'], $inv) === 'AA:BB:CC:DD:EE:01');
t('no inventory => empty', lan_agent_mac(['local_ip' => '10.0.0.50'], null) === '');
t('empty inventory nets => empty', lan_agent_mac(['local_ip' => 'x'], ['network' => 'garbage']) === '');
t('no usable MACs => empty', lan_agent_mac(['local_ip' => ''], ['network' => [['ipv4' => '1.2.3.4', 'mac' => '']]]) === '');
t('skips empty MAC, uses next NIC', lan_agent_mac(['local_ip' => ''],
    ['network' => [['ipv4' => '1.2.3.4', 'mac' => ''], ['ipv4' => '5.6.7.8', 'mac' => 'aabbccddee03']]]) === 'AA:BB:CC:DD:EE:03');

/* ── Wake resolution when agents.local_ip is blank ──────────────────────────────
 * Measured 2026-08-08: four of seven production agents carry an EMPTY agents.local_ip
 * while lan_nodes holds a fresh, correct IP + MAC for the same machines. Wake then fails
 * twice over — the target's own /24 is underivable, and the sender lookup (which matched on
 * agents.local_ip) finds nobody, even when the online agent that DISCOVERED the target is
 * sitting on that exact segment. Discovery data is the fallback for both. */

/* lan_effective_ip: an agent's usable address — reported first, discovered second. */
t('effective ip prefers reported local_ip',
    lan_effective_ip(['local_ip' => '192.168.0.5', 'discovered_ip' => '10.9.9.9']) === '192.168.0.5');
t('effective ip falls back to discovered',
    lan_effective_ip(['local_ip' => '', 'discovered_ip' => '192.168.0.5']) === '192.168.0.5');
t('effective ip ignores malformed local_ip',
    lan_effective_ip(['local_ip' => 'unknown', 'discovered_ip' => '192.168.0.5']) === '192.168.0.5');
t('effective ip ignores IPv6 local_ip',
    lan_effective_ip(['local_ip' => 'fe80::1', 'discovered_ip' => '192.168.0.5']) === '192.168.0.5');
t('effective ip ignores malformed discovered_ip',
    lan_effective_ip(['local_ip' => '', 'discovered_ip' => 'nope']) === '');
t('effective ip empty when neither is known',
    lan_effective_ip(['local_ip' => '', 'discovered_ip' => '']) === '');
t('effective ip tolerates missing keys', lan_effective_ip([]) === '');

/* lan_agent_node: the discovered node that IS this managed agent. */
$nodes = [
    ['matched_agent_id' => 7,    'ip' => '192.168.0.52', 'mac' => 'BC:FC:E7:DB:7C:50', 'last_seen_at' => '2026-08-08 09:53:27'],
    ['matched_agent_id' => 5,    'ip' => '192.168.0.54', 'mac' => 'A8:A1:59:32:C3:EF', 'last_seen_at' => '2026-08-07 21:52:35'],
    ['matched_agent_id' => 5,    'ip' => '192.168.0.99', 'mac' => '',                  'last_seen_at' => '2026-07-31 19:53:48'],
    ['matched_agent_id' => null, 'ip' => '192.168.0.77', 'mac' => 'AA:BB:CC:DD:EE:FF', 'last_seen_at' => '2026-08-08 09:53:27'],
];
$n5 = lan_agent_node(['id' => 5], $nodes);
t('agent node found by matched_agent_id', $n5 !== null && $n5['ip'] === '192.168.0.54');
t('agent node picks the newest of several', $n5 !== null && $n5['mac'] === 'A8:A1:59:32:C3:EF');
t('agent node ignores other agents', (lan_agent_node(['id' => 9], $nodes)) === null);
t('agent node ignores unmatched nodes', (lan_agent_node(['id' => 0], $nodes)) === null);
t('agent node with no nodes at all', lan_agent_node(['id' => 5], []) === null);

/* lan_wake_target: the address + MAC a wake actually needs. */
$inv = ['network' => [['ipv4' => '192.168.0.5', 'mac' => 'D0-67-E5-EB-79-85'], ['ipv4' => '10.0.0.1', 'mac' => 'AABBCCDDEE99']]];
$reported = lan_wake_target(['id' => 10, 'local_ip' => '192.168.0.5'], null, lan_agent_mac(['local_ip' => '192.168.0.5'], $inv));
t('wake target uses the reported ip', $reported['ip'] === '192.168.0.5');
t('wake target uses the inventory NIC matching local_ip', $reported['mac'] === 'D0:67:E5:EB:79:85');

$discovered = lan_wake_target(['id' => 5, 'local_ip' => ''], $nodes[1], 'AA:BB:CC:DD:EE:99');
t('wake target falls back to the discovered ip', $discovered['ip'] === '192.168.0.54');
t('wake target prefers the MAC measured on the segment over a guessed NIC',
    $discovered['mac'] === 'A8:A1:59:32:C3:EF');

$noNodeMac = lan_wake_target(['id' => 5, 'local_ip' => ''], $nodes[2], 'AA:BB:CC:DD:EE:99');
t('wake target keeps the inventory MAC when the node has none', $noNodeMac['mac'] === 'AA:BB:CC:DD:EE:99');
t('wake target still takes the ip from that node', $noNodeMac['ip'] === '192.168.0.99');

$nothing = lan_wake_target(['id' => 6, 'local_ip' => ''], null, '');
t('wake target empty when nothing is known', $nothing['ip'] === '' && $nothing['mac'] === '');
$macOnly = lan_wake_target(['id' => 6, 'local_ip' => ''], null, 'AA:BB:CC:DD:EE:99');
t('wake target reports a MAC with no ip', $macOnly['ip'] === '' && $macOnly['mac'] === 'AA:BB:CC:DD:EE:99');

/* lan_pick_wol_sender: who can actually broadcast onto that /24. */
$always = static function (array $r): bool { return true; };
$never  = static function (array $r): bool { return false; };
$onlineIds = static function (array $ids): callable {
    return static function (array $r) use ($ids): bool { return in_array((int)($r['id'] ?? 0), $ids, true); };
};

$lanCap = json_encode(['lan_scan']);
$dc1  = ['id' => 10, 'hostname' => 'RPM-DC1',  'os_name' => 'Microsoft Windows Server 2016 Standard', 'capabilities_json' => $lanCap, 'local_ip' => '',             'discovered_ip' => '192.168.0.5'];
$win  = ['id' => 2,  'hostname' => 'DESK',     'os_name' => 'Microsoft Windows 11 Pro',               'capabilities_json' => $lanCap, 'local_ip' => '192.168.0.83', 'discovered_ip' => ''];
$mac  = ['id' => 9,  'hostname' => 'Mac mini', 'os_name' => 'macOS',                                  'capabilities_json' => $lanCap, 'local_ip' => '192.168.0.195','discovered_ip' => ''];
$linux = ['id' => 8, 'hostname' => 'LINUX',    'os_name' => 'Ubuntu 26.04 LTS',                       'capabilities_json' => $lanCap, 'local_ip' => '192.168.0.196','discovered_ip' => ''];
$noCap = ['id' => 7, 'hostname' => 'OLD-WIN',  'os_name' => 'Microsoft Windows 11 Pro',               'capabilities_json' => null,    'local_ip' => '192.168.0.197','discovered_ip' => ''];
$away = ['id' => 3,  'hostname' => 'OTHER',    'os_name' => 'Microsoft Windows 11 Pro',               'capabilities_json' => $lanCap, 'local_ip' => '10.0.0.4',     'discovered_ip' => ''];

$pick = lan_pick_wol_sender([$dc1], '192.168.0', $always);
t('sender found via discovered ip when local_ip is blank', $pick !== null && (int)$pick['id'] === 10);
t('sender ignored when its discovered ip is on another /24',
    lan_pick_wol_sender([$away], '192.168.0', $always) === null);
t('sender must be online', lan_pick_wol_sender([$dc1], '192.168.0', $never) === null);
t('mac agents can never send even with a forged Windows capability',
    lan_pick_wol_sender([$mac], '192.168.0', $always) === null);
t('linux agents can never inherit the Windows sender contract',
    lan_pick_wol_sender([$linux], '192.168.0', $always) === null);
t('Windows agents must advertise the exact LAN capability',
    lan_pick_wol_sender([$noCap], '192.168.0', $always) === null);
t('restricted agents are skipped and a capable Windows agent is chosen',
    (lan_pick_wol_sender([$mac, $linux, $noCap, $win], '192.168.0', $always)['id'] ?? 0) === 2);
t('offline candidate skipped, online one chosen',
    (lan_pick_wol_sender([$dc1, $win], '192.168.0', $onlineIds([2]))['id'] ?? 0) === 2);
t('no candidates at all', lan_pick_wol_sender([], '192.168.0', $always) === null);
t('empty subnet matches nobody', lan_pick_wol_sender([$dc1, $win], '', $always) === null);
t('candidate with no usable address skipped',
    lan_pick_wol_sender([['id' => 4, 'os_name' => 'Microsoft Windows 11 Pro', 'capabilities_json' => $lanCap, 'local_ip' => '', 'discovered_ip' => '']], '192.168.0', $always) === null);

/* ── Matching a discovered node to a managed agent ──────────────────────────────
 * The link was made ONLY by `agents.local_ip = node.ip`. With local_ip blank on most of the fleet
 * the link never forms: RALLS-HOME is discovered and online at 192.168.0.56 with MAC
 * 50:EB:F6:CE:A9:3A, its own inventory records exactly that IP and MAC, and matched_agent_id was
 * still NULL — so its device page could not offer a wake. The agent's inventory MAC is the second
 * key. */

$invOf = static function (string $ip, string $mac): array {
    return ['network' => [['ipv4' => $ip, 'mac' => $mac]]];
};

$map = lan_agent_mac_map([
    ['id' => 6, 'inventory' => $invOf('192.168.0.56', '50:EB:F6:CE:A9:3A')],
    ['id' => 7, 'inventory' => $invOf('192.168.0.52', 'BC-FC-E7-DB-7C-50')],
]);
t('mac map keys are normalized MACs', isset($map['50:EB:F6:CE:A9:3A']) && isset($map['BC:FC:E7:DB:7C:50']));
t('mac map values are agent ids', ($map['50:EB:F6:CE:A9:3A'] ?? null) === 6);
t('mac map skips agents with no inventory', lan_agent_mac_map([['id' => 9, 'inventory' => null]]) === []);
t('mac map skips unusable MACs', lan_agent_mac_map([['id' => 9, 'inventory' => $invOf('1.2.3.4', 'nope')]]) === []);
t('mac map collects every NIC of an agent', count(lan_agent_mac_map([
    ['id' => 4, 'inventory' => ['network' => [
        ['ipv4' => '10.0.0.1', 'mac' => 'AA:BB:CC:DD:EE:01'],
        ['ipv4' => '10.0.0.2', 'mac' => 'AA:BB:CC:DD:EE:02'],
    ]]],
])) === 2);
// A MAC claimed by two agents is AMBIGUOUS. Guessing would badge the wrong machine as managed and
// could aim a wake packet at someone else's NIC, so an ambiguous MAC matches nothing at all.
$dupe = lan_agent_mac_map([
    ['id' => 4, 'inventory' => $invOf('10.0.0.1', 'AA:BB:CC:DD:EE:09')],
    ['id' => 5, 'inventory' => $invOf('10.0.0.2', 'aa-bb-cc-dd-ee-09')],
]);
t('a MAC claimed by two agents matches neither', $dupe === []);

$macMap = ['50:EB:F6:CE:A9:3A' => 6];
t('is_self always wins',
    lan_node_match_id(['mac' => '50:EB:F6:CE:A9:3A', 'is_self' => true], 10, 3, $macMap) === 10);
t('an ip match is preferred over the mac map',
    lan_node_match_id(['mac' => '50:EB:F6:CE:A9:3A', 'is_self' => false], 10, 3, $macMap) === 3);
t('the mac map is the fallback when the ip match fails',
    lan_node_match_id(['mac' => '50:EB:F6:CE:A9:3A', 'is_self' => false], 10, null, $macMap) === 6);
t('mac matching is case/format insensitive',
    lan_node_match_id(['mac' => '50-eb-f6-ce-a9-3a', 'is_self' => false], 10, null, $macMap) === 6);
t('an unknown mac matches nothing',
    lan_node_match_id(['mac' => 'AA:BB:CC:DD:EE:FF', 'is_self' => false], 10, null, $macMap) === null);
t('a node with no mac and no ip match is unmatched',
    lan_node_match_id(['mac' => '', 'is_self' => false], 10, null, $macMap) === null);
t('an empty map never matches',
    lan_node_match_id(['mac' => '50:EB:F6:CE:A9:3A', 'is_self' => false], 10, null, []) === null);

/* ── Did the wake actually work? ────────────────────────────────────────────────
 * The portal said "Wake packet queued" and then never mentioned it again, so a machine that cannot
 * wake looked exactly like one that did. Wake-on-LAN needs BIOS wake enabled, the NIC's
 * magic-packet setting, and Fast Startup off — none of which Milepost can see. It CAN see whether
 * the machine came back, and saying so honestly is the difference between a diagnosis and a shrug. */

$NOW = 1000000;
t('no wake sent => no verdict', lan_wake_verdict(null, null, $NOW, 300)['state'] === 'none');

// Came online AFTER the packet: that is the wake working.
$woke = lan_wake_verdict($NOW - 120, $NOW - 60, $NOW, 300, 'done', 0);
t('checked in after the packet => woke', $woke['state'] === 'woke');
t('woke reports how long it took', $woke['seconds'] === 60);

// Still within the grace window and nothing yet: honest "waiting", not a failure.
t('inside the grace window => waiting', lan_wake_verdict($NOW - 60, $NOW - 600, $NOW, 300, 'done', 0)['state'] === 'waiting');
t('never seen at all, inside grace => waiting', lan_wake_verdict($NOW - 60, null, $NOW, 300, 'done', 0)['state'] === 'waiting');

// Past the grace window with no check-in: say so, and say what to look at.
$dead = lan_wake_verdict($NOW - 900, $NOW - 5000, $NOW, 300, 'done', 0);
t('past the grace window => no response', $dead['state'] === 'no_response');
t('never seen at all, past grace => no response', lan_wake_verdict($NOW - 900, null, $NOW, 300, 'done', 0)['state'] === 'no_response');

// A check-in from BEFORE the packet proves nothing — it is the stale timestamp that was already there.
t('a check-in older than the packet is not a wake',
    lan_wake_verdict($NOW - 120, $NOW - 300, $NOW, 300, 'done', 0)['state'] === 'waiting');
// Exactly at the boundary counts as woke (>= sent), not as a coincidence to discard.
t('a check-in at the same second counts as woke',
    lan_wake_verdict($NOW - 120, $NOW - 120, $NOW, 300, 'done', 0)['state'] === 'woke');

/* ── A wake that was never SENT must never be reported as unanswered ────────────
 * The verdict was measured from the job's finished_at, falling back to the audit row's created_at
 * when that was NULL. But finished_at is NULL precisely when the job is still QUEUED (the sending
 * agent never claimed it) or ERRORED — so a packet that was never transmitted was described as
 * "No response N minutes after the wake packet". That is the same dishonesty this feature exists to
 * remove, reintroduced one layer down. The job's STATUS decides whether a packet exists at all. */

t('a queued job is not a sent packet',
    lan_wake_verdict(null, null, $NOW, 300, 'queued', null)['state'] === 'not_sent');
t('an errored job is not a sent packet',
    lan_wake_verdict($NOW - 600, null, $NOW, 300, 'error', 1)['state'] === 'not_sent');
t('an expired job is not a sent packet',
    lan_wake_verdict($NOW - 600, null, $NOW, 300, 'expired', null)['state'] === 'not_sent');
t('a running job is not a sent packet yet',
    lan_wake_verdict(null, null, $NOW, 300, 'running', null)['state'] === 'not_sent');
t('done plus exit zero plus a finish time IS a confirmed sent packet',
    lan_wake_verdict($NOW - 600, null, $NOW, 300, 'done', 0)['state'] === 'no_response');
t('done without a finish time is not a confirmed sent packet',
    lan_wake_verdict(null, null, $NOW, 300, 'done', 0)['state'] === 'not_sent');
t('done with a nonzero exit is not a confirmed sent packet',
    lan_wake_verdict($NOW - 600, null, $NOW, 300, 'done', 1)['state'] === 'not_sent');
t('done without a recorded exit is not a confirmed sent packet',
    lan_wake_verdict($NOW - 600, null, $NOW, 300, 'done', null)['state'] === 'not_sent');
t('not_sent wins even if the device happens to be online',
    lan_wake_verdict($NOW - 600, $NOW - 10, $NOW, 300, 'queued', null)['state'] === 'not_sent');
t('an omitted status fails closed instead of preserving the old false-sent behaviour',
    lan_wake_verdict($NOW - 600, null, $NOW, 300)['state'] === 'not_sent');
t('a known queued wake with no finish time is not treated as no wake',
    lan_wake_verdict(null, null, $NOW, 300, 'queued', null)['state'] === 'not_sent');
$nsText = lan_wake_verdict_text(lan_wake_verdict(null, null, $NOW, 300, 'queued', null));
t('the not_sent text does not claim a packet was sent', stripos($nsText, 'no response') === false);
t('the not_sent text says the send is unconfirmed', stripos($nsText, 'cannot confirm') !== false);

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
