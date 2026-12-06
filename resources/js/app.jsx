import React, { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { request, session, download, businessDate, formatDecimal, label, pageData, ApiError } from './api.js';
import { modules, can, fieldsFor, initialValues, submission } from './workflows.js';

const artifactsEnabled = document.querySelector('meta[name="pfms-artifacts-enabled"]')?.content !== 'false';
const availableAction = action => artifactsEnabled || !(action.download || action.reportExport || action.fields?.some(field => field.type === 'file'));

function Icon({ name = 'grid', size = 20 }) {
    const paths = { grid: 'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z', plus: 'M12 5v14M5 12h14', clock: 'M12 8v5l3 2 M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0', chart: 'M4 3v17h17 M8 15v-4M13 15V7M18 15V4', shield: 'M12 3 4 6v6c0 5 8 9 8 9s8-4 8-9V6z M8 12l3 3 5-6', file: 'M6 3h8l4 4v14H6z M13 3v5h5 M9 12h6M9 16h6', users: 'M16 21v-3c0-4-12-4-12 0v3 M14 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0 M18 4c4 0 4 6 0 6M19 14c3 0 3 4 3 6', menu: 'M4 6h16M4 12h16M4 18h16', close: 'M6 6l12 12M18 6 6 18', check: 'M5 12l4 4L19 6', logout: 'M10 3H4v18h6 M14 8l5 4-5 4M8 12h11', search: 'M16 16l5 5M18 10a8 8 0 1 1-16 0 8 8 0 0 1 16 0', refresh: 'M20 8a8 8 0 1 0 0 8 M20 3v5h-5' };
    return <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true"><path d={paths[name] || paths.file}/></svg>;
}
function Brand() { return <div className="brand"><img className="brand-logo" src="/pmc-logo.png" alt="Palace Medical Centre" width="60" height="80"/><span aria-hidden="true">PALACE<span className="brand-sub">MEDICAL CENTRE</span></span></div>; }
function ErrorBox({ error }) { if (!error) return null; return <div className="error-box" role="alert"><strong>{error.message}</strong>{error.status === 409 && <p>This record may have changed. Close this form, reload the record and review it before trying again.</p>}{Object.entries(error.details || {}).map(([key, messages]) => <p key={key}>{label(key)}: {Array.isArray(messages) ? messages.join(' ') : String(messages)}</p>)}</div>; }
function Loading() { return <div className="loading" role="status"><span className="spinner"/> Loading records…</div>; }
function Empty({ text = 'No records to show', hint = 'Records will appear here when they are available.' }) { return <div className="empty"><Icon name="file" size={36}/><h3>{text}</h3><p>{hint}</p></div>; }
function Badge({ value }) { return <span className={`badge badge-${String(value).replace(/[^a-z_]/gi, '')}`}>{label(String(value))}</span>; }
const hidden = new Set(['sha256', 'source_fingerprint', 'fingerprint', 'path', 'password', 'credential_version', 'secret_hash', 'otp_hash', 'remember_token']);
function Value({ value, field = '' }) {
    if (value === null || value === undefined || value === '') return <span className="muted">—</span>;
    if (typeof value === 'boolean') return <Badge value={value ? 'yes' : 'no'}/>;
    if (['status', 'severity', 'payment_status', 'verification_status'].includes(field)) return <Badge value={value}/>;
    if (typeof value === 'object') return <span>{value.name || value.code || (Array.isArray(value) ? `${value.length} items` : 'View details')}</span>;
    if (/^\d{4}-\d{2}-\d{2}T/.test(String(value))) return <span>{new Intl.DateTimeFormat('en-GB', { timeZone: 'Africa/Kampala', dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value))}</span>;
    if (/^-?\d+\.\d+$/.test(String(value))) return <span className="numeric">{formatDecimal(value)}</span>;
    return <span>{String(value)}</span>;
}
function DataView({ data, depth = 0 }) {
    if (data == null) return <Empty/>;
    if (Array.isArray(data)) {
        if (!data.length) return <p className="muted">No entries.</p>;
        if (typeof data[0] !== 'object') return <ul className="plain-list">{data.map((item, i) => <li key={i}><Value value={item}/></li>)}</ul>;
        return <div className="record-stack">{data.map((item, i) => <details key={item.id ?? i} className="record-card"><summary>{item.name || item.item || item.description || item.code || item.staff?.name || `Entry ${item.id ?? i + 1}`} {item.status && <Badge value={item.status}/>}</summary><DataView data={item} depth={depth + 1}/></details>)}</div>;
    }
    if (typeof data !== 'object') return <Value value={data}/>;
    const entries = Object.entries(data).filter(([key]) => !hidden.has(key));
    return <><dl className="facts">{entries.filter(([, value]) => value === null || typeof value !== 'object').map(([key, value]) => <div key={key}><dt>{label(key)}</dt><dd><Value value={value} field={key}/></dd></div>)}</dl>{entries.filter(([, value]) => value !== null && typeof value === 'object').map(([key, value]) => <section className="detail-section" key={key}><h3>{label(key)}</h3><DataView data={value} depth={depth + 1}/></section>)}</>;
}
function Table({ rows, columns, open }) {
    if (!rows.length) return <Empty/>;
    return <div className="table-scroll"><table><thead><tr>{columns.map(key => <th key={key} scope="col">{label(key)}</th>)}<th scope="col"><span className="sr-only">Actions</span></th></tr></thead><tbody>{rows.map((row, index) => <tr key={row.id ?? index}>{columns.map(key => <td key={key}><Value value={row[key]} field={key}/></td>)}<td><button className="text-button" onClick={() => open(row)}>View<span className="sr-only"> {row.name || row.id}</span></button></td></tr>)}</tbody></table></div>;
}
function Pager({ current, last, total, onPage }) { return <div className="pager"><span>{total != null ? `${total} records · ` : ''}Page {current} of {last}</span><div><button className="button secondary small" disabled={current <= 1} onClick={() => onPage(current - 1)}>Previous</button><button className="button secondary small" disabled={current >= last} onClick={() => onPage(current + 1)}>Next</button></div></div>; }
function useData(path, revision = 0) {
    const [state, setState] = useState({ loading: true });
    useEffect(() => {
        const controller = new AbortController(); setState({ loading: true });
        request(path, { signal: controller.signal }).then(result => setState({ result, loading: false })).catch(error => { if (error.name !== 'AbortError') setState({ error, loading: false }); });
        return () => controller.abort();
    }, [path, revision]);
    return state;
}

function Lookup({ field, value, change, record, disabled }) {
    const [rows, setRows] = useState([]), [busy, setBusy] = useState(true), [error, setError] = useState(null), [search, setSearch] = useState(''), [query, setQuery] = useState(''), [page, setPage] = useState(1), [last, setLast] = useState(1);
    const serverSearch = ['services', 'staff', 'departments'].includes(field.source);
    useEffect(() => { if (!serverSearch) return; const timer = setTimeout(() => { setPage(1); setQuery(search); }, 300); return () => clearTimeout(timer); }, [search, serverSearch]);
    useEffect(() => {
        const controller = new AbortController(); let mounted = true;
        (async () => {
            if (field.source.startsWith('@')) { setRows(record[field.source.slice(1)] || []); setBusy(false); return; }
            setBusy(true); setError(null);
            try {
                const result = pageData(await request(`/${field.source}?per_page=100&page=${page}${serverSearch && query ? '&q='+encodeURIComponent(query) : ''}`, { signal: controller.signal }));
                if (mounted) { setRows(previous => { const retained = page === 1 ? previous.filter(row => (Array.isArray(value) ? value.map(String) : [String(value)]).includes(String(row.id))) : previous; return [...retained.filter(row => !result.rows.some(next => next.id === row.id)), ...result.rows]; }); setLast(result.last); setBusy(false); }
            } catch (problem) { if (mounted && problem.name !== 'AbortError') { setError(problem); setBusy(false); } }
        })();
        return () => { mounted = false; controller.abort(); };
    }, [field.source, record.id, record.version, page, query]);
    const choices = rows.filter(row => !field.filter || field.filter(row));
    const describe = row => `${row.name || row.item || row.description || row.business_date || row.service_name || `Reference ${row.id}`} ${row.period ? `· ${label(row.period)}` : ''} ${row.code ? `· ${row.code}` : ''} ${row.current_price != null ? `· UGX ${formatDecimal(row.current_price)}` : ''}`;
    const multiple = field.type === 'multireference';
    const filtered = choices.filter(row => describe(row).toLowerCase().includes(search.toLowerCase()) || (multiple ? value.includes(row.id) : String(value) === String(row.id)));
    if (error) return <ErrorBox error={error}/>;
    return <div className="lookup">{(serverSearch || choices.length > 12) && <input aria-label={`Search ${field.label}`} type="search" placeholder="Search options…" value={search} onChange={event => setSearch(event.target.value)}/>}<select id={`field-${field.key}`} required={!field.optional && !multiple} disabled={disabled || busy} multiple={multiple} size={multiple ? 5 : undefined} value={multiple ? value.map(String) : value} onChange={event => { const selected = multiple ? [...event.target.selectedOptions].map(option => Number(option.value)) : event.target.value; change(selected, choices.find(row => String(row.id) === String(selected))); }}><option value="" disabled={multiple}>{busy ? 'Loading options…' : field.optional ? 'None' : 'Select an option'}</option>{filtered.map(row => <option key={row.id} value={row.id}>{describe(row)}</option>)}</select>{page < last && <button className="text-button" type="button" disabled={busy} onClick={() => setPage(current => current + 1)}>Load more options</button>}{multiple && <small>Use Ctrl / Command to select multiple staff or departments.</small>}</div>;
}
function Field({ field, value, change, record, disabled = false }) {
    if (field.type === 'group') return <fieldset className="field-group"><legend>{field.label}</legend><div className="form-grid">{field.fields.map(child => <Field key={child.key} field={child} value={value[child.key]} change={next => change({ ...value, [child.key]: next })} record={record} disabled={disabled}/>)}</div></fieldset>;
    const common = { id: `field-${field.key}`, name: field.key, required: !field.optional, disabled, value: value ?? '', onChange: event => change(event.target.value) };
    return <div className={`field ${field.type === 'textarea' || field.type === 'multireference' ? 'wide' : ''}`}><label htmlFor={common.id}>{field.label}{field.optional && <span className="optional"> Optional</span>}</label>
        {['reference', 'multireference'].includes(field.type) ? <Lookup field={field} value={value} change={change} record={record} disabled={disabled}/>
        : field.type === 'checkbox' ? <label className="checkbox"><input id={common.id} type="checkbox" checked={!!value} disabled={disabled} onChange={event => change(event.target.checked)}/><span>{value ? 'Yes' : 'No'}</span></label>
        : field.type === 'select' ? <select {...common}>{field.options.map(option => <option key={option} value={option}>{label(option)}</option>)}</select>
        : field.type === 'textarea' ? <textarea {...common} rows={3} maxLength={1000}/>
        : field.type === 'file' ? <input id={common.id} type="file" accept="application/pdf,image/jpeg,image/png" required disabled={disabled} onChange={event => change(event.target.files[0])}/>
        : <input {...common} type={['decimal', 'quantity'].includes(field.type) ? 'text' : field.type === 'integer' ? 'number' : field.type} min={field.type === 'integer' ? 1 : undefined} max={field.max} step={field.type === 'integer' ? 1 : undefined} inputMode={['decimal', 'quantity'].includes(field.type) ? 'decimal' : undefined} pattern={field.type === 'decimal' ? '(0|[1-9][0-9]{0,15})(\.[0-9]{1,2})?' : field.type === 'quantity' ? '(0|[1-9][0-9]{0,8})(\.[0-9]{1,3})?' : undefined} autoComplete="off"/>}
        {field.help && <small>{field.help}</small>}</div>;
}
function ActionDialog({ action, record = {}, close, completed }) {
    const dialog = useRef(null), locked = useRef(false), key = useRef(crypto.randomUUID());
    const [values, setValues] = useState(() => initialValues(action.fields, action.prefill ? record : action.path.endsWith('/roster') ? { staff_ids: (record.staff || []).map(member => member.staff_member_id) } : {}));
    const [busy, setBusy] = useState(!!action.profile), [error, setError] = useState(null), [result, setResult] = useState(null), [confirmed, setConfirmed] = useState(false);
    useEffect(() => { dialog.current.showModal(); const el = dialog.current; const cancel = event => { event.preventDefault(); if (!locked.current) close(); }; el.addEventListener('cancel', cancel); return () => el.removeEventListener('cancel', cancel); }, []);
    useEffect(() => {
        if (!action.profile) return;
        const controller = new AbortController();
        request(`/staff/${record.id}/pay-profile`, { signal: controller.signal }).then(response => setValues({ ...initialValues(action.fields, response.data), profile_version: response.data.version })).catch(problem => { if (problem.status === 404) setValues(previous => ({ ...previous, profile_version: 0 })); else if (problem.name !== 'AbortError') setError(problem); }).finally(() => setBusy(false));
        return () => controller.abort();
    }, []);
    const change = async (field, value, selected) => {
        setValues(previous => ({ ...previous, [field.key]: value, ...(field.key === 'shift_id' ? { shift_version: selected?.version } : {}), ...(field.key === 'line_id' && action.method === 'PATCH' && selected ? initialValues(action.fields.filter(item => item.key !== 'line_id' && item.key !== 'reason'), selected) : {}), ...(field.key === 'staff_member_id' && action.method === 'PUT' ? initialValues(action.fields.filter(item => item.type === 'decimal'), record.lines?.find(line => String(line.staff_member_id) === String(value))?.calculation || {}) : {}) }));
        if (field.key !== 'payment_id' || !action.paymentShift) return;
        setValues(previous => ({ ...previous, shift_version: undefined })); setError(null); setBusy(true);
        try {
            const response = await request(`/shifts/${selected.shift_id}`);
            if (!['draft', 'reopened'].includes(response.data.status)) throw new Error('This payment belongs to a closed shift. Request a correction before voiding it.');
            setValues(previous => ({ ...previous, shift_version: response.data.version }));
        } catch (problem) { setError(problem); } finally { setBusy(false); }
    };
    async function submit(event) {
        event.preventDefault(); if (locked.current) return;
        setError(null);
        if (values.splits) {
            const units = value => { const [whole, fraction = ''] = String(value).split('.'); return BigInt(whole) * 1000n + BigInt(fraction.padEnd(3, '0')); };
            if (Object.values(values.splits).reduce((sum, value) => sum + units(value), 0n) !== units(values.quantity)) { setError(new Error('The channel quantities must add up to the total quantity.')); return; }
        }
        if (action.profile && values.profile_version === undefined) { setError(new Error('The pay profile could not be loaded. Close and try again.')); return; }
        if (action.paymentShift && values.shift_version === undefined) { setError(new Error('Select a payment with an open shift before continuing.')); return; }
        if (action.fields.some(field => field.key === 'shift_id') && values.shift_version === undefined) { setError(new Error('Select a payment shift so its current state can be reviewed.')); return; }
        locked.current = true; setBusy(true);
        try {
            const prepared = submission(action, values, record, key.current);
            if (action.download) { await download(prepared.path); close(); return; }
            let body = prepared.body;
            if (values.file) { body = new FormData(); for (const [name, value] of Object.entries(prepared.body)) body.append(name, value); }
            const response = await request(prepared.path, { method: action.method, body });
            if (action.reportExport) {
                setResult({ exportReady: response.data.id }); completed(false); return;
            }
            if (action.secret || action.method === 'GET') { setResult(response.data ?? response); if (action.method !== 'GET') completed(false); }
            else { completed(true); close(); }
        } catch (problem) { setError(problem); }
        finally { locked.current = false; setBusy(false); }
    }
    return <dialog className="modal" ref={dialog} aria-labelledby="action-title"><div className="modal-header"><div><span className="eyebrow">{action.method === 'GET' ? 'Review' : 'Record an action'}</span><h2 id="action-title">{action.title}</h2></div><button className="icon-button" aria-label="Close form" disabled={busy} onClick={close}><Icon name="close"/></button></div>
        <ErrorBox error={error}/>{result ? <div className="modal-body">{action.secret && <div className="notice">Share this temporary password securely with the user. It is displayed only for this response.</div>}{result.exportReady ? <><p>Your export is ready.</p><button className="button" onClick={async () => { try { await download(`/reports/${record.id}/exports/${result.exportReady}`); } catch (problem) { setError(problem); } }}>Download export</button></> : <DataView data={result}/>}<div className="modal-footer"><button className="button secondary" onClick={close}>Done</button></div></div>
        : <form onSubmit={submit}><div className="modal-body"><div className="form-grid">{fieldsFor(action, values).map(field => <Field key={field.key} field={field} value={values[field.key]} change={(value, selected) => change(field, value, selected)} record={record} disabled={busy}/>)}</div>{(action.confirm || action.danger) && <label className="confirm"><input type="checkbox" checked={confirmed} onChange={event => setConfirmed(event.target.checked)} required/>{action.confirm || 'I have reviewed this action and want to continue.'}</label>}{!action.fields.length && <p>{action.method === 'GET' ? 'Load the latest records.' : 'Run this action using the current record.'}</p>}</div><div className="modal-footer"><button className="button secondary" type="button" onClick={close} disabled={busy}>Cancel</button><button className={`button ${action.danger ? 'danger' : ''}`} disabled={busy || (!!(action.confirm || action.danger) && !confirmed)}>{busy ? 'Please wait…' : action.title}</button></div></form>}</dialog>;
}

function ReadPanel({ title, path, paginated = false }) {
    const [page, setPage] = useState(1), [revision, setRevision] = useState(0);
    const { loading, error, result } = useData(`${path}${paginated ? `?page=${page}&per_page=25` : ''}`, revision);
    return <section className="panel detail-section"><div className="section-heading"><h3>{title}</h3><button className="text-button" onClick={() => setRevision(value => value + 1)}>Reload</button></div>{loading ? <Loading/> : error ? <ErrorBox error={error}/> : <><DataView data={result.data ?? result}/>{Array.isArray(result.data) && <Pager {...pageData(result)} onPage={setPage}/>}</>}</section>;
}
function Charts({ id }) {
    const [type, setType] = useState('revenue'), [url, setUrl] = useState(null), [error, setError] = useState(null);
    useEffect(() => { const controller = new AbortController(); let image; setUrl(null); setError(null); request(`/reports/${id}/charts/${type}`, { binary: true, signal: controller.signal }).then(({ blob }) => { image = URL.createObjectURL(blob); setUrl(image); }).catch(problem => { if (problem.name !== 'AbortError') setError(problem); }); return () => { controller.abort(); if (image) URL.revokeObjectURL(image); }; }, [id, type]);
    return <section className="panel"><div className="section-heading"><h3>Report charts</h3><select aria-label="Chart type" value={type} onChange={event => setType(event.target.value)}>{['revenue', 'profit_loss', 'credit_debt', 'financing', 'payment_mix', 'comparison'].map(chart => <option key={chart} value={chart}>{label(chart)}</option>)}</select></div><ErrorBox error={error}/>{url ? <img className="report-chart" src={url} alt={`${label(type)} chart for report ${id}. Exact figures are in the report details below.`}/> : !error && <Loading/>}</section>;
}
function Detail({ module, row, role, back, listPath }) {
    const [revision, setRevision] = useState(0), [modal, setModal] = useState(null), [message, setMessage] = useState(''), [attachmentError, setAttachmentError] = useState(null);
    const { loading, error, result } = useData(module.inline ? listPath : `${module.path}/${row.id}`, revision);
    const record = module.inline ? (result?.data?.find(item => item.id === row.id) || row) : result?.data;
    return <><button className="back-link" onClick={back}>Back to {module.title.toLowerCase()}</button><div className="page-heading"><div><span className="eyebrow">{module.title} / Reference {row.id}</span><h1>{record?.name || record?.item || record?.description || (record?.business_date ? `${record.business_date} · ${label(record.period || '')}` : `${module.title} record`)}</h1></div><button className="button secondary" onClick={() => { setRevision(value => value + 1); setMessage(''); }}><Icon name="refresh"/> Reload</button></div>{message && <div className="success" role="status">{message}</div>}{loading ? <Loading/> : error ? <ErrorBox error={error}/> : record && <>
        <div className="action-bar">{module.actions?.filter(action => availableAction(action) && can(role, action.permission) && (!action.when || action.when(record))).map(action => <button key={action.title} className={`button ${action.danger ? 'subtle-danger' : 'secondary'}`} onClick={() => setModal(action)}>{action.title}</button>)}</div>
        {record.review_required && <div className="notice">This shift requires reconciliation review before the workflow can continue.</div>}{record.outdated && <div className="notice">Source records have changed. This archived report is outdated; refresh it to generate a new revision.</div>}
        {module.key === 'reports' && <Charts id={record.id}/>}
        <section className="panel"><DataView data={record}/></section>{!artifactsEnabled && <p className="notice">Uploads and file exports are deferred for this hosted demonstration. On-screen records remain available.</p>}
        {artifactsEnabled && module.key === 'invoices' && record.attachments?.length > 0 && <section className="panel"><h3>Invoice documents</h3><ErrorBox error={attachmentError}/>{record.attachments.map(file => <button key={file.id} className="button secondary" onClick={async () => { try { await download(`/invoices/${record.id}/attachments/${file.id}`); } catch (problem) { setAttachmentError(problem); } }}>Download document #{file.id}</button>)}</section>}
        {module.reads?.map(read => <ReadPanel key={`${read.path}-${revision}`} title={read.title} path={read.path.replace('{id}', record.id)} paginated={read.paginated}/>)}
        {modal && <ActionDialog action={modal} record={record} close={() => setModal(null)} completed={reload => { setMessage('Action completed successfully.'); if (reload) setRevision(value => value + 1); }}/>}</>}</>;
}
function ModulePage({ module, role }) {
    const [page, setPage] = useState(1), [filters, setFilters] = useState(module.initialFilters || (module.setup ? { status: 'active' } : {})), [draft, setDraft] = useState(filters), [revision, setRevision] = useState(0), [selected, setSelected] = useState(null), [modal, setModal] = useState(null), [message, setMessage] = useState('');
    const params = new URLSearchParams(Object.fromEntries(Object.entries({ ...filters, ...(module.singleton ? {} : { page, per_page: 25 }) }).filter(([, value]) => value !== '')));
    const { loading, error, result } = useData(`${module.path}${params.size ? '?'+params : ''}`, revision);
    const fields = module.setup ? [{ key: 'q', label: 'Search name', type: 'text', optional: true }, { key: 'status', label: 'Status', type: 'select', options: ['active', 'inactive', 'all'], optional: true }] : module.filters || [];
    if (selected) return <Detail module={module} row={selected} role={role} listPath={`${module.path}?${params}`} back={() => { setSelected(null); setRevision(value => value + 1); }}/>;
    return <><div className="page-heading"><div><span className="eyebrow">{module.group}</span><h1>{module.title}</h1><p>{module.subtitle}</p></div>{module.create && can(role, module.create.permission) && <button className="button" onClick={() => setModal(module.create)}><Icon name="plus"/>{module.create.title}</button>}</div>
        {message && <div className="success" role="status">{message}</div>}
        <div className="action-bar">{module.tools?.filter(tool => availableAction(tool) && can(role, tool.permission)).map(tool => <button key={tool.title} className="button secondary" onClick={() => setModal(tool)}>{tool.title}</button>)}</div>
        <section className="panel list-panel">{fields.length > 0 && <form className="filters" onSubmit={event => { event.preventDefault(); setFilters(draft); setPage(1); }}><div className="filter-fields">{fields.map(field => <Field key={field.key} field={{ ...field, optional: true }} value={draft[field.key] || ''} change={value => setDraft(previous => ({ ...previous, [field.key]: value }))} record={{}}/>)}</div><button className="button secondary" type="submit"><Icon name="search" size={16}/>Apply filters</button><button className="text-button" type="button" onClick={() => { setFilters(module.initialFilters || {}); setDraft(module.initialFilters || {}); setPage(1); }}>Reset</button></form>}
            <div className="section-heading table-heading"><h2>{module.singleton ? 'Current service status' : 'Records'}</h2><button className="icon-button" aria-label="Reload records" onClick={() => setRevision(value => value + 1)}><Icon name="refresh"/></button></div>{loading ? <Loading/> : error ? <ErrorBox error={error}/> : module.singleton ? <DataView data={result.data}/> : <><Table rows={pageData(result).rows} columns={module.columns} open={setSelected}/><Pager {...pageData(result)} onPage={setPage}/></>}
        </section>{modal && <ActionDialog action={modal} close={() => setModal(null)} completed={reload => { setMessage('Action completed successfully.'); if (reload) setRevision(value => value + 1); }}/>}</>;
}

function Home({ user, navigate }) {
    const technical = user.role === 'system_administrator';
    const tasks = technical ? ['operations/health', 'users', 'unlock-requests', 'operations/incidents'] : user.role === 'director' ? ['requisitions', 'payroll', 'reports', 'shifts'] : ['shifts', 'requisitions', 'payroll', 'reports'];
    return <><div className="page-heading"><div><span className="eyebrow">Your workspace</span><h1>{technical ? 'System overview' : 'Hospital overview'}</h1><p>Welcome, {user.name}. Here’s where to pick up your work.</p></div><span className="date-chip"><Icon name="clock"/>{new Intl.DateTimeFormat('en-GB', { timeZone: 'Africa/Kampala', day: 'numeric', month: 'long', year: 'numeric' }).format(new Date())}</span></div>
        <section className="welcome-banner"><div><span className="eyebrow">PALACE FINANCIAL MANAGEMENT</span><h2>{technical ? 'A secure, reliable system.' : user.role === 'director' ? 'Clear records. Confident decisions.' : 'Every shift, accounted for.'}</h2><p>{technical ? 'Manage access and monitor service health in your dedicated technical workspace.' : user.role === 'director' ? 'Review submitted requests, approve payroll and follow the hospital’s financial performance.' : 'From daily collections to monthly payroll, keep hospital finances accurate and up to date.'}</p><button className="button light" onClick={() => navigate(tasks[0])}>{technical ? 'Check system health' : user.role === 'director' ? 'Review requisitions' : 'Open shift workspace'}</button></div><div className="banner-emblem" aria-hidden="true"><Icon name={technical ? 'shield' : 'chart'} size={100}/></div></section>
        <div className="section-heading"><h2>Quick access</h2><span className="muted">{label(user.role)} workspace</span></div><div className="quick-grid">{tasks.map((key, index) => { const item = modules.find(module => module.key === key); return <button className="quick-card" key={key} onClick={() => navigate(key)}><span className={`quick-icon tone-${index}`}><Icon name={['clock', 'file', 'users', 'chart'][index]} size={24}/></span><h3>{item.title}</h3><p>{item.subtitle}</p><span className="text-link">Open workspace</span></button>; })}</div>
        <section className="panel guidance"><Icon name="shield" size={28}/><div><h3>{technical ? 'Keep access separate from financial work' : 'A consistent record from entry to approval'}</h3><p>{technical ? 'Technical screens show operational metadata. Financial records are available only to authorised hospital roles.' : 'The Administrator records transactions. A Director reviews approvals. Closed shifts and approved payroll feed your reports.'}</p></div></section>
    </>;
}
function Login({ authenticated, notice }) {
    const [step, setStep] = useState('login'), [challenge, setChallenge] = useState(null), [busy, setBusy] = useState(false), [error, setError] = useState(null), [message, setMessage] = useState(notice), [deadline, setDeadline] = useState(null), [remaining, setRemaining] = useState(0), [resendAt, setResendAt] = useState(0), [now, setNow] = useState(Date.now());
    const lock = useRef(false);
    useEffect(() => { const timer = setInterval(() => setNow(Date.now()), 1000); return () => clearInterval(timer); }, []);
    useEffect(() => setRemaining(deadline ? Math.max(0, Math.ceil((deadline - now) / 1000)) : 0), [deadline, now]);
    const reset = () => { setStep('login'); setChallenge(null); setDeadline(null); setError(null); setMessage(''); };
    async function submit(event) {
        event.preventDefault(); if (lock.current) return; lock.current = true; setBusy(true); setError(null);
        const form = event.currentTarget, values = Object.fromEntries(new FormData(form));
        const path = { login: 'login', setup: 'setup', verify_otp: 'otp/verify', set_new_password: 'password/reset' }[step];
        try {
            const response = await request(`/auth/${path}`, { method: 'POST', body: { ...values, ...(challenge ? { challenge_token: challenge } : {}) }, authenticated: false });
            const data = response.data; form.reset();
            if (data.token) { authenticated(data); return; }
            if (data.challenge_token) setChallenge(data.challenge_token);
            setStep(data.next_step); setDeadline(Date.now() + data.expires_in_seconds * 1000); setResendAt(Date.now() + 60000); setMessage(data.next_step === 'verify_otp' ? 'A verification code has been sent to your email.' : '');
        } catch (problem) { setError(problem); } finally { lock.current = false; setBusy(false); }
    }
    async function resend() { if (lock.current) return; lock.current = true; setBusy(true); setError(null); try { const response = await request('/auth/otp/resend', { method: 'POST', body: { challenge_token: challenge }, authenticated: false }); setDeadline(Date.now() + response.data.expires_in_seconds * 1000); setResendAt(Date.now() + 60000); setMessage('A new code has been sent. Use the latest code.'); } catch (problem) { setError(problem); } finally { lock.current = false; setBusy(false); } }
    const headings = { login: ['Welcome back', 'Sign in to your hospital workspace.'], setup: ['Set up your account', 'Choose your password and email, then verify your email address.'], verify_otp: ['Check your email', 'Enter the six-digit verification code to continue.'], set_new_password: ['Choose a new password', 'Your email is verified. Set your replacement password.'] };
    return <main className="login-page"><section className="login-story"><Brand/><div><span className="eyebrow">PALACE FINANCIAL MANAGEMENT SYSTEM</span><h1>Good care starts<br/>with a strong<br/><em>foundation.</em></h1><p>One secure workspace for the people<br/>who keep our hospital moving.</p><div className="login-points"><span><Icon name="check"/> Accurate daily records</span><span><Icon name="check"/> Accountable approvals</span><span><Icon name="check"/> Clear financial insight</span></div></div><footer>Palace Medical Centre <span>Kampala time · UGX</span></footer></section><section className="login-main"><div className="login-card"><div className="login-symbol"><Icon name="shield" size={26}/></div><h2>{headings[step][0]}</h2><p className="login-description">{headings[step][1]}</p>{message && <div className="notice" role="status">{message}</div>}<ErrorBox error={error}/>{deadline && remaining === 0 && <div className="error-box">This verification step has expired. Start again to request a new challenge.</div>}<form key={step} onSubmit={submit}>
        {step === 'login' && <><label htmlFor="username">Username</label><input id="username" name="username" autoComplete="username" autoFocus required placeholder="Your username"/><label htmlFor="password">Password</label><input id="password" name="password" type="password" autoComplete="current-password" required placeholder="Your password"/></>}
        {step === 'setup' && <><label htmlFor="email">Email address</label><input id="email" name="email" type="email" autoComplete="email" required autoFocus/></>}
        {['setup', 'set_new_password'].includes(step) && <><label htmlFor="new-password">New password</label><input id="new-password" name="password" type="password" autoComplete="new-password" minLength={12} maxLength={72} required/><small>At least 12 characters. Choose a different password from your temporary password.</small><label htmlFor="confirm-password">Confirm new password</label><input id="confirm-password" name="password_confirmation" type="password" autoComplete="new-password" minLength={12} maxLength={72} required/></>}
        {step === 'verify_otp' && <><label htmlFor="otp">Verification code</label><input className="otp-input" id="otp" name="otp" inputMode="numeric" autoComplete="one-time-code" pattern="[0-9]{6}" maxLength={6} autoFocus required placeholder="000000"/><small>{remaining > 0 ? `Code expires in ${Math.floor(remaining / 60)}:${String(remaining % 60).padStart(2, '0')}` : 'Code expired'}</small></>}
        <button className="button login-submit" disabled={busy || (!!deadline && remaining === 0)}>{busy ? 'Please wait…' : step === 'login' ? 'Sign in' : step === 'verify_otp' ? 'Verify code' : 'Save and continue'}</button></form>
        {step === 'verify_otp' && <button className="text-button resend" disabled={busy || now < resendAt || remaining === 0} onClick={resend}>{now < resendAt ? `Resend code in ${Math.ceil((resendAt - now) / 1000)}s` : 'Resend verification code'}</button>}
        {step !== 'login' ? <button className="text-button" disabled={busy} onClick={reset}>Start again</button> : <p className="access-help">Forgot your password? Contact your System Administrator for a temporary replacement.</p>}
        <div className="login-footnote"><Icon name="shield" size={16}/> Your account is protected with email verification.</div></div><footer>Palace Medical Centre · Financial Management</footer></section></main>;
}
function App() {
    const [auth, setAuth] = useState(null), [notice, setNotice] = useState(''), [route, setRoute] = useState(location.hash.slice(1) || 'home'), [menu, setMenu] = useState(false), [logoutError, setLogoutError] = useState(null), [loggingOut, setLoggingOut] = useState(false);
    const clear = message => { session(null); setAuth(null); setNotice(message); setRoute('home'); history.replaceState(null, '', location.pathname); };
    useEffect(() => { const update = () => { setRoute(location.hash.slice(1) || 'home'); setMenu(false); }; addEventListener('hashchange', update); return () => removeEventListener('hashchange', update); }, []);
    useEffect(() => { if (!auth) return; const timer = setTimeout(() => clear('Your session has expired. Please sign in again.'), Math.max(0, new Date(auth.expires_at).getTime() - Date.now())); return () => clearTimeout(timer); }, [auth]);
    const authenticate = data => { session(data.token, () => clear('Your session has ended. Please sign in again.')); setAuth({ user: data.user, expires_at: data.expires_at }); setNotice(''); setLogoutError(null); };
    const navigate = key => { location.hash = key; setMenu(false); };
    async function logout() { setLoggingOut(true); setLogoutError(null); try { await request('/auth/logout', { method: 'POST' }); clear('You have signed out.'); } catch (problem) { if (problem.status !== 401) clear('Signed out on this device. The server could not confirm session revocation; the previous session will expire automatically.'); } finally { setLoggingOut(false); } }
    if (!auth) return <Login authenticated={authenticate} notice={notice}/>;
    const visible = modules.filter(module => can(auth.user.role, module.permission)), active = visible.find(module => module.key === route);
    return <div className="app-shell"><a className="skip-link" href="#main-content" onClick={event => { event.preventDefault(); document.getElementById('main-content').focus(); }}>Skip to main content</a>{menu && <button className="sidebar-scrim" aria-label="Close navigation" onClick={() => setMenu(false)}/>}<aside className={`sidebar ${menu ? 'is-open' : ''}`}><Brand/><div className="workspace-tag">Financial Management</div><nav aria-label="Main navigation"><button className={`nav-item ${route === 'home' ? 'active' : ''}`} onClick={() => navigate('home')}><Icon name="grid"/>Overview</button>{[...new Set(visible.map(module => module.group))].map(group => <div className="nav-group" key={group}><h2>{group}</h2>{visible.filter(module => module.group === group).map(module => <button key={module.key} className={`nav-item ${route === module.key ? 'active' : ''}`} aria-current={route === module.key ? 'page' : undefined} onClick={() => navigate(module.key)}><Icon name={group === 'System operations' ? 'shield' : module.key === 'staff' || module.key === 'users' ? 'users' : module.key === 'reports' ? 'chart' : 'file'} size={18}/>{module.title}</button>)}</div>)}</nav><div className="sidebar-bottom"><span className="avatar">{auth.user.name?.slice(0, 1)}</span><div><strong>{auth.user.name}</strong><small>{label(auth.user.role)}</small></div></div></aside>
        <div className="workspace"><header className="topbar"><div className="topbar-start"><button className="icon-button mobile-menu" aria-label="Open navigation" onClick={() => setMenu(true)}><Icon name="menu"/></button><span>Palace Medical Centre <span className="topbar-divider">/</span> <strong>{active?.title || 'Overview'}</strong></span></div><div className="topbar-actions"><span className="secure-label"><Icon name="shield" size={16}/>Verified session</span><button className="button secondary small" disabled={loggingOut} onClick={logout}><Icon name="logout" size={16}/>{loggingOut ? 'Signing out…' : 'Sign out'}</button></div></header><main id="main-content" tabIndex={-1}><ErrorBox error={logoutError}/>{route === 'home' ? <Home user={auth.user} navigate={navigate}/> : active ? <ModulePage key={active.key} module={active} role={auth.user.role}/> : <Empty text="Workspace unavailable" hint="Choose an available workspace from the navigation."/>}</main><footer className="app-footer"><span>Palace Financial Management System</span><span>Amounts in UGX · Africa/Kampala</span></footer></div></div>;
}
class AppBoundary extends React.Component {
    state = { failed: false };
    static getDerivedStateFromError() { return { failed: true }; }
    componentDidCatch() { request('/operations/client-events', { method: 'POST', body: { code: 'render_failed', component: 'app' } }).catch(() => {}); }
    render() { return this.state.failed ? <main className="fatal"><h1>This page could not be displayed</h1><p>Reload and sign in again. Before repeating a payment, check whether it was recorded.</p><button className="button" onClick={() => location.reload()}>Reload application</button></main> : this.props.children; }
}
createRoot(document.getElementById('root')).render(<AppBoundary><App/></AppBoundary>);
