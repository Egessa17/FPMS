import test from 'node:test';
import assert from 'node:assert/strict';
import { businessDate, formatDecimal, request, session, pageData } from '../resources/js/api.js';
import { modules, can, initialValues, submission } from '../resources/js/workflows.js';

test('decimal display preserves cents beyond JavaScript safe integer precision', () => {
    assert.equal(formatDecimal('9999999999999999.99'), '9,999,999,999,999,999.99');
    assert.equal(formatDecimal('-1234.50'), '-1,234.50');
    assert.equal(businessDate(new Date('2026-12-03T22:30:00Z')), '2026-12-04');
});
test('technical navigation and actions do not expose financial workflows', () => {
    const visible = modules.filter(module => can('system_administrator', module.permission));
    assert.deepEqual(visible.map(module => module.key), ['unlock-requests', 'users', 'email-change-requests', 'workflow-notices', 'operations/health', 'operations/incidents', 'operations/ip-blocks', 'operations/logs', 'operations/scans', 'operations/backups']);
    assert.equal(can('director', 'shifts.manage'), false);
    assert.equal(can('administrator', 'payroll.decide'), false);
    assert.equal(can('director', 'payroll.decide'), true);
});
test('payment submission preserves decimal strings, record versions and retry identity', () => {
    const action = modules.find(module => module.key === 'requisitions').actions.find(action => action.title === 'Record payment');
    const values = { shift_id: '7', shift_version: 4, amount: '9999999999999999.99', channel: 'cash', invoice_id: '', reason: 'Synthetic payment' };
    const result = submission(action, values, { id: 12, version: 3 }, 'synthetic-retry-key');
    assert.equal(result.path, '/requisitions/12/payments');
    assert.deepEqual(result.body, { shift_id: '7', amount: '9999999999999999.99', channel: 'cash', reason: 'Synthetic payment', version: 3, idempotency_key: 'synthetic-retry-key', shift_version: 4 });
    assert.deepEqual(submission(action, values, { id: 12, version: 3 }, 'synthetic-retry-key'), result);
});
test('conditional payroll fields are omitted and route parameters never leak into payloads', () => {
    const payroll = modules.find(module => module.key === 'payroll');
    const pay = payroll.actions.find(action => action.title === 'Record settlement');
    const values = { ...initialValues(pay.fields), staff_member_id: '9', kind: 'payroll_nssf', shift_id: '3', shift_version: 8 };
    assert.equal('staff_member_id' in submission(pay, values, { id: 2, version: 1 }, 'retry').body, false);
    const edit = payroll.actions.find(action => action.title === 'Set staff adjustments');
    const prepared = submission(edit, { ...initialValues(edit.fields), staff_member_id: '9', reason: 'Adjustment' }, { id: 2, version: 1 });
    assert.equal(prepared.path, '/payroll/2/staff/9');
    assert.equal('staff_member_id' in prepared.body, false);
    assert.equal(edit.when({ status: 'rejected' }), true);
    const movement = modules.find(module => module.key === 'director-loans').actions.find(action => action.title === 'Record loan movement');
    assert.equal(movement.when({ status: 'active' }), true);
});
test('API handles expiry, validation and network ambiguity without automatic mutation retries', async () => {
    let expired = 0, calls = 0;
    session('synthetic-token', () => expired++);
    const previous = global.fetch;
    try {
        global.fetch = async (url, options) => { calls++; assert.equal(options.headers.Authorization, 'Bearer synthetic-token'); assert.equal(options.credentials, 'omit'); return new Response(JSON.stringify({ error: { message: 'Session expired', code: 'UNAUTHENTICATED' } }), { status: 401 }); };
        await assert.rejects(request('/auth/me'), error => error.status === 401);
        assert.equal(expired, 1);
        global.fetch = async () => { calls++; throw new TypeError('Network unavailable'); };
        await assert.rejects(request('/payroll/2/payments', { method: 'POST', body: {} }), /Before retrying a payment/);
        assert.equal(calls, 2);
        global.fetch = async () => new Response(JSON.stringify({ error: { message: 'Invalid amount', details: { amount: ['Use a decimal string'] } } }), { status: 422 });
        await assert.rejects(request('/shifts', { method: 'POST' }), error => error.details.amount[0] === 'Use a decimal string');
    } finally { global.fetch = previous; session(null); }
});
test('pagination supports both Laravel collection and paginator response envelopes', () => {
    assert.deepEqual(pageData({ data: [{ id: 1 }], meta: { current_page: 2, last_page: 4, total: 80 } }), { rows: [{ id: 1 }], current: 2, last: 4, total: 80 });
    assert.equal(pageData({ data: [], current_page: 3, last_page: 3 }).current, 3);
});

test('voids retain reviewed shift versions without exposing version input fields', () => {
    const treasury = modules.find(module => module.key === 'shifts').actions.find(action => action.title === 'Void treasury entry');
    assert.deepEqual(submission(treasury, { entry_id: '8', reason: 'Duplicate entry' }, { id: 7, version: 4 }), { path: '/treasury-entries/8/void', body: { reason: 'Duplicate entry', shift_version: 4 } });
    assert.equal(treasury.fields[0].filter({ void: { id: 1 } }), false);
    assert.equal(treasury.when({ status: 'closed' }), false);
    const payment = modules.find(module => module.key === 'requisitions').actions.find(action => action.title === 'Void payment');
    assert.equal(payment.fields.some(field => field.key === 'shift_version'), false);
    assert.deepEqual(submission(payment, { payment_id: '9', reason: 'Duplicate payment', shift_version: 6 }, { id: 3, version: 2 }).body, { reason: 'Duplicate payment', version: 2, shift_version: 6 });
});
