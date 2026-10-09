# 1.26.13: LAN deployment confirmation output encoding

## Scope and behavior

This change fixes one hostname-in-JavaScript sink in `portal/public/network.php`,
tracked by duplicate Milepost audit IDs **M03-01, M08-01 and M09-04** within G08.
It does not close all of G08: Safeharbor S02-01/S02-04 remain outside this work.
The shared audit ledger and other owners' remediation documents are unchanged.

At base `d83c9403d27a80f732c786045f4f9039b5f2998f`, the LAN deployment form
interpolated `e($sender['hostname'])` into a quoted JavaScript string in its
`onsubmit` attribute. HTML entities are decoded before that handler is parsed
as JavaScript. An apostrophe can therefore break the string, and a hostname
containing a JavaScript expression can execute when the form is submitted.

The hostname now lives in an HTML-escaped `data-sender-hostname` attribute.
The static handler reads `this.dataset.senderHostname` and concatenates its
value into the existing confirmation message as text. This preserves the
hostname fallback, confirmation wording, and Confirm/Cancel behavior for both
Deploy to all and the associated per-node Deploy button.

Only those form attributes change in production code. Admin/tenant/CSRF checks,
feature flags, deployment actions, credential selection, targets and server-side
queue handling are unchanged. There is no additional permission or confirmation.

## Focused validation

The CLI-only PHP fixture extracts the actual production form, associated node
button and `e()` encoder from source. It renders synthetic values without
bootstrapping the application or loading its configuration/database. Chromium
parses that HTML and clicks the real buttons. The harness observes cancellation
after the real handler runs, captures submitter-aware FormData, then prevents
navigation. Browser requests are aborted; the containers also have no network.

Successful run: **2026-10-09 08:01:52–08:01:59 UTC** on verified `ssh coastline`,
Chromium **154.0.8037.92**:

- PHP syntax check passed for `portal/public/network.php`.
- Four original-source negative-control cases reproduced execution of the
  harmless `window.__hostnameExecuted = true` expression, using both submitters
  and both confirmation responses. This proves the test reaches the original sink.
- All 44 fixed-source cases passed: 11 hostnames × two submitters × Confirm/Cancel.
  Cases cover ordinary text, apostrophes, double quotes, backslashes, literal HTML
  entities, Unicode/line separators, newlines, a JavaScript expression, an HTML
  breakout string, and the empty/`0` fallback cases.
- Assertions verify exact literal confirmation text, no hostname execution,
  no injected elements or handler errors, cancellation, POST/current-page action,
  CSRF/client/network/deployment/credential/interactive fields and the clicked target.

The initial attempt stopped before browser assertions because Playwright's bundled
browser was absent. The successful run selected the image's existing system
Chromium; no browser download, dependency change or image build was needed.

The existing `/tmp/8west-coastline-heavy-tests.lock` was acquired nonblockingly;
inode 917510 was preserved. Available memory was 4,153,960 KiB. Sequential,
task-named `--rm` containers used one CPU each, PHP 256 MiB and browser 768 MiB
limits, read-only source mounts, no database, no published ports and no network.
Post-run inspection found no task containers remaining. Inert files/logs remain
at `/tmp/mp-output-encoding-01a11fab`; the original and successful logs are retained.

Reproduce in an isolated test environment with PHP, Playwright and Chromium:

```sh
php -l portal/public/network.php
php portal/tests/network_deploy_confirmation_fixture.php > /tmp/fixed-forms.json
node portal/tests/network_deploy_confirmation_test.cjs /tmp/fixed-forms.json
git show d83c9403d27a80f732c786045f4f9039b5f2998f:portal/public/network.php > /tmp/network-original.php
php portal/tests/network_deploy_confirmation_fixture.php /tmp/network-original.php > /tmp/original-forms.json
node portal/tests/network_deploy_confirmation_test.cjs /tmp/original-forms.json --expect-vulnerable
```

`PLAYWRIGHT_MODULE` can point at an existing Playwright installation and
`PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH` at an existing system Chromium. Keep
`portal/tests` off the web host. No shared CI workflow change is included.

Tested production file SHA-256:
`c7aa61e2f4e1fa4b4fca6563a483b22f8d483176734e7e365560f48759118bf3`.
The handoff's raw receipt also hashes both tests and the unchanged encoder source.

## Delivery and limits

This is source validation, pending coordinator review/integration and the agreed
release executor's deployment checks. No production request, flag inspection,
exploit probe, signing, installation or customer acceptance test was performed.
The audit describes feature-conditional reachability; current production
reachability and customer impact remain unverified. The fixture does not exercise
authentication, tenancy, database queries or actual job dispatch. Those paths
are unchanged, not newly certified by this browser regression.

The coordinator owns normal documentation/PR integration and release sequencing.
Retain the one-fix/three-original-ID mapping when recording later merge/deployment
evidence; do not report this as three independent fixes or whole-package closure.
