<?php
declare(strict_types=1);

// CI redirects the ASCII fixture file to stdin so the original suite sees the recorded bytes.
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

if (($argv[1]??null)==='--show-native-line') {
    // Use the same PHP read as the former Windows CI command to make its first record visible.
    $records=file('php://stdin',FILE_IGNORE_NEW_LINES);
    if ($records===false) throw new RuntimeException('could not read the native fixture stream');
    echo 'Native pipe line 0 received ',isset($records[0])?restart_fixture_preview($records[0]):'<missing>',PHP_EOL;
    return;
}
if (isset($argv[1]) && $argv[1]!=='--parse-checks') exit(2);

try {
    require __DIR__.'/westy_restart_signal_test.php';
} catch (RuntimeException $error) {
    // Report the actual string PHP compared, including any unexpected framing bytes.
    if (preg_match('/\Acheck line ([0-9]+)\z/',$error->getMessage(),$match) && isset($lines[(int)$match[1]])) {
        $detail=' received '.restart_fixture_preview($lines[(int)$match[1]]);
    } elseif ($error->getMessage()==='six PowerShell fixture results' && isset($lines) && is_array($lines)) {
        $detail=' received '.count($lines).', first line '.restart_fixture_preview($lines[0]??'');
    } else {
        throw $error;
    }
    throw new RuntimeException($error->getMessage().$detail,0,$error);
}

signal_expect(restart_fixture_preview("a\r\nb")==='"a\r\nb"'
    && restart_fixture_preview("\xEF\xBB\xBF")==='"\357\273\277"'
    && strlen(restart_fixture_preview(str_repeat("\xFF",201)))<=200,'escaped and bounded fixture diagnostics');
if (!isset($argv[1])) return;
// Bind each canonical success record to its synthetic case as well as to the server parser.
foreach ([null,'cbs_pending','wu_pending','file_renames','rename_pending'] as $index=>$pending) {
    $expected=$base;
    if ($pending!==null) $expected[$pending]=true;
    signal_expect($lines[$index]==='MP-CHECK-V1 '.json_encode($expected,JSON_THROW_ON_ERROR),
        'check line '.$index.' received '.restart_fixture_preview($lines[$index]));
}
echo 'Restart fixture line 0 received ',restart_fixture_preview($lines[0]),PHP_EOL;
