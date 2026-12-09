<?php
/** Pure wire, path, state and platform contracts. No portal configuration or database. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/file_transfer.php';
require_once __DIR__ . '/../lib/capabilities.php';

function ft_expect(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
}

$name = 'report.txt';
$path = 'C:\\Reports\\report.txt';
$hash = hash('sha256', 'ab');
ft_expect(ft_clean_name("C:\\unused/rep\0ort.txt") === $name, 'clean display base');
foreach (['', '..', '.', 'NUL.txt', 'COM1', 'a:b', 'a*', "bad\xff"] as $bad) {
    ft_expect(ft_clean_name($bad) === null, 'reject unsafe base');
}
ft_expect(strlen(ft_clean_name(str_repeat('a', 230))) <= 120, 'bound the display name');
ft_expect(ft_pull_path($path) && ft_pull_path('D:\\Reports\\two words.csv'), 'local single file');
foreach (['relative', 'C:relative', 'C:\\', 'C:\\a\\..\\b', 'C:\\a:stream', 'C:\\*.txt',
    '\\\\share\\dir\\file', '\\\\?\\C:\\file', 'C:\\dir.\\file', 'C:\\a\\NUL',
    'C:\\Windows\\System32\\config\\SAM', 'D:\\Profiles\\sample\\.ssh\\key',
    'C:\\Profiles\\sample\\AppData\\Local\\Browser\\User Data\\Default\\Login Data'] as $bad) {
    ft_expect(!ft_pull_path($bad), 'reject ambiguous or protected path');
}
$push = ['v'=>1,'transfer'=>8,'name'=>$name,'bytes'=>2,'sha256'=>$hash];
$pull = ['v'=>1,'transfer'=>8,'path'=>$path,'max_bytes'=>104857600];
foreach (['file_push'=>$push, 'file_pull'=>$pull] as $type=>$wire) {
    ft_expect(ft_parse_payload($type, json_encode(array_reverse($wire, true))) === $wire, 'exact canonical fields');
    foreach ([$wire + ['extra'=>0], array_replace($wire, ['v'=>'1']), array_replace($wire, ['transfer'=>0])] as $bad) {
        ft_expect(ft_parse_payload($type, json_encode($bad)) === null, 'reject non-contract payload');
    }
    $agent = ['os_name'=>'Windows','capabilities_json'=>'["file_transfer"]','agent_version'=>'1.32.0'];
    ft_expect(mp_agent_job_decision($agent, $type)['ok'], 'planned Windows job floor');
    foreach ([['agent_version'=>'1.31.9'],['capabilities_json'=>'[]'],['os_name'=>'Linux']] as $change) {
        ft_expect(!mp_agent_job_decision(array_replace($agent,$change), $type)['ok'], 'platform/capability/version required');
    }
}
$saved = FT_SEND_DIR . '\\' . $name;
foreach (['push'=>['saved_as'=>$saved], 'pull'=>['name'=>$name]] as $dir=>$extra) {
    $wire = ['ok'=>true,'bytes'=>2,'sha256'=>$hash] + $extra;
    ft_expect(ft_parse_result($dir, json_encode($wire), $name) === $wire, 'bounded success');
    foreach ([$wire + ['data'=>'x'], array_replace($wire,['bytes'=>'2']), array_replace($wire,['bytes'=>104857601]),
        array_replace($wire,['sha256'=>str_repeat('z',64)]), array_replace($wire,[key($extra)=>'untrusted']),
        ['ok'=>false,'reason'=>'untrusted'], ['ok'=>false,'reason'=>'not_found','text'=>'untrusted']] as $bad) {
        ft_expect(ft_parse_result($dir,json_encode($bad),$name) === ['ok'=>false,'reason'=>'invalid_result'], 'generic failure');
    }
    ft_expect(ft_parse_result($dir,'{"ok":false,"reason":"timed_out"}',$name) === ['ok'=>false,'reason'=>'timed_out'], 'closed reason');
    foreach (['{"ok":false,"reason":"write_failed","reason":"timed_out"}',
        '{"ok":false,"reason":"write_failed","rea\u0073on":"timed_out"}',
        str_repeat(' ',2049).'{"ok":false,"reason":"timed_out"}'] as $invalid) {
        ft_expect(ft_parse_result($dir,$invalid,$name) === ['ok'=>false,'reason'=>'invalid_result'], 'duplicate or oversized receipt');
    }
}
foreach ([['push','uploading','queued'],['push','queued','delivering'],['push','delivering','done'],
    ['pull','queued','receiving'],['pull','receiving','ready'],['pull','ready','downloaded'],['pull','downloaded','expired']] as $move) {
    ft_expect(ft_can_move(...$move), 'permitted transition');
}
foreach ([['push','done','queued'],['pull','failed','ready'],['pull','expired','receiving'],
    ['pull','queued','ready'],['push','receiving','ready'],['pull','unknown','failed']] as $move) {
    ft_expect(!ft_can_move(...$move), 'no resurrection or unknown states');
}
ft_expect(ft_storage_path('/private', 2, str_repeat('a',32)) === '/private/2/' . str_repeat('a',32), 'server address');
foreach (['../name',str_repeat('z',32),$name] as $bad) ft_expect(ft_storage_path('/private',2,$bad) === null, 'reject unsafe disk name');
ft_expect(ft_storage_path('/private',0,str_repeat('a',32)) === null, 'no tenantless address');
echo "File transfer pure tests passed\n";
