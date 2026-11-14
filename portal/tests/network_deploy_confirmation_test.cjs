/**
 * Real Chromium regression for the PHP-rendered LAN deployment confirmation.
 * The question is asked by the shared in-page dialog (portal/public/assets/js/confirm.js, loaded here
 * from the repository); the sender's hostname must reach it as literal text only.
 * php portal/tests/network_deploy_confirmation_fixture.php > /tmp/forms.json
 * node portal/tests/network_deploy_confirmation_test.cjs /tmp/forms.json
 * Requires Playwright with Chromium; PLAYWRIGHT_MODULE may select an existing
 * installation. --expect-vulnerable checks an original-source negative control.
 * No app server, database, credentials, navigation or deployment is used.
 */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const fixtures = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
const vulnerable = process.argv.includes('--expect-vulnerable');
const prefix = 'Push-install the Milepost agent on the target machine(s)? They enroll under this client. Runs from ';
const title = 'Push-install the Milepost agent on the chosen computers?';
const bodyPrefix = 'They enroll under this client. Runs from ';
const confirmJs = fs.readFileSync(require('node:path').join(__dirname, '..', 'public', 'assets', 'js', 'confirm.js'), 'utf8');

(async () => {
    const browser = await chromium.launch({
        headless: true, args: ['--no-sandbox'],
        executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined,
    });
    try {
        // One page per mode: setContent keeps the page's window, so a prototype changed for one mode would
        // otherwise leak into the next. Only the no-requestSubmit page ever loses requestSubmit.
        const pages = { dialog: await browser.newPage(), 'no-requestSubmit': await browser.newPage() };
        pages.old = pages.dialog;
        for (const p of [pages.dialog, pages['no-requestSubmit']]) await p.route('**/*', route => route.abort());
        let checks = 0;
        for (const fixture of fixtures) {
            if (vulnerable && fixture.name !== 'js-expression') continue;
            // 'dialog': the in-page dialog asks. 'no-requestSubmit': a browser with <dialog> but without
            // form.requestSubmit() (Safari 15.4 to 15.6) is asked in its own box inside the submit event, so
            // the pressed button (target_node, one computer) is still the one sent: never the whole /24.
            for (const mode of vulnerable ? ['old'] : ['dialog', 'no-requestSubmit'])
            for (const target of ['target_all', 'target_node']) {
                for (const accept of [false, true]) {
                    const page = pages[mode];
                    const errors = [];
                    const onError = error => errors.push(error.message);
                    page.on('pageerror', onError);
                    await page.setContent('<!doctype html><meta charset="utf-8">' + fixture.html);
                    if (mode === 'no-requestSubmit') await page.evaluate(() => { HTMLFormElement.prototype.requestSubmit = undefined; });
                    assert.equal(await page.evaluate(() => typeof HTMLFormElement.prototype.requestSubmit), mode === 'no-requestSubmit' ? 'undefined' : 'function', `${mode}: requestSubmit as intended`);
                    if (!vulnerable) await page.evaluate(confirmJs);   // no <script> element, so the injection count stays exact
                    await page.evaluate(accept => {
                        window.__hostnameExecuted = false;
                        window.__confirmMessages = [];
                        window.__submissions = [];
                        window.confirm = message => {
                            window.__confirmMessages.push(message);
                            return accept;
                        };
                        // Observe the real inline handler's cancellation before preventing
                        // navigation ourselves. FormData includes the real clicked submitter.
                        document.addEventListener('submit', event => {
                            window.__submissions.push({
                                canceled: event.defaultPrevented,
                                fields: Object.fromEntries(new FormData(event.target, event.submitter)),
                            });
                            event.preventDefault();
                        });
                    }, accept);
                    await page.locator('select[name="cred_id"]').selectOption('23');
                    await page.locator(`button[name="${target}"]`).click();
                    let shown = null;
                    if (mode === 'dialog') {
                        const dialog = page.locator('#mp-confirm');
                        assert.equal(await dialog.evaluate(d => d.open), true, `${fixture.name}/${target}: the in-page dialog asks`);
                        shown = await dialog.evaluate(d => ({
                            title: d.querySelector('h2').textContent,
                            body: d.querySelector('.mp-confirm-body').textContent,
                            ok: d.querySelector('.mp-confirm-actions button:last-child').textContent,
                        }));
                        await dialog.locator('button', { hasText: accept ? 'Push-install' : 'Cancel' }).click();
                    }
                    const result = await page.evaluate(() => ({
                        executed: window.__hostnameExecuted,
                        messages: window.__confirmMessages,
                        submissions: window.__submissions,
                        forms: document.forms.length,
                        injected: document.querySelectorAll('img, script').length,
                        method: document.forms[0].method,
                        action: document.forms[0].getAttribute('action'),
                        dialogBuilt: Boolean(document.getElementById('mp-confirm')),
                    }));
                    const label = `${fixture.name}/${mode}/${target}/${accept ? 'confirm' : 'cancel'}`;
                    if (vulnerable) {
                        assert.equal(result.executed, true, `${label}: negative control must execute`);
                        assert.deepEqual(result.messages, [prefix + 'true.']);
                    } else if (mode === 'dialog') {
                        assert.equal(result.executed, false, `${label}: hostname executed`);
                        assert.deepEqual(errors, [], `${label}: handler error`);
                        assert.deepEqual(result.messages, [], `${label}: the browser's own box is not used`);
                        assert.deepEqual(shown, { title, body: bodyPrefix + fixture.sender + '.', ok: 'Push-install' }, `${label}: literal message`);
                        assert.equal(result.injected, 0, `${label}: injected element`);
                    } else {
                        assert.equal(result.executed, false, `${label}: hostname executed`);
                        assert.deepEqual(errors, [], `${label}: handler error`);
                        assert.equal(result.dialogBuilt, false, `${label}: no in-page dialog without requestSubmit`);
                        assert.deepEqual(result.messages, [title + '\n\n' + bodyPrefix + fixture.sender + '.'], `${label}: the browser's own box asks once, literally`);
                        assert.equal(result.injected, 0, `${label}: injected element`);
                    }
                    assert.equal(result.forms, 1, label);
                    assert.equal(result.method, 'post', label);
                    assert.equal(result.action, null, label);
                    // The dialog holds the submission: a Cancel sends nothing, a yes sends it once, as it was.
                    assert.deepEqual(result.submissions, (!vulnerable && !accept) ? [] : [{
                        canceled: !accept,
                        fields: {
                            csrf: 'synthetic-csrf-&-"-token', action: 'deploy', client_id: '7', s24: '192.0.2',
                            ...(!vulnerable ? {client: '7'} : {}),
                            deployment_id: '17', cred_id: '23', allow_interactive: 'on',
                            [target]: target === 'target_all' ? '1' : '31',
                        },
                    }], `${label}: form/cancellation changed`);
                    page.off('pageerror', onError);
                    checks++;
                }
            }
        }
        assert.equal(checks, vulnerable ? 4 : 88);
        console.log(`PASS ${checks} ${vulnerable ? 'original-source negative-control' : 'fixed-source browser'} cases; Chromium ${browser.version()}`);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
