const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const base = process.env.SHARING_BROWSER_URL || 'http://127.0.0.1:8017';

(async () => {
    const browser = await chromium.launch({ args: ['--no-sandbox'] });
    try {
        const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
        await context.addInitScript(() => {
            window.__clipboardOK = false;
            window.__nativeOutcome = 'cancel';
            Object.defineProperty(navigator, 'clipboard', { configurable: true, value: {
                writeText: async () => { if (!window.__clipboardOK) throw new Error('denied'); },
            }});
            document.execCommand = () => false;
            navigator.share = async () => {
                if (window.__nativeOutcome === 'cancel') throw new DOMException('Cancelled', 'AbortError');
            };
            document.addEventListener('click', event => {
                if (event.target.closest('[data-share-whatsapp], [data-share-facebook], [data-share-pinterest], [data-share-email]')) event.preventDefault();
            }, true);
        });
        const page = await context.newPage();
        const events = [];
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/analytics/actions', async route => {
            events.push(route.request().postDataJSON());
            await route.fulfill({ status: 204 });
        });
        await page.goto(`${base}/en/recipes/brown-butter-miso-noodles`, { waitUntil: 'networkidle' });
        const root = page.locator('[data-recipe-share]');
        // Test the real handler without collecting analytics or changing application feature flags.
        await root.evaluate(node => { node.dataset.analyticsToken = 'browser-test-token'; });
        await page.locator('[data-share-toggle]').click();
        await page.waitForTimeout(80);
        assert.equal(events.filter(e => e.action === 'opened').length, 1);
        await page.locator('[data-share-copy]').click();
        await page.waitForTimeout(80);
        assert.equal(events.filter(e => e.action === 'copy').length, 0, 'failed clipboard and fallback must not emit');
        await page.evaluate(() => { window.__clipboardOK = true; });
        await page.locator('[data-share-copy]').dblclick();
        await page.waitForTimeout(80);
        const copies = events.filter(e => e.action === 'copy');
        assert.ok(copies.length >= 1);
        assert.equal(new Set(copies.map(e => e.interaction)).size, 1, 'double click shares one interaction');
        await page.locator('[data-share-whatsapp]').click();
        await page.waitForTimeout(80);
        assert.equal(events.filter(e => e.action === 'intent' && e.method === 'whatsapp').length, 1);
        await page.locator('[data-share-native]').click();
        await page.waitForTimeout(80);
        assert.equal(events.filter(e => e.action === 'native_cancelled').length, 1);
        assert.equal(events.filter(e => e.action === 'native_resolved').length, 0);
        await page.evaluate(() => { window.__nativeOutcome = 'resolved'; });
        await page.locator('[data-share-native]').click();
        await page.waitForTimeout(80);
        assert.equal(events.filter(e => e.action === 'native_resolved').length, 1);
        for (const event of events) assert.deepEqual(Object.keys(event).sort(), ['action', 'interaction', 'method', 'token']);
        await page.evaluate(() => { Object.defineProperty(crypto, 'randomUUID', { configurable: true, value: undefined }); });
        await page.waitForTimeout(1050);
        await page.locator('[data-share-copy]').click();
        assert.deepEqual(errors, []);
        console.log(JSON.stringify({ clipboardFailureExcluded: true, doubleClickDeduplicated: true, externalIntentOnly: true, nativeCancelSeparated: true, nativeResolved: true, boundedPayload: true, missingUuidSafe: true, pageErrors: errors }));
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
