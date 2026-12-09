<?php
declare(strict_types=1);
require_once __DIR__ . '/file_transfer_mysql_fixture.php';
[$db] = ft_test_database();
mp_test_execute_sql_file($db, __DIR__ . '/../db/schema.sql');
$ddl = static fn() => $db->query('SHOW CREATE TABLE file_transfers')->fetchColumn(1);
$enum = static fn() => $db->query("SHOW COLUMNS FROM jobs LIKE 'job_type'")->fetch();
$fresh = $ddl();
$db->exec('DROP TABLE file_transfers');
li_test_apply_job_enum($db);
$before = $enum();
$db->exec("INSERT INTO agents(agent_uid, auth_token_hash) VALUES(UUID(),SHA2(UUID(),256))");
$seed = $db->prepare('INSERT INTO jobs(agent_id,job_type,payload) VALUES(1,?,"")');
preg_match_all("/'([^']+)'/",$before['Type'],$types);
foreach ($types[1] as $type) $seed->execute([$type]);
$snapshot = $db->query('SELECT id,job_type,job_type+0 AS ordinal FROM jobs ORDER BY id')->fetchAll();
$migration = mp_test_migration('2026-12-10_file_transfers.sql');
mp_test_execute_sql_file($db,$migration);
mp_test_execute_sql_file($db,$migration);
ft_check($fresh === $ddl(),'identical fresh and upgraded table, including keys and defaults');
ft_check($enum()['Type'] === substr($before['Type'],0,-1) . ",'file_push','file_pull')"
    && $enum()['Default'] === $before['Default'],'append only, same default');
ft_check($db->query('SELECT id,job_type,job_type+0 AS ordinal FROM jobs ORDER BY id')->fetchAll() === $snapshot,
    'every historical job and ordinal survives');
foreach (['file_push','file_pull'] as $type) $seed->execute([$type]);
echo "File transfer migration tests passed\n";
