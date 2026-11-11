// Uses transactionally exported real HTML/content and the production bundle; no analytics is persisted.
const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const fixtures = process.env.COOKING_BROWSER_FIXTURES_DIR || '/tmp/magirevo-analytics-cooking-fixtures';
const root = path.resolve(__dirname, '../..');

(async () => {
    const browser = await chromium.launch({ args: ['--no-sandbox'] });
    try {
        for (const locale of ['en', 'el']) {
            const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
            const page = await context.newPage();
            const errors = [];
            const events = [];
            let startPending = false;
            page.on('pageerror', error => errors.push(error.message));
            const fixture = JSON.parse(fs.readFileSync(path.join(fixtures, locale + '.json')));
            const data = fixture.data;
            const componentPath = 'f4bc815d-018c-4119-aa89-2c9a97a608cf';
            const child = structuredClone(data);
            child.recipe_id += 10000;
            child.revision_id += 10000;
            child.content.steps = [child.content.steps[0]];
            child.content.steps[0].step_group_index = null;
            child.content.step_groups = [];
            child.content.translations = { en: { title: 'Component recipe' }, el: { title: 'Συνταγή συστατικού' } };
            child.components = [];
            child.contexts = {};
            child.state = null;
            data.contexts = { [componentPath]: child };
            data.components = [{ path: componentPath, revision_id: child.revision_id, title: child.content.translations[locale].title, amount: '1', quantity: '1', ingredients: [] }];
            await page.route('**/*', async route => {
                const url = new URL(route.request().url());
                if (url.pathname.endsWith('/analytics/cooking')) {
                    const event = route.request().postDataJSON();
                    assert.equal(startPending, false, 'lifecycle requests must be serialized');
                    events.push(event);
                    if (event.action === 'started' || event.action === 'resumed') {
                        startPending = true;
                        await new Promise(resolve => setTimeout(resolve, 120));
                        startPending = false;
                    }
                    return route.fulfill({ status: 204 });
                }
                if (url.pathname.includes('/cooking-content')) return route.fulfill({ json: { data: { ...data, server_time_ms: Date.now() } } });
                if (url.pathname.startsWith('/build/')) {
                    const file = path.join(root, 'public', url.pathname);
                    return route.fulfill({ path: file, contentType: file.endsWith('.css') ? 'text/css' : 'text/javascript' });
                }
                if (url.pathname.includes('/livewire') && url.pathname.endsWith('.js')) return route.fulfill({ path: path.join(root, 'vendor/livewire/livewire/dist/livewire.min.js'), contentType: 'text/javascript' });
                if (url.pathname === '/' + locale + '/fixture') return route.fulfill({ path: path.join(fixtures, locale + '.html'), contentType: 'text/html' });
                return route.fulfill({ status: 204 });
            });
            await page.goto('http://localhost/' + locale + '/fixture');
            await page.locator('[data-cooking-overlay]').evaluate(node => { node.dataset.analyticsToken = 'browser-test-token'; });
            await page.locator('[data-cooking-start]').click();
            await page.locator('[data-cooking-current-step]').waitFor();
            await page.locator('[data-component-scratch]').evaluate(node => { node.open = true; });
            await page.locator('[data-open-context]').click();
            await page.waitForFunction(() => document.querySelector('[data-cooking-context-back]')?.hidden === false);
            await page.locator('[data-step-done]').click();
            await page.waitForFunction(() => document.querySelector('[data-step-done]')?.getAttribute('aria-pressed') === 'true');
            await page.locator('[data-cooking-close]').click();
            await page.waitForTimeout(250);
            assert.deepEqual(events.map(event => event.action), ['started', 'abandoned'], 'child completion must not complete the root or hide an unfinished root exit');
            assert.equal(events[0].interaction, events[1].interaction);

            // Reopen in the completed child context: root progress still controls resume/completion.
            await page.locator('[data-cooking-start]').click();
            await page.locator('[data-cooking-current-step]').waitFor();
            await page.locator('[data-cooking-context-back]').click();
            await page.waitForFunction(() => document.querySelector('[data-cooking-context-back]')?.hidden === true);
            for (let index = 0; index < data.content.steps.length; index++) {
                const controls = page.locator('[data-cooking-current-step] [data-step-done]');
                if (await controls.getAttribute('aria-pressed') !== 'true') await controls.click();
                if (index < data.content.steps.length - 1) await page.locator('[data-cooking-next]').click();
            }
            await page.locator('[data-cooking-close]').click();
            await page.waitForTimeout(300);
            const second = events.slice(2);
            assert.deepEqual(second.map(event => event.action), ['started', 'progress', 'completed']);
            assert.equal(new Set(second.map(event => event.interaction)).size, 1);
            for (const event of events) assert.deepEqual(Object.keys(event).sort(), ['action', 'interaction', 'session', 'token']);
            assert.deepEqual(errors, []);
            console.log(locale + ': root milestones, nested component exclusion, unfinished-root exit, serialized requests, bounded payload passed');
            await context.close();
        }
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
