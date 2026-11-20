/*
 * Browser check of Messages (docs/MESSAGES.md "Browser check"). Not part of the
 * test suite: it needs a browser. It signs two people in, has one write, and
 * checks that the other's open screen shows the message within 15 seconds
 * without a reload (the plan's acceptance for S13), with the rest of what the
 * page's script does: the half-written message kept, the unread count, a
 * removed message, pausing without use, a server that cannot be reached, a
 * sign-in that ended, and the page without scripts. Then part 2: a message on
 * its way into the knowledge (the family chooser, the Add form), the buttons
 * of a removed message, and the CEO's settings with the question before a
 * shorter period deletes. With axe-core installed next to it (npm install
 * axe-core) it also checks each screen for accessibility problems and
 * sideways scrolling.
 *
 *   php artisan serve --port=8123        (local databases, seeded by seed.php)
 *   node tests/browser/messages.js [http://127.0.0.1:8123] [folder for screenshots]
 */
const { chromium } = require('playwright');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');

const base = (process.argv[2] || 'http://127.0.0.1:8123').replace(/\/$/, '');
const shots = process.argv[3] ? path.resolve(process.argv[3]) + path.sep : null;
const password = 'correct horse battery 1';
const ceoKey = 'BRAINBANKBROWSERCHECKSECRETAAAAA'; // the CEO's two-step key, as seed.php writes it
let axeSource = null;
try {
    axeSource = fs.readFileSync(require.resolve('axe-core/axe.min.js'), 'utf8');
} catch (e) {
    console.log('axe-core is not installed: accessibility is not checked.');
}
const problems = [];
const status = (page) => page.locator('[data-messages-status]').textContent();
const waitStatus = (page, pattern) => page.waitForFunction((source) => new RegExp(source).test(document.querySelector('[data-messages-status]').textContent), pattern.source, { timeout: 20000 });

/** The six digits an authenticator app shows now for a two-step key (RFC 6238: SHA-1, 30 seconds). */
function twoStepCode(key) {
    const bits = key.split('').map((c) => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(c).toString(2).padStart(5, '0')).join('');
    const step = Buffer.alloc(8);
    step.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
    const hash = crypto.createHmac('sha1', Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)))).update(step).digest();
    return String((hash.readUInt32BE(hash[19] & 15) & 0x7fffffff) % 1000000).padStart(6, '0');
}

async function signIn(browser, email, options, key) {
    const context = await browser.newContext(options);
    const page = await context.newPage();
    page.on('console', (m) => {
        if (m.type() === 'error' && !page.expectErrors) problems.push(email + ' console: ' + m.text());
    });
    page.on('pageerror', (e) => problems.push(email + ' page error: ' + e.message));
    await page.goto(base + '/');
    await page.fill('#email', email);
    await page.fill('#password', password);
    await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
    if (key) {
        await page.fill('#code', twoStepCode(key));
        await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
    }
    return page;
}

async function send(page, text) {
    await page.fill('#f-body', text);
    await Promise.all([page.waitForNavigation(), page.click('#write button[type=submit]')]);
}

async function shot(page, name) {
    if (shots) {
        await page.screenshot({ path: shots + name + '.png', fullPage: true });
    }
}

async function check(page, name) {
    // Right after a switch to dark, a button still fades from its light colour (0.12 s) under text that is dark
    // already: nobody reads that moment, and it must not be measured. Wait until nothing moves.
    await page.evaluate(() => Promise.all(document.getAnimations().map((a) => a.finished.catch(() => null))));
    const sideways = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    if (sideways > 0) problems.push(name + ' scrolls sideways by ' + sideways + ' px');
    if (!axeSource) return;
    // The page's policy blocks added scripts, so axe runs through the debugger connection.
    const client = await page.context().newCDPSession(page);
    const run = await client.send('Runtime.evaluate', {
        expression: axeSource + '; axe.run(document, { resultTypes: ["violations"] }).then((r) => JSON.stringify(r.violations.map((v) => ({ id: v.id, impact: v.impact, nodes: v.nodes.slice(0, 3).map((n) => n.target.join(" ")) }))))',
        awaitPromise: true, returnByValue: true,
    });
    const found = run.exceptionDetails ? [{ id: 'axe did not run' }] : JSON.parse(run.result.value);
    console.log('  axe', name + ':', found.length ? JSON.stringify(found) : '0 problems');
    if (found.length) problems.push(name + ' axe: ' + JSON.stringify(found));
}

