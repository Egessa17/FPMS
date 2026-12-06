import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';

const debugging = process.env.PFMS_BROWSER_DEBUG_URL || 'http://127.0.0.1:9229';
const origin = process.env.PFMS_BROWSER_URL || 'http://localhost:8018';
if (!['localhost', '127.0.0.1'].includes(new URL(origin).hostname)) throw new Error('Browser checks require a local preview.');

function fixture() {
    window.__requests = []; window.__role = 'administrator'; window.__flow = 'login'; window.__expire = false; window.__conflict = false;
    window.__medicine = { id: 5, name: 'Synthetic Amoxicillin', code: 'TEST_MED', unit: 'Tablet', category: 'Drugs', department_id: 1, department: { id: 1, name: 'Pharmacy' }, current_price: '1200.00', is_active: true, version: 2 };
    const original = window.fetch;
    window.fetch = async (input, options = {}) => {
        const url = new URL(input, location.origin);
        if (!url.pathname.startsWith('/api/v1')) return original(input, options);
        const path = url.pathname.replace('/api/v1', '');
        const body = options.body && typeof options.body === 'string' ? JSON.parse(options.body) : {};
        window.__requests.push({ path, query: url.search, method: options.method || 'GET', body, headers: options.headers });
        const ok = data => new Response(JSON.stringify(data), { status: 200, headers: { 'Content-Type': 'application/json' } });
        const error = (status, message) => new Response(JSON.stringify({ error: { message, details: {} } }), { status, headers: { 'Content-Type': 'application/json' } });
        const login = () => ok({ data: { token: 'synthetic-browser-token', expires_at: new Date(Date.now() + 3600000).toISOString(), user: { id: 1, name: 'Synthetic Hospital User', role: window.__role, status: 'active' } } });
        const list = data => ok({ data, current_page: 1, last_page: 1, total: data.length });
        if (window.__expire && !path.startsWith('/auth/')) return error(401, 'Session expired');
        if (path === '/auth/login') return ok({ data: { challenge_token: 'synthetic-challenge', next_step: window.__flow === 'setup' ? 'setup' : 'verify_otp', expires_in_seconds: 600 } });
        if (path === '/auth/setup' || path === '/auth/otp/resend') return ok({ data: { next_step: 'verify_otp', expires_in_seconds: 600 } });
        if (path === '/auth/otp/verify') {
            if (body.otp !== '123456') return error(422, 'The code could not be verified.');
            return window.__flow === 'reset' ? ok({ data: { next_step: 'set_new_password', expires_in_seconds: 600 } }) : login();
        }
        if (path === '/auth/password/reset') return login();
        if (path === '/auth/logout') { if (window.__logoutOffline) throw new TypeError('Synthetic offline'); return ok({ data: { logged_out: true } }); }
        if (path === '/services/5/prices' && options.method === 'POST') {
            if (window.__conflict) return error(409, 'This record has changed.');
            window.__medicine = { ...window.__medicine, current_price: body.amount, version: 3 };
            return ok({ data: window.__medicine });
        }
        if (path === '/services/5/prices') return list([{ id: 1, amount: '1200.00', reason: 'Synthetic initial price' }]);
        if (path === '/services/5') return ok({ data: window.__medicine });
        if (path === '/services') {
            if (window.__largeCatalogue) return ok({ data: url.searchParams.get('page') === '2' ? [{ ...window.__medicine, id: 6, name: 'Synthetic Gauze' }] : [window.__medicine], current_page: Number(url.searchParams.get('page') || 1), last_page: 8, total: 800 });
            return list([window.__medicine]);
        }
        if (path === '/departments') return list([{ id: 1, name: 'Pharmacy', is_active: true }]);
        if (path === '/shifts') return list([{ id: 7, business_date: '2026-12-01', period: 'day', status: 'draft', version: 4 }]);
        if (path === '/shifts/7') return ok({ data: { id: 7, business_date: '2026-12-01', period: 'day', status: 'draft', version: 4, lines: [], movements: [], staff: [], totals: { gross: '12345.67', expected_cash: '12345.67' } } });
        if (path === '/operations/health') return ok({ data: { latest_sample: { database_ok: true, queued_jobs: 0 }, open_incidents: 0 } });
        if (path === '/payroll') return list([{ id: 2, month: '2026-12-01', status: 'submitted', version: 1, revision: 1 }]);
        if (path === '/payroll/2') return ok({ data: { id: 2, month: '2026-12-01', status: 'submitted', version: 1, lines: [], totals: { gross: '300000.00' } } });
        if (path === '/payroll/2/versions') return list([]);
        if (path === '/payroll/2/decision') return ok({ data: { id: 2, status: body.decision } });
        if (path === '/requisitions') return list([{ id: 3, item: 'Synthetic gloves', requester_name: 'Synthetic Staff', amount: '10000.00', status: 'approved', payment_status: 'unpaid', version: 2 }]);
        if (path === '/requisitions/3') return ok({ data: { id: 3, item: 'Synthetic gloves', amount: '10000.00', status: 'approved', version: 2, payments: [{ id: 9, shift_id: 7, amount: '2500.00', void: null }] } });
        if (path === '/requisitions/3/payments/9/void') return ok({ data: { id: 9, void: { id: 1 } } });
        if (path === '/requisitions/3/payments') return error(409, 'Synthetic payment conflict');
        if (path === '/invoices') return list([]);
        if (path === '/workflow-notices') return list([]);
        return error(404, `Unexpected synthetic endpoint: ${path}`);
    };
}

