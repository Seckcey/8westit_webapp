<?php
/** Pinned forward migration. Only catalogued DDL prefixes may be resumed. CLI only. */
declare(strict_types=1);
const BSC_MIGRATION_PATH = 'portal/db/migrations/2026-10-02_business_customer_signups.sql';
const BSC_MIGRATION_SHA256 = '407cf0378621694ae85abfb5786fcd8dad01f0c1d4913ff839ce758a95cf73cc';
const BSC_EXEC_SHA256 = '80182396b622d47fa12402db3d253ceb2cfae8217d5db7bc533cca949078d7e1';
const BSC_MIGRATION_SIZE_BYTES = 2579;
const BSC_CATALOG_SHA256 = 'b725e074fb00f9c45b19cf6cc1f0e6076fdd0fcaca67db68deab779321c8820b';
const BSC_MIGRATION_TABLES = ['business_customer_signups'];
const BSC_MIGRATION_ROUTINES = [];

function bsc_sql_statements(string $sql): array {
    $result=[]; $buffer=''; $delimiter=';';
    foreach (explode("\n", str_replace("\r\n", "\n", $sql)) as $line) {
        if (preg_match('/^DELIMITER (\S+)$/', trim($line), $match)) {
            if (trim($buffer)!=='') throw new RuntimeException('invalid delimiter boundary');
            $delimiter=$match[1]; continue;
        }
        if (str_starts_with(ltrim($line),'--') || trim($line)==='') continue;
        $buffer.=$line."\n";
        if (str_ends_with(rtrim($buffer),$delimiter)) {
            $result[]=trim(substr(rtrim($buffer),0,-strlen($delimiter))); $buffer='';
        }
    }
    if (trim($buffer)!=='') throw new RuntimeException('incomplete migration');
    return $result;
}
function bsc_normalize_sql(string $statement): string
{
    $normalized = '';
    $quote = null;
    $pendingSpace = false;
    $length = strlen($statement);
    for ($index = 0; $index < $length; $index++) {
        $character = $statement[$index];
        if ($quote === "'") {
            $normalized .= $character;
            if ($character === '\\' && $index + 1 < $length) {
                $normalized .= $statement[++$index];
            } elseif ($character === "'") {
                if ($index + 1 < $length && $statement[$index + 1] === "'") {
                    $normalized .= $statement[++$index];
                } else {
                    $quote = null;
                }
            }
            continue;
        }
        if ($quote === '"') {
            $normalized .= $character;
            if ($character === '\\' && $index + 1 < $length) {
                $normalized .= $statement[++$index];
            } elseif ($character === '"') {
                if ($index + 1 < $length && $statement[$index + 1] === '"') {
                    $normalized .= $statement[++$index];
                } else {
                    $quote = null;
                }
            }
            continue;
        }
        if ($quote === '`') {
            if ($character === '`') {
                if ($index + 1 < $length && $statement[$index + 1] === '`') {
                    $normalized .= '`';
                    $index++;
                } else {
                    $quote = null;
                }
            } else {
                $normalized .= $character;
            }
            continue;
        }
        if (ctype_space($character)) {
            $pendingSpace = $normalized !== '';
            continue;
        }
        if ($pendingSpace) {
            $normalized .= ' ';
            $pendingSpace = false;
        }
        if ($character === "'" || $character === '"') {
            $quote = $character;
            $normalized .= $character;
        } elseif ($character === '`') {
            $quote = '`';
        } else {
            $normalized .= $character;
        }
    }
    return trim($normalized);
}


