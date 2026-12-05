/** Chromium contracts for the real PHP forms and Network asset. All HTTP responses are local fixtures. */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

function renderFixture(mode) {
    const fixture = spawnSync(process.env.MP_PHP_BINARY || 'php', [
        path.join(__dirname, 'lan_install_page_render_test.php'), mode,
    ], { encoding: 'utf8' });
    assert.equal(fixture.status, 0, fixture.stderr?.includes('not implemented') ? 'not implemented' : 'PHP render fixture failed');
    return fixture.stdout;
}

async function saveScreens(browser, directory) {
    const screens = JSON.parse(renderFixture('--screenshot-fixture'));
    const css = fs.readFileSync(path.join(__dirname, '../public/assets/css/app.css'), 'utf8');
    fs.mkdirSync(directory, { recursive: true });
    for (const state of ['review', 'progress']) {
        const page = await browser.newPage({ viewport: { width: 1100, height: 760 } });
        await page.route('https://fixture.invalid/**', route => {
            const url = new URL(route.request().url());
            if (url.pathname === '/assets/css/app.css') return route.fulfill({ contentType: 'text/css', body: css });
            if (url.pathname === '/network.php') return route.fulfill({ contentType: 'text/html', body: screens[state] });
            return route.abort();
        });
        await page.goto('https://fixture.invalid/network.php');
        await page.getByRole('heading', { name: state === 'review' ? 'Review install over the network' : 'Install progress' }).waitFor();
        assert.ok(await page.evaluate(() => document.styleSheets[0].cssRules.length > 0), 'the real app stylesheet loaded');
        await page.screenshot({ path: path.join(directory, state + '.png'), fullPage: true });
        await page.close();
    }
}

async function run() {
    const fixture = renderFixture('--browser-fixture');
    const script = fs.readFileSync(path.join(__dirname, '../public/assets/js/lan-install.js'), 'utf8');
    const browser = await chromium.launch({ headless: true, args: ['--no-sandbox'],
        executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || undefined });
    try {
        for (const scenario of ['finished', 'HTTP error', 'invalid JSON', 'missing target']) {
            const page = await browser.newPage();
            const polls = [];
            const origin = 'https://fixture.invalid';
            const text = 'Office <b>reported</b> this result.';
            const active = page.locator('[data-li-status="91"]');
            await page.clock.install({ time: new Date('2026-01-01T00:00:00Z') });
            await page.clock.pauseAt(new Date('2026-01-01T00:01:00Z'));
            let version = '';
            await page.route('**/*', async route => {
                const url = new URL(route.request().url());
                if (url.origin !== origin) return route.abort();
                if (url.pathname === '/assets/js/lan-install.js') {
                    version = url.searchParams.get('v');
                    return route.fulfill({ contentType: 'application/javascript', body: script });
                }
                if (url.pathname !== '/network.php') return route.abort();
                if (!url.searchParams.has('li_status')) return route.fulfill({ contentType: 'text/html', body: fixture });
                polls.push([route.request().method(), url.searchParams.get('li_status')]);
                if (scenario === 'HTTP error') return route.fulfill({ status: 404, json: {} });
                if (scenario === 'invalid JSON') return route.fulfill({ contentType: 'application/json', body: '{' });
                if (scenario === 'missing target') return route.fulfill({ json: { done: false, targets: [] } });
                const done = polls.length === 2;
                return route.fulfill({ json: { done, targets: [{ ip: '192.0.2.31', label: done ? 'Finished' : 'Copying',
                    cls: done ? 'tag tag-done' : 'tag tag-running', text: done ? 'Finished copying.' : text }] } });
            });
            await page.goto(origin + '/network.php');
            assert.ok(version, 'the actual renderer loads the versioned script');
            const pick = page.locator('#first');
            const all = pick.getByRole('checkbox', { name: /select all/i }).or(pick.getByRole('button', { name: /select all/i }));
            await all.click();
            const selected = group => page.locator('#pick-' + group).evaluate(form => new FormData(form).getAll('node_ids[]'));
            assert.deepEqual(await selected('first'), ['31', '32']);
            assert.deepEqual(await selected('second'), [], 'select all stays on one network');
            await page.locator('#draft').fill('still typing');
            await page.clock.runFor(4999);
            assert.deepEqual(polls, []);
            async function tick(ms) {
                const [response] = await Promise.all([page.waitForResponse(r => r.url().includes('li_status=')), page.clock.runFor(ms)]);
                await response.finished();
            }
            await tick(1);
            if (scenario === 'finished') {
                await active.getByText(text, { exact: true }).waitFor();
                assert.equal(await active.locator('b').count(), 0, 'the explanation is literal text');
                await active.locator('.tag-running').filter({ hasText: 'Copying' }).waitFor();
                await tick(5000);
                await active.locator('.tag-done').filter({ hasText: 'Finished' }).waitFor();
            }
            await page.clock.runFor(20000);
            assert.deepEqual(polls, Array.from({ length: scenario === 'finished' ? 2 : 1 }, () => ['GET', '91']),
                'only unfinished panels poll and completion or error stops the timer');
            assert.equal(await page.locator('#draft').inputValue(), 'still typing');
            await page.close();
        }
        if (process.argv[2]) await saveScreens(browser, process.argv[2]);
        console.log('PASS Network selection, five-second refresh, completion and error handling');
    } finally { await browser.close(); }
}
run().catch(error => { console.error(error.message); process.exitCode = 1; });
