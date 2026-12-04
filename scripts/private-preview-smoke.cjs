const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const modules = process.env.WGS_NODE_MODULES;
const { chromium } = require(modules ? path.join(modules, 'playwright') : 'playwright');
const base = new URL(process.env.WGS_PREVIEW_SMOKE_URL || 'http://127.0.0.1:8100/preview/');
const passwordFile = process.env.WGS_PREVIEW_SMOKE_PASSWORD_FILE;
const humanUA = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/144.0.0.0 Mobile Safari/537.36';

async function run() {
    assert.equal(base.protocol, 'http:');
    assert.ok(['127.0.0.1', 'localhost'].includes(base.hostname), 'Use a disposable loopback deployment');
    assert.ok(passwordFile, 'Supply the disposable installer output file');
    const password = fs.readFileSync(passwordFile, 'utf8').match(/^Password: (\S+)$/m)[1];
    const launch = { args: ['--no-sandbox'] };
    if (process.env.WGS_CHROMIUM_PATH) launch.executablePath = process.env.WGS_CHROMIUM_PATH;
    const browser = await chromium.launch(launch);
    try {
        const admin = await browser.newContext({ viewport: { width: 390, height: 844 } });
        const page = await admin.newPage();
        await page.goto(new URL('?admin=1', base).href);
        await page.getByLabel('Admin password').fill(password);
        await page.getByRole('button', { name: 'Sign in' }).click();
        await page.getByRole('heading', { name: 'Preview campaigns' }).waitFor();
        const campaigns = page.locator('.campaign');
        const count = await campaigns.count();
        assert.ok(count > 0, 'The fixture must have seeded drafts');
        assert.equal(await page.locator('.campaign .state', { hasText: 'Draft' }).count(), count);
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth === innerWidth));
        const guest = await browser.newContext({
            viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: true, userAgent: humanUA,
        });
        await guest.addInitScript(() => Object.defineProperty(navigator, 'webdriver', { get: () => false }));
        const links = [];
        let demoForms = 0;
        for (const row of await campaigns.all()) {
            const link = await row.getByRole('textbox', { name: /Share link/ }).inputValue();
            links.push(link);
            const popup = page.waitForEvent('popup');
            await row.getByRole('link', { name: /Review concept/ }).click();
            const review = await popup;
            await review.getByText('Studio review').waitFor();
            assert.equal(await review.locator('script[data-preview-concept]').getAttribute('data-engagement'), '');
            demoForms += await checkDemoForm(review);
            await review.close();
        }
        await page.getByRole('checkbox', { name: 'Select page' }).check();
        await page.getByLabel('Bulk action').selectOption('activate');
        await page.getByRole('button', { name: 'Apply to selected' }).click();
        await page.getByRole('status').getByText(new RegExp('^' + count + ' campaigns updated')).waitFor();
        for (const link of links) {
            const preview = await guest.newPage();
            await preview.bringToFront();
            const errors = [];
            const opens = [];
            preview.on('request', (request) => {
                if (new URL(request.url()).pathname.startsWith('/email-track/')) opens.push(request.url());
            });
            preview.on('pageerror', (error) => errors.push(error.message));
            await preview.goto(link);
            await preview.getByRole('timer').getByText(/7[12]h/).waitFor();
            assert.equal(new URL(preview.url()).hash, '');
            await preview.getByRole('heading', { level: 1 }).waitFor();
            for (const width of [320, 390, 768, 1280, 1600]) {
                await preview.setViewportSize({ width, height: 850 });
                assert.ok(await preview.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
            }
            await preview.setViewportSize({ width: 390, height: 844 });
            demoForms += await checkDemoForm(preview);
            if (link === links[0]) {
                const passiveVisit = () => preview.waitForResponse((response) => {
                    const request = response.request();
                    return request.method() === 'POST' && new URL(request.url()).searchParams.has('p') &&
                        request.postDataJSON().seconds >= 3;
                });
                const first = await passiveVisit();
                const session = first.request().postDataJSON().session;
                const next = passiveVisit();
                await preview.reload();
                assert.equal((await next).request().postDataJSON().session, session);
            }
            await preview.evaluate(() => {
                for (const anchor of document.querySelectorAll('a[href^="mailto:hello@webgirl.studio"]')) {
                    anchor.addEventListener('click', (event) => event.preventDefault());
                }
                window.scrollTo(0, document.body.scrollHeight);
            });
            const contact = preview.locator('a[href^="mailto:hello@webgirl.studio"]').last();
            if (await contact.count() > 0) {
                const ack = preview.waitForResponse((response) => {
                    const request = response.request();
                    return request.method() === 'POST' &&
                        new URL(request.url()).searchParams.has('p') &&
                        request.postDataJSON().clicks.contact === 1;
                });
                await contact.tap();
                assert.equal((await ack).status(), 204);
            }
            const selector = preview.locator('button[data-length]');
            if (await selector.count() > 1) {
                await selector.nth(1).tap();
                assert.equal(await selector.nth(1).getAttribute('aria-pressed'), 'true');
            }
            assert.deepEqual(errors, []);
            assert.deepEqual(opens, []);
            await preview.close();
        }
        if (process.env.WGS_PREVIEW_SMOKE_DEMO === '1') assert.ok(demoForms >= 2, 'Demo forms tested in review and public preview');
        await page.reload();
        await page.getByRole('link', { name: 'Prospect engagement' }).first().click();
        await page.getByRole('heading', { name: /Website engagement/ }).waitFor();
        await page.getByRole('link', { name: 'All campaigns' }).click();
        await page.getByRole('checkbox', { name: 'Select page' }).check();
        await page.getByLabel('Bulk action').selectOption('expire');
        page.once('dialog', (dialog) => dialog.accept());
        await page.getByRole('button', { name: 'Apply to selected' }).click();
        await page.getByRole('status').getByText(new RegExp('^' + count + ' campaigns updated')).waitFor();
        const expired = await guest.newPage();
        await expired.goto(links[0]);
        await expired.getByRole('heading', { name: 'This preview has expired.' }).waitFor();
        await page.getByRole('button', { name: 'Reactivate for 72 hours' }).first().click();
        await expired.reload();
        await expired.getByRole('timer').waitFor();
        console.log('Passed browser admin, bulk lifecycle, mobile layouts, tracked WGS CTA and demo form isolation.');
    } finally {
        await browser.close();
    }
}

async function checkDemoForm(page) {
    const form = page.locator('form[data-wgs-test-demo]');
    if (await form.count() === 0) return 0;
    const requests = [];
    page.on('request', (request) => {
        if (new URL(request.url()).pathname === '/contact.php') requests.push(request.method());
    });
    await form.getByLabel('Demo field').fill('synthetic data');
    await form.getByRole('button', { name: 'Try demo' }).click();
    await form.getByRole('status').getByText(/Demo only/).waitFor();
    assert.equal(await form.getByRole('link', { name: /Contact Liana/ }).getAttribute('href'),
        'mailto:hello@webgirl.studio?subject=Private%20preview');
    assert.deepEqual(requests, []);
    return 1;
}

run().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