function bsc_catalog(PDO $pdo): array {
    $catalog=['tables'=>[], 'triggers'=>[], 'routines'=>[]];
    foreach (BSC_MIGRATION_TABLES as $table) {
        $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute([$table]); $exists=(int)$q->fetchColumn()===1;
        $definition=$exists ? $pdo->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM)[1] : null;
        // AUTO_INCREMENT is data state; every structural byte including CHECK/FK/index definitions is retained.
        $catalog['tables'][$table]=$definition===null ? null : hash('sha256',preg_replace('/ AUTO_INCREMENT=[0-9]+\b/','',$definition));
    }
    $placeholders=implode(',',array_fill(0,count(BSC_MIGRATION_TABLES),'?'));
    $q=$pdo->prepare("SELECT TRIGGER_NAME,EVENT_OBJECT_TABLE,ACTION_TIMING,EVENT_MANIPULATION,ACTION_STATEMENT
        FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
        AND (EVENT_OBJECT_TABLE IN ($placeholders) OR TRIGGER_NAME LIKE 'business_signup%') ORDER BY TRIGGER_NAME");
    $q->execute(BSC_MIGRATION_TABLES);
    foreach ($q->fetchAll(PDO::FETCH_NUM) as $row) {
        $name=array_shift($row);$row[3]=hash('sha256',bsc_normalize_sql($row[3]));
        $catalog['triggers'][$name]=$row;
    }
    foreach (BSC_MIGRATION_ROUTINES as $name) {
        $q=$pdo->prepare('SELECT ROUTINE_TYPE,SQL_DATA_ACCESS,SECURITY_TYPE,IS_DETERMINISTIC,ROUTINE_DEFINITION
            FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE() AND ROUTINE_NAME=?');
        $q->execute([$name]);$row=$q->fetch(PDO::FETCH_NUM);
        if ($row!==false) {
            if (!is_string($row[4])) throw new RuntimeException('routine definition is not visible');
            $row[4]=hash('sha256',bsc_normalize_sql($row[4]));
            $parameters=$pdo->prepare('SELECT PARAMETER_MODE,PARAMETER_NAME,DTD_IDENTIFIER,CHARACTER_SET_NAME,COLLATION_NAME
                FROM information_schema.PARAMETERS WHERE SPECIFIC_SCHEMA=DATABASE() AND SPECIFIC_NAME=? ORDER BY ORDINAL_POSITION');
            $parameters->execute([$name]);$row[]=$parameters->fetchAll(PDO::FETCH_NUM);
        }
        $catalog['routines'][$name]=$row===false ? null : $row;
    }
    return $catalog;
}
function bsc_contract(): array {
    $file=__DIR__.'/business_customer_signup_migration_catalog.json';
    if (!is_file($file) || !hash_equals(BSC_CATALOG_SHA256,hash_file('sha256',$file))) throw new RuntimeException('catalog checksum mismatch');
    return json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
}
function bsc_snapshot(PDO $pdo): array {
    $states=bsc_contract();$actual=bsc_catalog($pdo);$position=null;
    foreach ($states as $i=>$state) if ($actual===$state) $position=$i;
    $exists=$actual['tables']['business_customer_signups']!==null;
    $count=$exists ? (int)$pdo->query('SELECT COUNT(*) FROM business_customer_signups')->fetchColumn() : 0;
    $final=$position===count($states)-1;
    $drift=$position===null || (!$final && $count!==0);
    return ['recovery_state'=>$drift?'DRIFT':($final?'FINAL':'PREFIX_'.$position),
        'position'=>$position,'schema_ok'=>$final&&!$drift,'drift'=>$drift,'prerequisites_ok'=>!$drift,
        'table_exists'=>$exists,'column_exists'=>$exists,'column_ok'=>!$drift,
        'partial_create_ok'=>!$drift&&!$final&&$position>2,'row_count'=>$count];
}
function bsc_apply(PDO $pdo,string $file): array {
    if (!is_file($file) || is_link($file) || !hash_equals(BSC_MIGRATION_SHA256,hash_file('sha256',$file))) throw new RuntimeException('payload checksum mismatch');
    if ($pdo->inTransaction()) throw new RuntimeException('ambient transaction refused');
    if ((int)$pdo->query("SELECT GET_LOCK('milepost:business-signup-migration',0)")->fetchColumn()!==1) throw new RuntimeException('migration already running');
    try {
        $statements=bsc_sql_statements(file_get_contents($file));$states=bsc_contract();
        if (count($states)!==count($statements)+1) throw new RuntimeException('catalog size mismatch');
        $pdo->exec('SET NAMES utf8mb4');$pdo->exec("SET time_zone = '+00:00'");
        $pre=bsc_snapshot($pdo);
        if ($pre['drift']) throw new RuntimeException('schema drift or populated partial state');
        $counts=[];
        foreach (['clients','managed_customer_identity_bindings','managed_customer_outbox','managed_customer_identity_outbox'] as $table) $counts[$table]=(int)$pdo->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn();
        for ($i=$pre['position'];$i<count($statements);$i++) {
            $pdo->exec($statements[$i]);
            if (bsc_catalog($pdo)!==$states[$i+1]) throw new RuntimeException('DDL checkpoint mismatch');
        }
        foreach ($counts as $table=>$count) if ($count!==(int)$pdo->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn()) throw new RuntimeException('existing record count changed; retain write freeze');
        $post=bsc_snapshot($pdo);
        if (!$post['schema_ok']) throw new RuntimeException('migration postflight failed');
        return ['ok'=>true,'resumed_from'=>$pre['recovery_state']]+$post;
    } finally { $pdo->query("SELECT RELEASE_LOCK('milepost:business-signup-migration')"); }
}
if (defined('BSC_MIGRATION_LIBRARY_ONLY')) return;
if (PHP_SAPI!=='cli') { http_response_code(404);exit; }
try {
    $args=$argv;$sub=$args[1]??'';
    $arg=static function(string $name)use($args):?string{$i=array_search($name,$args,true);return $i===false?null:($args[$i+1]??null);};
    if ($sub==='validate-manifest') {
        $m=json_decode(file_get_contents($arg('--manifest')??''),true,32,JSON_THROW_ON_ERROR);
        $keys=['kind','schemaVersion','migrationId','targetSha','repoPath','fileName','fullSha256','execSha256','mode','sizeBytes'];
        if (!is_array($m) || array_keys($m)!==$keys || ($m['sizeBytes']??null)!==BSC_MIGRATION_SIZE_BYTES) throw new RuntimeException('manifest shape mismatch');
        if (($m['kind']??'')!=='milepost-migration-package' || ($m['schemaVersion']??'')!=='1.0.0'
            || ($m['migrationId']??'')!=='business_customer_signups' || ($m['repoPath']??'')!==BSC_MIGRATION_PATH
            || ($m['fileName']??'')!==basename(BSC_MIGRATION_PATH) || ($m['fullSha256']??'')!==BSC_MIGRATION_SHA256
            || ($m['execSha256']??'')!==BSC_EXEC_SHA256 || ($m['mode']??'')!=='100644'
            || !preg_match('/\A[0-9a-f]{40}\z/D',$m['targetSha']??'')) throw new RuntimeException('manifest mismatch');
        echo $m['targetSha'],"\n";exit;
    }
    $root=$arg('--portal-root')??$arg('--app-root')??'';
    $config=require $root.'/config/config.php';$db=$config['db'];
    if (!preg_match('/\A[A-Za-z0-9_]+\z/D',$db['name']??'')) throw new RuntimeException('invalid database name');
    if ($sub==='backup-defaults') {
        $path=$arg('--out')??'';$fd=fopen($path,'x');if($fd===false)throw new RuntimeException('backup defaults creation failed');
        chmod($path,0600);
        $quote=static fn(string $v):string=>'"'.str_replace(['\\','"'],['\\\\','\\"'],$v).'"';
        $values = ['host'=>$quote($db['host']), 'port'=>(int)($db['port']??3306),
            'user'=>$quote($db['user']), 'password'=>$quote($db['pass'])];
        $lines = ['[client]'];
        foreach ($values as $key=>$value) $lines[] = $key.'='.$value;
        fwrite($fd,implode("\n",$lines)."\n");fclose($fd);echo $db['name'],"\n";exit;
    }
    $admin=in_array('--admin-socket',$args,true);
    if($admin && (!function_exists('posix_geteuid') || posix_geteuid()!==0))throw new RuntimeException('root required');
    $dsn=$admin?'mysql:unix_socket=/var/run/mysqld/mysqld.sock;dbname='.$db['name']:
        'mysql:host='.$db['host'].';port='.(int)($db['port']??3306).';dbname='.$db['name'];
    $pdo=new PDO($dsn.';charset=utf8mb4',$admin?'root':$db['user'],$admin?'':$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $result=match($sub){'plan','introspect'=>bsc_snapshot($pdo),'apply'=>bsc_apply($pdo,$arg('--migration-file')??''),default=>throw new RuntimeException('unknown command')};
    echo json_encode($result,JSON_THROW_ON_ERROR),"\n";
    exit($result['drift']?1:0);
} catch (Throwable $e) { fwrite(STDERR,"business customer signup migration refused; inspect protected release diagnostics\n");exit(1); }