class Browser {
    id = 0; pending = new Map(); errors = [];
    async open() {
        this.target = await (await fetch(`${debugging}/json/new?about:blank`, { method: 'PUT' })).json();
        this.socket = new WebSocket(this.target.webSocketDebuggerUrl);
        await new Promise((resolve, reject) => { this.socket.addEventListener('open', resolve, { once: true }); this.socket.addEventListener('error', reject, { once: true }); });
        this.socket.addEventListener('message', event => {
            const message = JSON.parse(event.data);
            if (message.id) { const pending = this.pending.get(message.id); if (pending) { this.pending.delete(message.id); clearTimeout(pending.timer); message.error ? pending.reject(new Error(message.error.message)) : pending.resolve(message.result); } }
            else if (message.method === 'Runtime.exceptionThrown') this.errors.push(message.params.exceptionDetails.text);
        });
        await this.send('Page.enable'); await this.send('Runtime.enable');
        await this.send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 1000, deviceScaleFactor: 1, mobile: false });
        await this.send('Page.addScriptToEvaluateOnNewDocument', { source: `(${fixture.toString()})();` });
        await this.send('Page.navigate', { url: origin });
        await this.wait('!!document.querySelector("#username")');
    }
    send(method, params = {}) {
        const id = ++this.id;
        return new Promise((resolve, reject) => { const timer = setTimeout(() => { this.pending.delete(id); reject(new Error(`Browser command timed out: ${method}`)); }, 12000); this.pending.set(id, { resolve, reject, timer }); this.socket.send(JSON.stringify({ id, method, params })); });
    }
    async evaluate(expression) { const result = await this.send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true }); if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description || result.exceptionDetails.text); return result.result.value; }
    async wait(expression) { const until = Date.now() + 12000; while (Date.now() < until) { if (await this.evaluate(expression)) return; await new Promise(resolve => setTimeout(resolve, 50)); } throw new Error(`UI condition not reached: ${expression}`); }
    async text(text) { await this.wait(`document.body.innerText.toLowerCase().includes(${JSON.stringify(text.toLowerCase())})`); }
    async click(text) { await this.evaluate(`(() => { const button = [...document.querySelectorAll('button')].find(el => (el.textContent.trim() === ${JSON.stringify(text)} || (${JSON.stringify(text)} === 'View' && el.textContent.trim().startsWith('View')))); if (!button) throw new Error('Button missing: '+${JSON.stringify(text)}); if (button.disabled) throw new Error('Button disabled'); button.click(); })()`); }
    async fill(id, value) { await this.wait(`!!document.getElementById(${JSON.stringify(id)})`); await this.evaluate(`(() => { const input = document.getElementById(${JSON.stringify(id)}); const proto = input.tagName === 'TEXTAREA' ? HTMLTextAreaElement.prototype : input.tagName === 'SELECT' ? HTMLSelectElement.prototype : HTMLInputElement.prototype; Object.getOwnPropertyDescriptor(proto,'value').set.call(input,${JSON.stringify(value)}); input.dispatchEvent(new Event(input.tagName === 'SELECT' ? 'change' : 'input',{bubbles:true})); })()`); }
    async login(role = 'administrator', flow = 'login') { await this.evaluate(`window.__role=${JSON.stringify(role)};window.__flow=${JSON.stringify(flow)}`); await this.fill('username', 'synthetic-user'); await this.fill('password', 'Synthetic password 42'); await this.click('Sign in'); if (flow === 'setup') { await this.text('Set up your account'); await this.fill('email', 'synthetic@example.com'); await this.fill('new-password', 'Replacement password 42'); await this.fill('confirm-password', 'Replacement password 42'); await this.click('Save and continue'); } await this.text('Check your email'); await this.fill('otp', '123456'); await this.click('Verify code'); if (flow === 'reset') { await this.text('Choose a new password'); await this.fill('new-password', 'Replacement password 42'); await this.fill('confirm-password', 'Replacement password 42'); await this.click('Save and continue'); } await this.text('Your workspace'); }
    async screenshot(name) { await mkdir('.runtime/frontend-previews', { recursive: true }); const result = await this.send('Page.captureScreenshot', { format: 'png' }); await writeFile(`.runtime/frontend-previews/${name}.png`, Buffer.from(result.data, 'base64')); }
    async close() { assert.deepEqual(this.errors, [], 'No uncaught browser JavaScript errors'); this.socket?.close(); await fetch(`${debugging}/json/close/${this.target.id}`); }
}

