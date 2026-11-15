'use strict';

/**
 * The agent's registry key (HKLM\SOFTWARE\8WestIT\Agent holds the EnrollKey) is SYSTEM + Administrators
 * only: created that way by the installer, and re-applied and verified by the service at every start.
 * Runs in CI via `node --test "tests/repo/*.test.js"`.
 *
 *   1. Product.wxs creates the key with a protected DACL (MsiLockPermissionsEx SDDL), not the util
 *      extension's PermissionEx, which can only add entries.
 *   2. The legacy-file marker is decided only in the execute sequence, from a clean 0: with the key
 *      locked, a non-elevated UI-sequence search cannot read the existing PortalUrl and would carry a
 *      wrong marker of 1 into the server.
 *   3. The service restricts the key before it loads configuration, warns when it cannot, and the
 *      EnrollKey value is kept (401 recovery and upgrades read it).
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const stripXmlComments = (s) => s.replace(/<!--[\s\S]*?-->/g, '');
const WXS = stripXmlComments(read('agent/installer/Product.wxs'));
const ACL = read('agent/EightWestAgent/AgentRegistryAcl.cs');
const WORKER = read('agent/EightWestAgent/Worker.cs');

function block(src, open, close) {
  const i = src.indexOf(open);
  assert.ok(i >= 0, `${open} must exist`);
  const j = src.indexOf(close, i);
  assert.ok(j > i, `${close} must close ${open}`);
  return src.slice(i, j + close.length);
}

test('the installer creates the key locked: SYSTEM + Administrators, protected, inherited by subkeys', () => {
  const key = block(WXS, '<RegistryKey Root="HKLM" Key="SOFTWARE\\8WestIT\\Agent"', '</RegistryKey>');
  assert.match(key, /<RegistryKey Root="HKLM" Key="SOFTWARE\\8WestIT\\Agent" ForceCreateOnInstall="yes">/,
    'the key row must exist for the permission entry to attach to');
  assert.match(key, /<PermissionEx Id="pxAgentRegistryKey" Sddl="D:PAI\(A;CI;KA;;;SY\)\(A;CI;KA;;;BA\)" \/>/,
    'protected DACL (P), SYSTEM and Administrators full control (KA), container-inherit (CI), nothing else');
  assert.doesNotMatch(key, /util:PermissionEx/, 'the util extension only adds entries; it cannot remove the inherited Users read');
  assert.match(key, /<RegistryValue Type="string" Name="EnrollKey" Value="\[ENROLLKEY\]" \/>/, 'the EnrollKey value is still written');
});

test('the legacy-file marker is reset and decided only in the execute sequence', () => {
  const exec = block(WXS, '<InstallExecuteSequence>', '</InstallExecuteSequence>');
  const ui = block(WXS, '<InstallUISequence>', '</InstallUISequence>');
  assert.match(WXS, /<CustomAction Id="ResetPortalDefaultedForLegacyFile"\s+Property="PORTALDEFAULTEDFORLEGACYFILE" Value="0" \/>/);
  assert.match(exec, /<Custom Action="ResetPortalDefaultedForLegacyFile" After="AppSearch" \/>/, 'reset unconditionally, right after the search');
  assert.match(exec, /<Custom Action="MarkPortalDefaultedForLegacyFile" After="ResetPortalDefaultedForLegacyFile"/, 'then decided from that clean 0');
  assert.match(exec, /<Custom Action="PreserveEnrollKey32" After="MarkPortalDefaultedForLegacyFile"/, 'the preserve chain still follows');
  assert.doesNotMatch(ui, /PortalDefaultedForLegacyFile/, 'the UI sequence never touches the marker');
  assert.match(ui, /<Custom Action="PreserveEnrollKey32" After="AppSearch"/, 'the UI preserve chain starts at the search');
});

test('the service restricts the key before loading configuration, and warns when it cannot', () => {
  const applyAt = WORKER.indexOf('AgentRegistryAcl.Apply()');
  const loadAt = WORKER.indexOf('_cfg = Config.Load();');
  assert.ok(applyAt > 0 && loadAt > applyAt, 'the ACL step runs before Config.Load');
  assert.match(WORKER, /if \(AgentRegistryAcl\.NeedsAttention\(registryAcl\)\)\s*Log\.Warn\(/, 'a failed or unverified result is logged as a warning');
  assert.match(ACL, /r\.Inheritance != InheritanceFlags\.ContainerInherit \|\| r\.Propagation != PropagationFlags\.None/,
    'both rules must be ContainerInherit with no propagation flags');
  assert.match(ACL, /security\.SetAccessRuleProtection\(isProtected: true, preserveInheritance: false\);/, 'inheritance from HKLM\\SOFTWARE is cut');
  assert.doesNotMatch(ACL, /GetValue\(|SetValue\(|DeleteValue\(/, 'the ACL step never reads, writes or deletes a value (the EnrollKey stays)');
});

test('the enrollment key is remembered in the machine-only state file and restored over a placeholder, never logged', () => {
  const GUARD = read('agent/EightWestAgent/EnrollKeyGuard.cs');
  const STATE = read('agent/EightWestAgent/AgentState.cs');
  assert.match(STATE, /public string LastGoodEnrollKey \{ get; set; \} = "";/, 'the last-good key lives in state.json');
  const loadAt = WORKER.indexOf('_state = AgentState.Load();');
  const guardAt = WORKER.indexOf('EnrollKeyGuard.Apply(_state)');
  assert.ok(loadAt > 0 && guardAt > loadAt, 'the guard runs after the state file is loaded');
  assert.match(WORKER, /if \(enrollKeyGuard == "restored"\)\s*\{[\s\S]{0,400}_cfg = Config\.Load\(\);/, 'a restored key is picked up for this run');
  assert.match(GUARD, /public const string Placeholder = "8WESTIT-ENROLLKEY-PLACEHOLDER-0000000000000000000000000000000000";/,
    'the placeholder matches Product.wxs EnrollDefault');
  assert.match(read('agent/installer/Product.wxs'), /EnrollDefault = "8WESTIT-ENROLLKEY-PLACEHOLDER-0000000000000000000000000000000000"/);
  assert.match(GUARD, /if \(IsMissingOrPlaceholder\(registryValue\) && IsRealKey\(lastGood\)\) return Action\.RestoreRegistry;/,
    'only a real remembered key is ever written back');
  assert.doesNotMatch(GUARD, /\bLog\.|RuntimeDiagnostics\.Phase\(/, 'the guard itself logs nothing: it returns a key-free summary');
  assert.doesNotMatch(WORKER, /(Log\.\w+|RuntimeDiagnostics\.Phase)\([^;]*(LastGoodEnrollKey|_cfg\.EnrollKey)/, 'Worker.cs never logs the key or puts it in diagnostics');
});

