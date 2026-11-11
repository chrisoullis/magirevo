const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const base = process.env.SHARING_BROWSER_URL || 'http://127.0.0.1:8017';

(async () => {
    const browser = await chromium.launch({ args: ['--no-sandbox'] });
    try {
        const context = await browser.newContext({ permissions: ['clipboard-read', 'clipboard-write'], viewport: { width: 390, height: 844 } });
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.goto(`${base}/en/recipes/brown-butter-miso-noodles`, { waitUntil: 'networkidle' });
        const toggle = page.getByRole('button', { name: 'Share Recipe', exact: true });
        await toggle.click();
        const menu = page.locator('[data-share-menu]');
        await menu.waitFor({ state: 'visible' });
        assert.equal(await menu.evaluate(element => getComputedStyle(element).position), 'fixed');
        for (const label of ['WhatsApp', 'Facebook', 'Pinterest', 'Email', 'Copy link']) {
            await assert.doesNotReject(() => menu.getByRole(label === 'Copy link' ? 'button' : 'link', { name: label }).waitFor({ state: 'visible' }));
        }
        await menu.getByRole('button', { name: 'Copy link' }).click();
        assert.match(await page.evaluate(() => navigator.clipboard.readText()), /\/en\/recipes\/brown-butter-miso-noodles$/);
        await page.keyboard.press('Escape');
        assert.equal(await menu.isHidden(), true);
        assert.equal(await toggle.evaluate(element => element === document.activeElement), true);
        await page.goto(`${base}/el/recipes/brown-butter-miso-noodles-el`, { waitUntil: 'networkidle' });
        await page.getByRole('button', { name: 'Κοινοποίηση συνταγής', exact: true }).click();
        await page.locator('[data-share-menu]').waitFor({ state: 'visible' });
        await page.getByRole('button', { name: 'Αντιγραφή συνδέσμου', exact: true }).waitFor({ state: 'visible' });
        assert.deepEqual(errors, []);
        console.log(JSON.stringify({ publicShareMenu: true, greekMenu: true, mobileBottomSheet: true, links: 5, clipboard: true, escapeFocusRestore: true, pageErrors: errors }));
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