test('login, OTP errors, exact medicine price edits, conflict feedback and local token privacy', async () => {
    const browser = new Browser(); await browser.open();
    try {
        await browser.wait('document.querySelector(".brand-logo")?.naturalWidth > 0');
        assert.equal(await browser.evaluate('getComputedStyle(document.body).fontFamily.startsWith("Arial")'), true);
        assert.equal(await browser.evaluate('fetch(document.querySelector("link[rel=icon]").href).then(response=>response.ok)'), true);
        await browser.screenshot('login-desktop');
        await browser.fill('username', 'synthetic-user'); await browser.fill('password', 'Synthetic password 42'); await browser.click('Sign in');
        await browser.text('Check your email'); await browser.fill('otp', '000000'); await browser.click('Verify code'); await browser.text('The code could not be verified.');
        await browser.fill('otp', '123456'); await browser.click('Verify code'); await browser.text('Every shift, accounted for.'); await browser.screenshot('administrator-desktop');
        assert.equal(await browser.evaluate('localStorage.length + sessionStorage.length'), 0);
        await browser.click('Services & medicines'); await browser.text('Synthetic Amoxicillin'); await browser.click('View'); await browser.text('Change price');
        await browser.click('Change price'); await browser.fill('field-amount', '1234.50'); await browser.fill('field-reason', 'Synthetic price update');
        await browser.evaluate('document.querySelector("dialog form").requestSubmit()'); await browser.text('Action completed successfully.'); await browser.text('1,234.50');
        assert.deepEqual(await browser.evaluate('window.__requests.find(r=>r.path==="/services/5/prices" && r.method==="POST").body'), { amount: '1234.50', reason: 'Synthetic price update', version: 2 });
        await browser.evaluate('window.__conflict=true'); await browser.click('Change price'); await browser.fill('field-amount', '1300.00'); await browser.fill('field-reason', 'Stale attempt'); await browser.evaluate('document.querySelector("dialog form").requestSubmit()'); await browser.text('Close this form, reload the record');
        assert.equal(await browser.evaluate('window.__requests.filter(r=>r.path==="/services/5/prices" && r.method==="POST").length'), 2);
    } finally { await browser.close(); }
});

test('first setup and reset follow their distinct server-directed verification order', async () => {
    for (const flow of ['setup', 'reset']) {
        const browser = new Browser(); await browser.open();
        try {
            await browser.login('administrator', flow);
            const paths = await browser.evaluate('window.__requests.filter(r=>r.path.startsWith("/auth/")).map(r=>r.path)');
            assert.deepEqual(paths, flow === 'setup' ? ['/auth/login', '/auth/setup', '/auth/otp/verify'] : ['/auth/login', '/auth/otp/verify', '/auth/password/reset']);
        } finally { await browser.close(); }
    }
});

test('technical account never requests financial data, and session expiry clears protected screens', async () => {
    const browser = new Browser(); await browser.open();
    try {
        await browser.login('system_administrator'); await browser.text('System overview'); await browser.screenshot('technical-desktop');
        assert.equal(await browser.evaluate('[...document.querySelectorAll("nav button")].some(el=>el.textContent.includes("Payroll")||el.textContent.includes("Services & medicines"))'), false);
        await browser.evaluate('location.hash="payroll"'); await browser.text('Workspace unavailable');
        assert.equal(await browser.evaluate('window.__requests.some(r=>r.path==="/payroll")'), false);
        await browser.evaluate('window.__expire=true;location.hash="operations/health"'); await browser.text('Your session has ended.'); await browser.text('Welcome back');
    } finally { await browser.close(); }
});

