const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const base = process.env.SHARING_BROWSER_URL || 'http://127.0.0.1:8018';
const token = 'a'.repeat(64);

(async () => {
    const browser = await chromium.launch({ args: ['--no-sandbox'] });
    try {
        const context = await browser.newContext();
        await context.addInitScript(() => { window.print = () => { window.__printed = true; }; });
        const page = await context.newPage();
        let authHeader;
        let refererHeader;
        await page.route('**/share/week/content', async route => {
            authHeader = route.request().headers().authorization;
            refererHeader = route.request().headers().referer || '';
            await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({
                locale: 'el', page_title: 'Κοινοποιημένο πρόγραμμα γευμάτων', heading: 'Μια εβδομάδα γευμάτων',
                copy_warning: 'Η ανάκληση δεν διαγράφει αποθηκευμένα αντίγραφα.',
                expiry_message: 'Ο σύνδεσμος λήγει στις {date}.', print_label: 'Εκτύπωση εβδομάδας',
                meal_labels: { dinner: 'Βραδινό' }, servings_label: 'μερίδες', expires_at: '15 Νοεμβρίου 2026',
                snapshot: { days: { '2026-11-09': [
                    { meal: 'dinner', name: 'Δημόσια σούπα', url: 'https://example.test/el/recipes/soup', servings: 2 },
                    { meal: 'dinner', name: 'Ιδιωτικό γεύμα' },
                ] } },
            }) });
        });
        await page.goto(`${base}/share/week?locale=el#${token}`, { waitUntil: 'networkidle' });
        await page.getByRole('link', { name: 'Δημόσια σούπα' }).waitFor();
        assert.equal(authHeader, `Bearer ${token}`);
        assert.equal(refererHeader.includes(token), false);
        assert.equal(new URL(page.url()).hash, '');
        assert.equal(await page.locator('html').getAttribute('lang'), 'el');
        assert.equal(await page.title(), 'Κοινοποιημένο πρόγραμμα γευμάτων');
        assert.match(await page.locator('[role=status]').textContent(), /λήγει/);
        assert.match(await page.locator('[role=status]').textContent(), /ανάκληση/);
        assert.equal(await page.getByText('Ιδιωτικό γεύμα').count(), 1);
        await page.getByRole('button', { name: 'Εκτύπωση εβδομάδας' }).click();
        assert.equal(await page.evaluate(() => window.__printed), true);

        await page.unroute('**/share/week/content');
        await page.route('**/share/week/content', route => route.fulfill({ status: 404, body: '' }));
        await page.goto(`${base}/share/week?locale=el#${token}`, { waitUntil: 'networkidle' });
        await page.getByText('Η κοινοποιημένη εβδομάδα έληξε, ανακλήθηκε ή δεν είναι διαθέσιμη.').waitFor();
        console.log(JSON.stringify({ fragmentRemoved: true, tokenHeaderOnly: true, greekSnapshot: true, print: true, unavailableState: true }));
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
