const test = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {execFileSync} = require('node:child_process');
test('script source selector preserves existing routes and escapes its presentation',()=>{
 assert.match(execFileSync('php',['portal/tests/script_library_navigation_test.php'],{encoding:'utf8'}), /5 source navigation cases passed/);
 const read=p=>readFileSync(p,'utf8');
 const nav=read('portal/lib/script_library_navigation.php');
 assert.doesNotMatch(nav,/\b(?:db|tenant_query|csrf_token|mp_community_\w+)\s*\(/);
 assert.match(read('portal/public/automation.php'), /if \(\$isAdmin\): mp_script_library_source_nav\('yours'\)/);
 assert.match(read('portal/public/script_catalog.php'), /mp_script_library_source_nav\('built-in'\)/);
 assert.match(read('portal/public/script_library.php'), /mp_script_library_source_nav\(\$view\)/);
});
