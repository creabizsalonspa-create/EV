'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const {chromium} = require('playwright');

async function verifyFactorLocale() {
    const markup = fs.readFileSync(path.join(__dirname,
        '../services/business-api/resources/views/admin-second-factor.blade.php'), 'utf8');
    assert.match(markup, /<button\b(?=[^>]*\bid="language")(?=[^>]*\bhidden\b)[^>]*>/);
    const values = new Map();
    const node = (id) => {
        if (!values.has(id)) values.set(id, {dataset: {}, textContent: '', hidden: true});
        return values.get(id);
    };
    const inputs = {password: {value: 'synthetic-password'}, code: {value: '123456'}};
    node('factor-rotate').elements = {namedItem: name => inputs[name]};
    node('factor-rotate').reset = () => { inputs.password.value = inputs.code.value = ''; };
    node('factor-confirm').reset = () => {};
    const selector = Object.assign(new EventTarget(), {hidden: true, querySelector: () => null});
    const window = Object.assign(new EventTarget(), {location: {search: '?manage=1'}});
    const document = Object.assign(new EventTarget(), {
        documentElement: {},
        getElementById: id => id === 'language' ? selector : node(id),
        querySelector: selector => selector.includes('csrf-token') ? {content: 'synthetic-csrf'} : null,
        querySelectorAll: selector => selector === 'button,input' ? Object.values(inputs)
            : [node('factor-status')].filter(n => n.dataset.i18n !== undefined),
    });
    const lang = {enabled: false, revision: 1};
    const calls = [];
    const reply = (json, status = 200) => ({ok: status < 400, status, json: async () => json});
    const context = vm.createContext({window, document, Event, AbortSignal, URLSearchParams,
        Element: class Element {}, MutationObserver: class MutationObserver { observe() {} },
        fetch: async (url, options) => {
            if (url.startsWith('/api/regions?')) return reply({
                default_language: 'en', enabled_languages: lang.enabled ? ['en', 'ar'] : ['en'],
                revision: lang.revision,
            });
            calls.push([url, options?.method, options?.body]);
            if (url.endsWith('/status')) return reply({
                enrolled: true, verified: true, recovery_reset_available: false,
            });
            if (url.endsWith('/rotate-recovery-codes')) return reply({message: 'private server detail'}, 422);
            throw Error('Unexpected fixture request: ' + url);
        },
    });
    for (const file of ['locale-data.js', 'language-activation.js', 'locale.js', 'admin-second-factor.js']) {
        vm.runInContext(fs.readFileSync(path.join(__dirname, '../services/business-api/public', file), 'utf8'), context);
        if (file === 'language-activation.js') context.EvLanguages = window.EvLanguages;
    }
    document.dispatchEvent(new Event('DOMContentLoaded'));
    await window.EvLanguages.refresh();
    await new Promise(setImmediate);
    const status = () => node('factor-status').textContent;
    const english = status();
    assert.match(english, /replace all backup codes/);
    assert.equal(selector.hidden, true);
    selector.dispatchEvent(new Event('click'));
    assert.equal(status(), english);
    lang.enabled = true;
    lang.revision++;
    await window.EvLocale.refreshLanguages();
    assert.equal(selector.hidden, false);
    assert.equal(selector.textContent, 'العربية');
    selector.dispatchEvent(new Event('click'));
    assert.equal(selector.textContent, 'English');
    assert.match(status(), /لاستبدال جميع رموز الاسترداد/);
    assert.equal(document.documentElement.dir, 'rtl');
    assert.equal(inputs.password.value, 'synthetic-password');
    assert.equal(calls.length, 1);
    await node('factor-rotate').onsubmit({preventDefault() {}});
    assert.match(status(), /تعذّر التحقق/);
    assert.doesNotMatch(status(), /private server detail/);
    assert.equal(inputs.password.value, '');
    assert.equal(node('factor-recovery-list').textContent, '');
    lang.enabled = false;
    lang.revision++;
    await window.EvLocale.refreshLanguages();
    assert.equal(selector.hidden, true);
    assert.equal(status(), 'Could not verify. Check your details and try again.');
    assert.equal(document.documentElement.dir, 'ltr');
    assert.equal(calls.length, 2);
}

