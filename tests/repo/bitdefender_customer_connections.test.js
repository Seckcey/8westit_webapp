import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';

const page = readFileSync('portal/public/bitdefender.php', 'utf8');
test('client connection executes its scoped contract and display tests', () => {
  assert.match(execFileSync('php', ['portal/tests/bitdefender_customers_test.php'], {encoding:'utf8'}), /BITDEFENDER CUSTOMER TESTS PASSED/);
});
test('client mapping uses the owned selected client and validates the session before gateway calls', () => {
  assert.match(page, /\$clients = mp_bd_workspace_clients\(db\(\)\)/);
  assert.match(page, /\$clientId > 0 && \$client === null/);
  assert.match(page, /\$installationPost \? \['admin', 'tech'\] : \['admin'\]/);
  assert.match(page, /\$customerCanMap = \(\$user\['role'\] \?\? ''\) === 'admin'/);
  const csrf = page.indexOf('mp_bd_customer_form_valid($_POST, $_SESSION)');
  assert.ok(csrf > 0 && csrf < page.indexOf('mp_bd_customer_connect('));
  assert.ok(csrf < page.indexOf('mp_bd_customer_read('));
  assert.match(page, /mp_bd_customer_connect\(\$slug, \$client, \$user,/);
  assert.doesNotMatch(page, /\$_(?:GET|POST)\[['"](?:tenant|tenant_id|customer_id|suite_customer_id|actor|role)['"]\]/);
});
test('customer mode requires customer storage and both scoped catalogues before enabling installation', () => {
  const source = readFileSync('portal/lib/bitdefender_deploy_store.php','utf8');
  assert.match(source, /mp_bd_customer_deployment_pending\(\$rawConfig, \$slug\)/);
  assert.match(source, /bd_customer_storage_ready\(\$pdo\)/);
  assert.match(source, /bd_customer_binding_same\(\$catalogue\['binding'\] \?\? \[\], \$inventory\['binding'\] \?\? \[\]\)/);
  assert.match(execFileSync('php', ['portal/tests/bitdefender_customer_deployment_test.php'], {encoding:'utf8'}), /BITDEFENDER CUSTOMER DEPLOYMENT TESTS PASSED/);
  assert.match(execFileSync('php', ['tools/deploy/tests/bitdefender_customer_deployments_verifier_test.php'], {encoding:'utf8'}), /BITDEFENDER CUSTOMER MIGRATION VERIFIER PASSED/);
});