test('Director has approval actions but cannot edit shifts; mobile navigation fits the viewport', async () => {
    const browser = new Browser(); await browser.open();
    try {
        await browser.send('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 1, mobile: true }); await browser.screenshot('login-mobile');
        await browser.login('director'); await browser.text('Confident decisions.');
        assert.equal(await browser.evaluate('document.documentElement.scrollWidth <= innerWidth'), true);
        await browser.evaluate('location.hash="shifts"'); await browser.text('2026-12-01'); await browser.click('View'); await browser.text('12,345.67');
        assert.equal(await browser.evaluate('document.body.innerText.includes("Close & lock shift")'), false);
        await browser.evaluate('location.hash="payroll"'); await browser.text('Submitted'); await browser.click('View'); await browser.text('Record decision');
        await browser.click('Record decision'); await browser.fill('field-decision', 'approved'); await browser.fill('field-reason', 'Reviewed synthetic payroll'); await browser.evaluate('document.querySelector("dialog form").requestSubmit()'); await browser.text('Action completed successfully.');
        assert.deepEqual(await browser.evaluate('window.__requests.find(r=>r.path==="/payroll/2/decision").body'), { decision: 'approved', reason: 'Reviewed synthetic payroll', version: 1 });
        await browser.screenshot('director-mobile');
    } finally { await browser.close(); }
});

test('payment form captures the chosen shift version and retains idempotency on explicit retry', async () => {
    const browser = new Browser(); await browser.open();
    try {
        await browser.login(); await browser.click('Requisitions'); await browser.text('Synthetic gloves'); await browser.click('View'); await browser.text('Record payment'); await browser.click('Record payment');
        await browser.wait('document.querySelector("#field-shift_id option[value=\\"7\\"]") !== null');
        await browser.fill('field-shift_id', '7'); await browser.fill('field-amount', '2500.25'); await browser.fill('field-reason', 'Synthetic payment'); await browser.evaluate('document.querySelector("dialog form").requestSubmit()'); await browser.text('Synthetic payment conflict');
        await browser.evaluate('document.querySelector("dialog form").requestSubmit()'); await browser.wait('window.__requests.filter(r=>r.path==="/requisitions/3/payments").length===2');
        const bodies = await browser.evaluate('window.__requests.filter(r=>r.path==="/requisitions/3/payments").map(r=>r.body)');
        assert.equal(bodies[0].amount, '2500.25'); assert.equal(bodies[0].shift_version, 4); assert.equal(bodies[0].version, 2); assert.equal(bodies[0].idempotency_key, bodies[1].idempotency_key);
    } finally { await browser.close(); }
});

test('payment correction reads its original shift and offline logout clears protected screens', async () => {
    const browser = new Browser(); await browser.open();
    try {
        await browser.login(); await browser.click('Requisitions'); await browser.text('Synthetic gloves'); await browser.click('View'); await browser.text('Void payment'); await browser.click('Void payment');
        await browser.wait('[...document.querySelectorAll("#field-payment_id option")].some(option=>option.value==="9")');
        await browser.fill('field-payment_id', '9');
        await browser.wait('window.__requests.some(r=>r.path==="/shifts/7") && !document.getElementById("field-reason").disabled');
        assert.equal(await browser.evaluate('!!document.getElementById("field-shift_version")'), false);
        await browser.fill('field-reason', 'Synthetic duplicate correction');
        await browser.evaluate('document.querySelector("dialog .confirm input").click()');
        await browser.evaluate('document.querySelector("dialog form").requestSubmit()'); await browser.text('Action completed successfully.');
        assert.deepEqual(await browser.evaluate('window.__requests.find(r=>r.path==="/requisitions/3/payments/9/void").body'), { reason: 'Synthetic duplicate correction', version: 2, shift_version: 4 });
        await browser.evaluate('window.__logoutOffline=true'); await browser.click('Sign out'); await browser.text('Signed out on this device.'); await browser.text('Welcome back');
        assert.equal(await browser.evaluate('!!document.querySelector(".sidebar")'), false);
    } finally { await browser.close(); }
});

test('large medicine pickers become usable after one page and search on the server', async () => {
    const browser = new Browser(); await browser.open();
    try {
        await browser.login(); await browser.evaluate('window.__largeCatalogue=true;location.hash="shifts"');
        await browser.text('2026-12-01'); await browser.click('View'); await browser.text('Add service / medicine'); await browser.click('Add service / medicine');
        await browser.wait('document.getElementById("field-service_id")?.disabled === false');
        assert.equal(await browser.evaluate('window.__requests.filter(r=>r.path==="/services").length'), 1);
        await browser.click('Load more options'); await browser.text('Synthetic Gauze');
        assert.equal(await browser.evaluate('window.__requests.filter(r=>r.path==="/services").length'), 2);
        await browser.evaluate('(() => { const input=document.querySelector("input[type=search]"); Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,"value").set.call(input,"Amoxicillin"); input.dispatchEvent(new Event("input",{bubbles:true})); })()');
        await browser.wait('window.__requests.some(r=>r.path==="/services" && r.query.includes("q=Amoxicillin") && r.query.includes("page=1"))');
    } finally { await browser.close(); }
});