(async () => {
    const browser = await chromium.launch();
    const sam = await signIn(browser, 'sam@example.test', { viewport: { width: 1280, height: 800 }, deviceScaleFactor: shots ? 2 : 1 });
    const ena = await signIn(browser, 'ena@example.test', { viewport: { width: 390, height: 844 }, deviceScaleFactor: shots ? 2 : 1 });

    console.log('1. Unread counts');
    const rail = sam.locator('.rail [data-messages-unread] [data-count]').first();
    console.log('  Sam, side menu:', await rail.textContent());
    if ((await rail.textContent()) !== '5') problems.push('Sam should start with 5 unread');
    await sam.goto(base + '/messages');
    await shot(sam, 'index-member-1280-light');
    await check(sam, 'Messages, desktop');

    console.log('2. A message reaches an open screen');
    await sam.goto(base + '/messages/room');
    await waitStatus(sam, /every 12 seconds/);
    const end = await sam.evaluate(() => { const r = document.getElementById('write').getBoundingClientRect(); return r.bottom <= window.innerHeight + 1 && r.top >= 0; });
    console.log('  opens at the end, the form on screen:', end);
    if (!end) problems.push('the room does not open at the end');
    await sam.fill('#f-body', 'A half-written answer that must not be lost');
    const before = await sam.locator('[data-message]').count();
    await ena.goto(base + '/messages/room');
    const started = Date.now();
    await send(ena, 'Fresh from the phone: the reader is an R-420.');
    await sam.waitForFunction((n) => document.querySelectorAll('[data-message]').length > n, before, { timeout: 20000 });
    const took = (Date.now() - started) / 1000;
    console.log('  arrived after', took.toFixed(1), 's');
    if (took > 15) problems.push('the message took ' + took.toFixed(1) + ' s');
    const draft = await sam.inputValue('#f-body');
    console.log('  the half-written message:', JSON.stringify(draft));
    if (draft !== 'A half-written answer that must not be lost') problems.push('the half-written message was lost');
    const told = await sam.locator('[data-messages-live]').textContent();
    console.log('  told to screen readers:', JSON.stringify(told));
    if (told !== '1 new message from Ena Engineer.') problems.push('the live region says ' + told);
    const still = await sam.evaluate(() => { const r = document.getElementById('write').getBoundingClientRect(); return r.bottom <= window.innerHeight + 1 && r.top >= 0; });
    if (!still) problems.push('the form left the screen when a message arrived');
    await shot(sam, 'room-1280-light');
    await check(sam, 'The room, desktop, after a message arrived');

    console.log('3. A private message while the room is open');
    await ena.goto(base + '/messages');
    await shot(ena, 'index-member-390-light');
    await check(ena, 'Messages, phone');
    await ena.selectOption('#f-person', { label: 'Sam Lee · Sales' });
    await Promise.all([ena.waitForNavigation(), ena.click('form[action$="/messages/direct"] button[type=submit]')]);
    await send(ena, 'Second private line.');
    await shot(ena, 'private-390-light');
    await check(ena, 'A private conversation, phone');
    await sam.waitForFunction(() => document.querySelector('.rail [data-messages-unread] [data-count]').textContent === '2', null, { timeout: 20000 });
    console.log('  Sam, side menu, without a reload:', await rail.textContent());

    console.log('4. A removed message');
    await ena.goto(base + '/messages/room');
    await Promise.all([ena.waitForNavigation(), ena.locator('[data-message]').last().locator('[data-remove] button').click()]);
    await sam.waitForFunction(() => /Removed\./.test(document.querySelector('[data-messages] > li:last-child').textContent), null, { timeout: 20000 });
    console.log('  gone from the open screen');
    await shot(ena, 'room-390-light');
    await check(ena, 'The room, phone');

    console.log('5. The count on the account picture (phone, Messages in the account menu)');
    // Ena leaves the room first: a message that reaches her open screen is read, and would not be counted.
    await ena.goto(base + '/');
    await send(sam, 'A line for Ena to find.');
    await ena.reload();
    const picture = ena.locator('.account-menu .menu-count');
    console.log('  on the picture:', await picture.locator('[data-count]').first().textContent(), 'shown:', await picture.isVisible());
    if (!(await picture.isVisible())) problems.push('no count on the account picture on a phone');
    await shot(ena, 'dashboard-count-390-light');
    await check(ena, 'Dashboard with the count, phone');
    if (await sam.locator('.account-menu .menu-count').isVisible()) problems.push('the count on the picture shows on a wide screen too');

    console.log('6. Small phone and dark');
    await ena.setViewportSize({ width: 320, height: 640 });
    await ena.goto(base + '/messages/room');
    await check(ena, 'The room, 320 px');
    await ena.goto(base + '/messages');
    await check(ena, 'Messages, 320 px');
    await sam.emulateMedia({ colorScheme: 'dark' });
    await sam.goto(base + '/messages/room');
    await shot(sam, 'room-1280-dark');
    await check(sam, 'The room, dark');
    await sam.goto(base + '/messages');
    await shot(sam, 'index-member-1280-dark');
    await check(sam, 'Messages, dark');
    await ena.emulateMedia({ colorScheme: 'dark' });
    await ena.setViewportSize({ width: 390, height: 844 });
    await ena.goto(base + '/messages/room');
    await shot(ena, 'room-390-dark');
    await check(ena, 'The room, phone, dark');

    console.log('7. Pausing without use, and starting again');
    const tess = await signIn(browser, 'tess@example.test', { viewport: { width: 1280, height: 800 } });
    await tess.clock.install();
    await tess.goto(base + '/messages/room');
    await waitStatus(tess, /every 12 seconds/);
    await tess.clock.fastForward('31:00');
    await waitStatus(tess, /paused checking/);
    console.log('  after 31 minutes:', await status(tess));
    await Promise.all([tess.waitForRequest(/\/news\?/), tess.keyboard.press('Shift')]);
    await waitStatus(tess, /every 12 seconds/);
    console.log('  after a key press:', await status(tess));

    console.log('8. A server that cannot be reached, then a sign-in that ended');
    tess.expectErrors = true;
    await tess.route(/\/news\?/, (route) => route.abort());
    await tess.clock.fastForward('00:13');
    await waitStatus(tess, /cannot be reached/);
    console.log('  no answer:', await status(tess));
    await tess.unroute(/\/news\?/);
    await tess.clock.fastForward('00:25');
    await waitStatus(tess, /every 12 seconds/);
    console.log('  back:', await status(tess));
    await tess.context().clearCookies();
    await tess.clock.fastForward('00:13');
    await waitStatus(tess, /stopped checking/);
    console.log('  signed out:', await status(tess));

    console.log('9. Without scripts');
    const plain = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 390, height: 844 } });
    const page = await plain.newPage();
    await page.goto(base + '/');
    await page.fill('#email', 'tess@example.test');
    await page.fill('#password', password);
    await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
    await page.goto(base + '/messages/room');
    console.log('  status:', (await page.locator('.messages-status').innerText()).trim());
    const count = await page.locator('[data-message]').count();
    await send(page, 'Sent without scripts.');
    if ((await page.locator('[data-message]').count()) !== count + 1) problems.push('sending without scripts did not add the message');
    console.log('  sent, now at', page.url());

    console.log('10. A message into the knowledge, and the buttons of a removed message');
    await sam.emulateMedia({ colorScheme: 'light' });
    await sam.goto(base + '/messages/room');
    await send(sam, 'The MT-100 reads 8 m on steel when it sits on the 4 mm spacer.');
    await waitStatus(sam, /every 12 seconds/);
    const mine = sam.locator('[data-message].message-own').last();
    const mineId = await mine.getAttribute('data-message');
    const add = mine.locator('[data-actions] a', { hasText: 'Add to the knowledge' });
    if ((await add.count()) !== 1) problems.push('no Add to the knowledge on the author\'s own message');
    await shot(sam, 'room-own-message-1280-light');
    const chooser = await sam.context().newPage();
    await chooser.goto(base + '/messages/room');
    await Promise.all([chooser.waitForNavigation(), chooser.locator('#m-' + mineId + ' [data-actions] a').click()]);
    await shot(chooser, 'add-1280-light');
    await check(chooser, 'Add your message to the knowledge, desktop');
    await chooser.selectOption('#f-family', { label: 'UHF tags' });
    await Promise.all([chooser.waitForNavigation(), chooser.click('form[method=get] button[type=submit]')]);
    const started2 = await chooser.inputValue('#f-text').catch(() => null);
    console.log('  the Add form opens at', chooser.url().replace(base, ''), 'with:', JSON.stringify(started2));
    if (!/\/review\/families\/\d+\/add\?message=\d+$/.test(chooser.url()) || started2 !== 'The MT-100 reads 8 m on steel when it sits on the 4 mm spacer.') problems.push('the Add form did not open with the message');
    await check(chooser, 'The Add form from a message, desktop');
    await chooser.setViewportSize({ width: 390, height: 844 });
    await chooser.goBack();
    await shot(chooser, 'add-390-light');
    await check(chooser, 'Add your message to the knowledge, phone');
    await chooser.setViewportSize({ width: 320, height: 640 });
    await chooser.goto(base + '/messages/room');
    await check(chooser, 'The room with the buttons of own messages, 320 px');
    await chooser.setViewportSize({ width: 1280, height: 800 });
    // Removed in another window: the open screen takes the buttons away with the text.
    await Promise.all([chooser.waitForNavigation(), chooser.locator('#m-' + mineId + ' [data-remove] button').click()]);
    await sam.waitForFunction((id) => /Removed\./.test(document.getElementById('m-' + id).textContent), mineId, { timeout: 20000 });
    const left = await sam.locator('#m-' + mineId + ' [data-actions], #m-' + mineId + ' [data-with-text]').count();
    console.log('  buttons left on the removed message of the open screen:', left);
    if (left) problems.push('a removed message kept its buttons on an open screen');
    await chooser.close();

    console.log('11. The settings: how long messages are kept');
    const cleo = await signIn(browser, 'cleo@example.test', { viewport: { width: 390, height: 844 }, deviceScaleFactor: shots ? 2 : 1 }, ceoKey);
    await cleo.goto(base + '/messages');
    console.log('  kept for:', await cleo.inputValue('#f-days'), 'days');
    await shot(cleo, 'settings-390-light');
    await check(cleo, 'Messages with the settings, phone');
    await cleo.fill('#f-days', '30');
    await Promise.all([cleo.waitForNavigation(), cleo.click('form[action$="/messages/setting"] button[type=submit]')]);
    const asked = (await cleo.locator('#sure [role=alert]').innerText().catch(() => '')).trim();
    console.log('  a shorter period asks first:', JSON.stringify(asked));
    if (!/deletes 1 message of Acme Sensors/.test(asked) || !/#sure$/.test(cleo.url())) problems.push('a shorter period did not ask before it deletes');
    const onScreen = await cleo.evaluate(() => { const r = document.getElementById('sure').getBoundingClientRect(); return r.top >= 0 && r.top < window.innerHeight; });
    if (!onScreen) problems.push('the question is not on screen after the save');
    await shot(cleo, 'settings-sure-390-light');
    await check(cleo, 'The question before a shorter period deletes, phone');
    await cleo.setViewportSize({ width: 320, height: 640 });
    await check(cleo, 'The question, 320 px');
    await cleo.setViewportSize({ width: 1280, height: 800 });
    await cleo.emulateMedia({ colorScheme: 'dark' });
    await shot(cleo, 'settings-sure-1280-dark');
    await check(cleo, 'The question, desktop, dark');
    await cleo.emulateMedia({ colorScheme: 'light' });
    await cleo.check('#sure input[name=sure]');
    await Promise.all([cleo.waitForNavigation(), cleo.click('form[action$="/messages/setting"] button[type=submit]')]);
    const saved = (await cleo.locator('[role=status]').first().innerText().catch(() => '')).trim();
    console.log('  after yes:', JSON.stringify(saved), 'and the field says', await cleo.inputValue('#f-days'));
    if ((await cleo.inputValue('#f-days')) !== '30') problems.push('the shorter period was not saved after yes');
    await shot(cleo, 'settings-1280-light');
    await check(cleo, 'Messages with the settings, desktop');

    await browser.close();
    console.log(problems.length ? '\nPROBLEMS\n' + problems.join('\n') : '\nNo problems.');
    process.exit(problems.length ? 1 : 0);
})().catch((e) => {
    console.error('The check did not finish:', e);
    process.exit(1);
});
