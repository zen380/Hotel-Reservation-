// Run against an isolated local QA copy with synthetic admin/guest accounts.
const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const base = process.env.RESERVA_TEST_URL || 'http://127.0.0.1:8810';
if (!['127.0.0.1', 'localhost'].includes(new URL(base).hostname)) throw new Error('Use a local QA site, never production.');
const out = process.env.RESERVA_QA_OUTPUT || path.join(require('node:os').tmpdir(), 'reserva-mobile-qa');
fs.mkdirSync(out, { recursive: true });
const checks = [];
const pass = label => { checks.push(label); console.log('PASS:', label); };
const dateAfter = days => new Date(Date.now() + days * 86400000).toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' });
async function context(browser, width = 390, height = 844) {
    const c = await browser.newContext({ viewport: { width, height }, isMobile: width < 1200, hasTouch: width < 1200 });
    // Exercise native date fallback and avoid external services in QA.
    await c.route('**/*', route => new URL(route.request().url()).hostname === new URL(base).hostname ? route.continue() : route.abort());
    return c;
}
async function login(c, admin = true) {
    const p = await c.newPage(); p.setDefaultTimeout(12000);
    await p.goto(base + '/login.php', { waitUntil: 'domcontentloaded' });
    await p.locator('[name=email]').fill(admin ? 'admin@qa.test' : 'guest@qa.test');
    await p.locator('[name=password]').fill(process.env.RESERVA_QA_PASSWORD || 'reserva-qa-only');
    await Promise.all([p.waitForURL(admin ? '**/admin/dashboard.php' : '**/index.php', { waitUntil: 'domcontentloaded' }), p.locator('button[type=submit]').click()]);
    return p;
}
async function finishGuest(p) {
    await p.locator('#btnNext').click();
    await p.locator('#first_name').fill('QA'); await p.locator('#last_name').fill('Guest');
    await p.locator('#phone').fill('09000000001');
    await p.locator('#btnNext').click();
    await p.locator('#btnNext').click();
    await p.locator('#btnNext').click();
    await p.locator('label[for=terms]').click();
    if (await p.locator('#drawerHeader').isVisible()) await p.locator('#drawerHeader').click();
    await Promise.all([p.waitForURL('**/user/payment_success.php?id=*', { waitUntil: 'domcontentloaded' }), p.locator('#submitBtn').click()]);
    assert(!/Fatal error:|Warning:/.test(await p.locator('body').innerText()));
}
(async () => {
    const browser = await chromium.launch({ channel: process.env.RESERVA_TEST_BROWSER || 'msedge', headless: true });
    try {
        if (!process.env.RESERVA_QA_LAYOUT_ONLY) {
        const guestContext = await context(browser), guest = await login(guestContext, false);
        await guest.goto(base + '/user/book.php?room_id=1', { waitUntil: 'domcontentloaded' });
        await guest.locator('#stay_type').selectOption('short'); await guest.locator('#stay_package').selectOption('1');
        await guest.locator('#stay_date').fill(dateAfter(5)); await guest.locator('#stay_time').fill('23:00');
        await guest.waitForFunction(() => window.reservaStayValid === true);
        assert.equal(await guest.evaluate(() => window.reservaStayQuote.label), '3 hours');
        await finishGuest(guest);
        assert((await guest.locator('body').innerText()).includes('3 hours'));
        await guest.screenshot({ path: path.join(out, 'short-stay-confirmation.png'), fullPage: true });
        pass('Guest completes a three-hour booking crossing midnight');
        const api = await guest.request.get(base + '/includes/api_stays.php?room_id=0');
        assert.equal(api.status(), 403); pass('Guests cannot query the staff inventory endpoint');
        await guest.goto(base + '/user/book.php?room_id=2', { waitUntil: 'domcontentloaded' });
        await guest.locator('#check_in').fill(dateAfter(7)); await guest.locator('#check_out').fill(dateAfter(8));
        await guest.waitForFunction(() => window.reservaStayValid === true);
        await finishGuest(guest); pass('Existing overnight booking completes');
        await guestContext.close();

        const adminContext = await context(browser), admin = await login(adminContext);
        await admin.goto(base + '/admin/settings.php?section=policies', { waitUntil: 'domcontentloaded' });
        const csrf = await admin.locator('input[name=csrf]').first().inputValue();
        const savedPackage = await admin.request.post(base + '/admin/settings.php?section=policies', { form: { csrf, action: 'save_stay_package', package_name: 'QA four-hour package', duration_hours: '4', 'rates[Standard]': '750.00', is_active: '1' } });
        assert((await savedPackage.text()).includes('QA four-hour package'));
        pass('Administrator creates and activates a priced room-type package');
        await admin.goto(base + '/admin/walkin.php', { waitUntil: 'domcontentloaded' });
        await admin.locator('#guestName').fill('QA Walk-in Guest'); await admin.locator('#guestPhone').fill('09000000002');
        await admin.locator('#stay_type').selectOption('short'); await admin.locator('#stay_package').selectOption('1');
        await admin.waitForFunction(() => !document.getElementById('room_radio_2').disabled);
        await admin.locator('#room_label_2').click(); await admin.waitForFunction(() => window.reservaStayValid === true);
        await admin.locator('#cashTendered').fill('1000'); await admin.locator('#btnCheckin').click();
        await Promise.all([admin.waitForNavigation({ waitUntil: 'domcontentloaded' }), admin.locator('.wi-modal-btn-confirm').click()]);
        assert(await admin.locator('.wi-success-card').isVisible());
        assert((await admin.locator('body').innerText()).includes('3 hours'));
        pass('Staff completes an immediate three-hour walk-in');
        const badCsrf = await admin.request.post(base + '/admin/walkin.php', { form: { csrf: 'invalid', guest_name: 'QA' } });
        assert.equal(badCsrf.status(), 403); pass('Walk-in creation rejects an invalid CSRF token');
        await adminContext.close();
        }

        for (const [width, height] of [[320, 812], [375, 812], [390, 844], [430, 932], [768, 1024], [820, 1180], [1024, 768], [1180, 820], [1366, 900]]) {
            const c = await context(browser, width, height), p = await login(c), errors = [];
            p.on('pageerror', error => errors.push(error.message));
            for (const route of ['dashboard.php', 'reservations.php', 'walkin.php', 'room_board.php']) {
                await p.goto(base + '/admin/' + route, { waitUntil: 'domcontentloaded' });
                if (route === 'reservations.php') await p.waitForFunction(() => document.querySelector('#tableBody tr'));
                const measured = await p.evaluate(() => ({ width: document.documentElement.scrollWidth, warnings: /Warning:|Fatal error:/.test(document.body.innerText) }));
                assert(measured.width <= width + 1, route + ' overflows at ' + width + ': ' + measured.width);
                assert(!measured.warnings, route + ' produced a PHP warning');
                if (route === 'reservations.php') {
                    assert.equal(await p.locator('.expanded-row:visible').count(), 0);
                    await p.locator('#tableBody > tr:not(.expanded-row)').first().click();
                    assert.equal(await p.locator('.expanded-row.show:visible').count(), 1);
                    await p.screenshot({ path: path.join(out, 'reservations-' + width + '.png') });
                }
                if (route === 'dashboard.php' && width < 1200) {
                    await p.locator('.admin-menu-toggle').click();
                    assert(await p.locator('#adminSidebar a').first().isVisible());
                    assert.equal(await p.locator('.admin-menu-toggle').getAttribute('aria-expanded'), 'true');
                    assert(await p.locator('#admin-main').evaluate(el => el.inert));
                    await p.keyboard.press('Escape');
                    assert.equal(await p.locator('.admin-menu-toggle').getAttribute('aria-expanded'), 'false');
                    assert(await p.locator('.admin-menu-toggle').evaluate(el => el === document.activeElement));
                    await p.waitForFunction(() => document.getElementById('adminSidebar').getBoundingClientRect().right <= 0);
                }
                if (route === 'dashboard.php') await p.screenshot({ path: path.join(out, 'dashboard-' + width + '.png') });
            }
            assert.deepEqual(errors, [], 'Unexpected JavaScript errors at ' + width);
            pass('Admin layouts, drawer and reservation panels at ' + width + '×' + height);
            if ([390, 768].includes(width)) {
                for (const route of ['analytics.php', 'occupancy.php', 'reports.php', 'settings.php?section=policies']) {
                    await p.goto(base + '/admin/' + route, { waitUntil: 'domcontentloaded' });
                    assert((await p.evaluate(() => document.documentElement.scrollWidth)) <= width + 1, route + ' overflows at ' + width);
                    assert(!/Warning:|Fatal error:/.test(await p.locator('body').innerText()), route + ' produced a PHP warning');
                }
                assert.deepEqual(errors, []);
                pass('Reports and package settings fit at ' + width + 'px');
            }
            await c.close();
        }
        fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify({ passed: checks.length, checks }, null, 2));
        console.log('Passed', checks.length, 'browser scenarios. Screenshots:', out);
    } finally { await browser.close(); }
})().catch(error => { console.error(error.stack); process.exitCode = 1; });