(async () => {
    await verifyFactorLocale();
    console.log('PASS: English default, confirmed Arabic MFA status, preserved inputs and localized fallback.');
    const browser = await chromium.launch({
        headless: true,
        executablePath: process.env.EV_CHROMIUM_PATH || undefined,
        args: ['--no-sandbox'],
    });
    const dir = path.resolve(__dirname, '../services/business-api');
    const base = 'http://127.0.0.1:8128';
    const codes = Array.from({length: 8}, (_, i) => 'abcdef0123456789ab' + String(i).padStart(2, '0'));

    async function open({manage = true, verified = true, recovery = false, denied = false} = {}) {
        const page = await browser.newPage();
        const calls = [], errors = [];
        let arabicEnabled = false, policyRevision = 1;
        const setArabicPolicy = async enabled => {
            arabicEnabled = enabled;
            policyRevision++;
            await page.evaluate(() => window.EvLocale.refreshLanguages());
        };
        page.on('pageerror', e => errors.push(e.message));
        await page.route('**/*', async route => {
            const url = new URL(route.request().url());
            if (url.pathname === '/admin/second-factor') {
                const html = fs.readFileSync(path.join(dir,
                    'resources/views/admin-second-factor.blade.php'), 'utf8')
                    .replace('{{ csrf_token() }}', 'synthetic-csrf');
                return route.fulfill({body: html, contentType: 'text/html'});
            }
            if (['/admin-second-factor.js', '/locale-data.js', '/locale.js', '/language-activation.js'].includes(url.pathname)) {
                return route.fulfill({
                    body: fs.readFileSync(path.join(dir, 'public' + url.pathname), 'utf8'),
                    contentType: 'application/javascript'
                });
            }
            if (url.pathname === '/platform.css' || url.pathname === '/admin-second-factor.css') {
                return route.fulfill({body: '', contentType: 'text/css'});
            }
            if (url.pathname === '/api/admin/second-factor/status') {
                return route.fulfill({json: {
                    enrolled: true, verified, recovery_reset_available: recovery
                }});
            }
            if (url.pathname === '/api/regions') {
                return route.fulfill({json: {
                    default_language: 'en', enabled_languages: arabicEnabled ? ['en', 'ar'] : ['en'],
                    revision: policyRevision,
                }});
            }
            if (url.pathname === '/api/admin/second-factor/rotate-recovery-codes') {
                calls.push({method: route.request().method(), data: route.request().postDataJSON()});
                if (denied) return route.fulfill({status: 422, json: {
                    message: 'secret internal detail', errors: {code: ['invalid']}
                }});
                return route.fulfill({json: {
                    recovery_codes: codes, old_codes_invalidated: true, authenticator_changed: false
                }});
            }
            if (url.pathname === '/' || url.pathname === '/favicon.ico') {
                return route.fulfill({body: '<!doctype html><title>Fresh anonymous view</title>',
                    contentType: 'text/html'});
            }
            throw Error('Unexpected request: ' + route.request().url());
        });
        await page.goto(base + '/admin/second-factor' + (manage ? '?manage=1' : ''));
        return {page, calls, errors, setArabicPolicy};
    }

    try {
        const verified = await open();
        await verified.page.locator('#factor-rotate:not([hidden])').waitFor();
        assert.equal(await verified.page.locator('#factor-verify').isVisible(), false);
        await verified.page.locator('#factor-rotate input[name=password]').fill('private-password');
        await verified.page.locator('#factor-rotate input[name=code]').fill('123456');
        await verified.page.locator('#factor-rotate button').click();
        await verified.page.locator('#factor-recovery-codes:not([hidden])').waitFor();
        assert.equal(verified.calls.length, 1);
        assert.equal(verified.calls[0].method, 'POST');
        assert.equal(verified.calls[0].data.password, 'private-password');
        assert.equal(verified.calls[0].data.code, '123456');
        assert.equal(await verified.page.locator('#factor-rotate').isVisible(), false);
        const display = await verified.page.locator('#factor-recovery-list').textContent();
        for (const code of codes) assert.ok(display.includes(code));
        assert.deepEqual(await verified.page.evaluate(() => [
            Object.keys(localStorage).length, Object.keys(sessionStorage).length
        ]), [0, 0]);
        await verified.page.locator('#factor-codes-saved').click();
        await verified.page.waitForURL(base + '/');
        assert.equal(verified.errors.length, 0);
        await verified.page.close();

        const notVerified = await open({verified: false});
        await notVerified.page.locator('#factor-verify:not([hidden])').waitFor();
        assert.equal(await notVerified.page.locator('#factor-rotate').isVisible(), false);
        assert.equal(notVerified.calls.length, 0);
        assert.equal(notVerified.errors.length, 0);
        await notVerified.page.close();

        const recovered = await open({verified: false, recovery: true});
        await recovered.page.locator('#factor-reset:not([hidden])').waitFor();
        assert.equal(await recovered.page.locator('#factor-rotate').isVisible(), false);
        assert.equal(recovered.errors.length, 0);
        await recovered.page.close();

        const ordinary = await open({manage: false});
        await ordinary.page.waitForURL(base + '/');
        assert.equal(ordinary.calls.length, 0);
        assert.equal(ordinary.errors.length, 0);
        await ordinary.page.close();

        const failed = await open({denied: true});
        await failed.page.locator('#factor-rotate:not([hidden])').waitFor();
        const englishRotate = failed.page.getByRole('button', {name: 'Replace all eight backup codes', exact: true});
        await englishRotate.waitFor();
        const language = failed.page.locator('#language');
        await language.waitFor({state: 'attached'});
        assert.equal(await language.isVisible(), false);
        assert.equal(await englishRotate.count(), 1);
        await failed.page.locator('#factor-rotate input[name=password]').fill('private-password');
        await failed.page.locator('#factor-rotate input[name=code]').fill('654321');
        await failed.setArabicPolicy(true);
        await language.click();
        assert.equal(await failed.page.locator('#factor-rotate input[name=code]').inputValue(), '654321');
        assert.equal(failed.calls.length, 0);
        await failed.page.getByRole('button', {name: 'استبدال جميع رموز الاسترداد الثمانية', exact: true}).click();
        await failed.page.getByText('تعذّر التحقق. راجع بياناتك وحاول مجدداً.', {exact: true}).waitFor();
        await failed.setArabicPolicy(false);
        assert.equal(await language.isVisible(), false);
        await failed.page.getByText('Could not verify. Check your details and try again.').waitFor();
        assert.equal(failed.calls.length, 1);
        assert.equal(await failed.page.locator('#factor-recovery-list').textContent(), '');
        assert.equal(await failed.page.locator('#factor-rotate input[name=password]').inputValue(), '');
        assert.equal(await failed.page.locator('#factor-rotate input[name=code]').inputValue(), '');
        assert.equal(failed.errors.length, 0);
        await failed.page.close();

        console.log('PASS: Chromium backup code management, verified-only access, one-time display, recovery-only isolation, no storage and safe errors.');
    } finally {
        await browser.close();
    }
})().catch(e => { console.error(e); process.exitCode = 1; });
