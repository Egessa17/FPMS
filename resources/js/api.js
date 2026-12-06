let token = null;
let expired = () => {};
export function session(value, onExpired = () => {}) { token = value; expired = onExpired; }
export class ApiError extends Error {
    constructor(message, status, details = {}, code = '') { super(message); this.status = status; this.details = details; this.code = code; }
}
export async function request(path, { method = 'GET', body, signal, binary = false, authenticated = true } = {}) {
    if (!path.startsWith('/') || path.startsWith('//')) throw new Error('Invalid application request.');
    const headers = { Accept: binary ? '*/*' : 'application/json' };
    if (authenticated && token) headers.Authorization = `Bearer ${token}`;
    const multipart = typeof FormData !== 'undefined' && body instanceof FormData;
    if (body && !multipart) headers['Content-Type'] = 'application/json';
    let response;
    try { response = await fetch(`/api/v1${path}`, { method, headers, body: body ? (multipart ? body : JSON.stringify(body)) : undefined, signal, cache: 'no-store', credentials: 'omit' }); }
    catch (error) { if (error.name === 'AbortError') throw error; throw new ApiError('Connection interrupted. Check your connection. Before retrying a payment, check whether it was recorded.', 0); }
    if (!response.ok) {
        const payload = await response.json().catch(() => ({}));
        if (response.status === 401 && authenticated && token) { token = null; expired(); }
        throw new ApiError(payload.error?.message || 'The request could not be completed.', response.status, payload.error?.details || {}, payload.error?.code);
    }
    if (binary) return { blob: await response.blob(), filename: response.headers.get('Content-Disposition')?.match(/filename="?([^";]+)/)?.[1] };
    return response.status === 204 ? {} : response.json();
}
export async function download(path, fallback = 'pfms-download') {
    const { blob, filename } = await request(path, { binary: true });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a'); link.href = url; link.download = (filename || fallback).replace(/[\\/]/g, '-');
    document.body.append(link); link.click(); link.remove(); setTimeout(() => URL.revokeObjectURL(url), 1000);
}
export function businessDate(date = new Date()) {
    const parts = new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Kampala', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(date);
    const get = type => parts.find(part => part.type === type).value;
    return `${get('year')}-${get('month')}-${get('day')}`;
}
export function formatDecimal(value) {
    const match = String(value).match(/^(-?)(\d+)(\.\d+)?$/);
    return match ? `${match[1]}${match[2].replace(/\B(?=(\d{3})+(?!\d))/g, ',')}${match[3] || ''}` : String(value);
}
export function label(value) {
    const names = { mtn_momo: 'MTN MoMo', airtel_money: 'Airtel Money', airtel_merchant: 'Airtel Merchant', nssf: 'NSSF', paye: 'PAYE', id: 'Reference', is_active: 'Active', current_price: 'Current price (UGX)', unit_price: 'Unit price (UGX)', staff_ids: 'Staff on duty', half_year: 'Half-year', bank_transfer: 'Bank transfer', system_administrator: 'System Administrator' };
    return names[value] || String(value).replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase());
}
export function pageData(response) {
    return { rows: Array.isArray(response.data) ? response.data : [], current: response.meta?.current_page || response.current_page || 1, last: response.meta?.last_page || response.last_page || 1, total: response.meta?.total ?? response.total };
}
