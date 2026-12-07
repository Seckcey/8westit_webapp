<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit(2);

function restart_fixture_preview(string $record):string
{
    $preview='"';
    foreach (str_split(substr($record,0,200)) as $byte) {
        $escaped=addcslashes($byte,"\0..\37\177..\377\\\"");
        if (strlen($preview)+strlen($escaped)>196) return $preview.'..."';
        $preview.=$escaped;
    }
    return $preview.'"';
}

if (restart_fixture_preview("a\r\nb")!=='"a\r\nb"'
    || restart_fixture_preview("\xEF\xBB\xBF")!=='"\357\273\277"'
    || strlen(restart_fixture_preview(str_repeat("\xFF",201)))>200) {
    throw new RuntimeException('escaped and bounded fixture diagnostics');
}
if (!isset($argv[1])) {
    require __DIR__.'/westy_restart_signal_test.php';
    return;
}
if (!in_array($argv[1],['--parse-checks','--show-native-line'],true)) exit(2);
require_once __DIR__.'/../lib/westy_case_check_parser.php';

$input=isset($argv[2]) ? file_get_contents($argv[2]) : stream_get_contents(STDIN);
if ($input===false) throw new RuntimeException('could not read the restart fixture stream');
$lines=explode("\n",str_replace("\r\n","\n",$input));
if (end($lines)==='') array_pop($lines);
if (count($lines)!==6) {
    throw new RuntimeException('six PowerShell fixture results expected, received '.count($lines)
        .', first line '.restart_fixture_preview($lines[0]??''));
}

$base=['workstation'=>true,'cbs_pending'=>false,'wu_pending'=>false,'file_renames'=>false,'rename_pending'=>false,'uptime_days'=>10];
$pendingFlags=[null,'cbs_pending','wu_pending','file_renames','rename_pending'];
$fields=westy_restart_signal_fields();
foreach ($lines as $index=>$rawLine) {
    // Windows PowerShell can prefix a native pipe with one UTF-8 BOM. It belongs to the stream.
    $line=$index===0 && str_starts_with($rawLine,"\xEF\xBB\xBF") ? substr($rawLine,3) : $rawLine;
    $expected=null;
    if ($index<count($pendingFlags)) {
        $expected=$base;
        $flag=$pendingFlags[$index];
        if ($flag!==null) $expected[$flag]=true;
    }
    $json=$expected===null ? null : json_encode($expected,JSON_THROW_ON_ERROR);
    $expectedLine=$json===null ? 'The Windows restart indicators could not be read.' : 'MP-CHECK-V1 '.$json;
    $diagnostic='check line '.$index.' received '.restart_fixture_preview($rawLine);
    if ($line!==$expectedLine) throw new RuntimeException($diagnostic);

    $parsed=westy_case_parse_line('MP-CHECK-V1 ','restart_signal',$fields,'script_signal',$rawLine);
    $valid=$json===null ? $parsed['state']==='missing'
        : $parsed['state']==='captured' && $parsed['json']===$json && $parsed['values']===$expected;
    if (!$valid) throw new RuntimeException($diagnostic);
}
echo 'Six restart fixture records passed. Line 0 received ',restart_fixture_preview($lines[0]),PHP_EOL;
