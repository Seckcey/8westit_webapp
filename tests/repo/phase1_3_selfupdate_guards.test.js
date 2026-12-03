'use strict';
/**
 * Phase 1.3 — self-update guard wiring (static source guard).
 *
 * The BEHAVIOURAL proof of these guards is the .NET assertion harness
 * (agent/EightWestAgent.Tests), built and run by the "Windows agent build + assertion harness"
 * CI job. This guard runs in the Node repo-suite (pure file reads, no .NET) and locks the two
 * things a source edit could quietly break: that the anti-brick predicates stay pure/fail-closed,
 * and that Updater routes its version + url decisions THROUGH them (never re-inlines a weaker
 * check), and that the harness actually exercises them.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

function readN(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n'); }

const GUARDS = readN('agent/EightWestAgent/UpdateGuards.cs');
const UPDATER = readN('agent/EightWestAgent/Updater.cs');
const TESTS = readN('agent/EightWestAgent.Tests/Program.cs');

test('UpdateGuards defines the two pure anti-brick predicates', () => {
  assert.match(GUARDS, /public static bool IsVersionUpgrade\(string current, string target\)/,
    'IsVersionUpgrade(current, target) must exist');
  assert.match(GUARDS, /public static bool IsAllowedUpdateUrl\(string url, string portalUrl\)/,
    'IsAllowedUpdateUrl(url, portalUrl) must exist');
});

test('the version guard is increase-only and fails closed', () => {
  const fn = GUARDS.slice(GUARDS.indexOf('IsVersionUpgrade'), GUARDS.indexOf('IsAllowedUpdateUrl'));
  assert.match(fn, /Version\.TryParse/, 'must parse versions (never string-compare)');
  assert.match(fn, /return t > c;/, 'must require the target strictly greater (no downgrade / no reinstall)');
  // both parse-failure paths return false BEFORE the comparison → fail closed on ambiguity.
  assert.ok((fn.match(/return false;/g) || []).length >= 2, 'unparseable input on either side must return false');
});

test('the url guard requires https on the pinned host and fails closed', () => {
  const fn = GUARDS.slice(GUARDS.indexOf('IsAllowedUpdateUrl'));
  assert.match(fn, /UriKind\.Absolute/, 'must require an absolute url (rejects relative/malformed)');
  assert.match(fn, /"https"/, 'must require the https scheme');
  assert.match(fn, /u\.Host, p\.Host/, 'must compare the url host against the portal host');
  assert.match(fn, /IsNullOrEmpty\(url\)\s*\|\|\s*(?:string\.)?IsNullOrEmpty\(portalUrl\)/, 'empty url or portal url must fail closed');
});

test('Updater routes both decisions through the pure guards (no re-inlined weaker check)', () => {
  assert.match(UPDATER, /UpdateGuards\.IsVersionUpgrade\(Worker\.Version, target\)/,
    'the version-increase gate must call UpdateGuards.IsVersionUpgrade');
  assert.match(UPDATER, /UpdateGuards\.IsAllowedUpdateUrl\(url, cfg\.PortalUrl\)/,
    'the url gate must call UpdateGuards.IsAllowedUpdateUrl');
  // The old inline checks must be gone (so a future edit can't weaken a copy the tests don't cover).
  assert.ok(!/if \(t <= c\)/.test(UPDATER), 'the inline version compare must be replaced by the guard');
  assert.ok(!/rejecting non-pinned host/.test(UPDATER), 'the inline host-pin check must be replaced by the guard');
  // SHA-256 verify + the launched/verify backoff records stay in the download path (unchanged).
  assert.match(UPDATER, /state\.RecordVerifyFailure\(\)/, 'all targets share the preparation failure backoff');
  assert.match(UPDATER, /state\.RecordUpdateAttempt\(offer\.Target, directory\)/, 'launched-attempt backoff must remain');
});

test('the assertion harness exercises the guards and the backoff reads', () => {
  assert.match(TESTS, /UpdateGuards\.IsVersionUpgrade/, 'harness must test the version guard');
  assert.match(TESTS, /UpdateGuards\.IsAllowedUpdateUrl/, 'harness must test the url guard');
  assert.match(TESTS, /ShouldSkipUpdateForBackoff/, 'harness must test the launched-attempt backoff');
  assert.match(TESTS, /ShouldSkipUpdateForVerifyBackoff/, 'harness must test the escalating verify backoff');
  assert.match(TESTS, /AlreadySelfHealedFor/, 'harness must test the self-heal at-most-once marker');
});
