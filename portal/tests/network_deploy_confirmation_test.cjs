/**
 * Real Chromium regression for the PHP-rendered LAN deployment confirmation.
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

(async () => {
    const browser = await chromium.launch({
        headless: true, args: ['--no-sandbox'],
        executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined,
    });
    try {
        const page = await browser.newPage();
        await page.route('**/*', route => route.abort());
        let checks = 0;
        for (const fixture of fixtures) {
            if (vulnerable && fixture.name !== 'js-expression') continue;
            for (const target of ['target_all', 'target_node']) {
                for (const accept of [false, true]) {
                    const errors = [];
                    const onError = error => errors.push(error.message);
                    page.on('pageerror', onError);
                    await page.setContent('<!doctype html><meta charset="utf-8">' + fixture.html);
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
                    const result = await page.evaluate(() => ({
                        executed: window.__hostnameExecuted,
                        messages: window.__confirmMessages,
                        submissions: window.__submissions,
                        forms: document.forms.length,
                        injected: document.querySelectorAll('img, script').length,
                        method: document.forms[0].method,
                        action: document.forms[0].getAttribute('action'),
                    }));
                    const label = `${fixture.name}/${target}/${accept ? 'confirm' : 'cancel'}`;
                    if (vulnerable) {
                        assert.equal(result.executed, true, `${label}: negative control must execute`);
                        assert.deepEqual(result.messages, [prefix + 'true.']);
                    } else {
                        assert.equal(result.executed, false, `${label}: hostname executed`);
                        assert.deepEqual(errors, [], `${label}: handler error`);
                        assert.deepEqual(result.messages, [prefix + fixture.sender + '.'], `${label}: literal message`);
                        assert.equal(result.injected, 0, `${label}: injected element`);
                    }
                    assert.equal(result.forms, 1, label);
                    assert.equal(result.method, 'post', label);
                    assert.equal(result.action, null, label);
                    assert.deepEqual(result.submissions, [{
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
        assert.equal(checks, vulnerable ? 4 : 44);
        console.log(`PASS ${checks} ${vulnerable ? 'original-source negative-control' : 'fixed-source browser'} cases; Chromium ${browser.version()}`);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
