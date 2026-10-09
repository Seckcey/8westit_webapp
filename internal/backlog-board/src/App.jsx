import React, { useEffect, useRef, useState } from 'react';
import { apps, findings } from './data/seed.js';
import { emptyPlan, filterItems, materialize, resetItem, updateItem, validatePlan } from './model.js';
import { downloadJson, readPlan } from './storage.js';
import { loadShared, readPending, rememberPending, saveShared } from './shared.js';
import { appDescriptions, nextFor, summaryFor, titleFor } from './presentation.js';
import Navigation from './components/Navigation.jsx';
import Toolbar from './components/Toolbar.jsx';
import Board, { ItemList } from './components/Board.jsx';
import Details from './components/Details.jsx';
import Evidence from './components/Evidence.jsx';
import Transfer from './components/Transfer.jsx';
import Conflict from './components/Conflict.jsx';
import Help from './components/Help.jsx';
import Calendar from './components/Calendar.jsx';
import Icon from './components/Icon.jsx';

export default function App() {
  const [saved, setSaved] = useState(null), [legacy] = useState(() => readPlan());
  const [recovery, setRecovery] = useState(() => readPending());
  const [error, setError] = useState(''), [loading, setLoading] = useState(true), [saving, setSaving] = useState(false);
  const [filters, setFilters] = useState({ app: '', query: '', priority: '', status: '', owner: '' });
  const [view, setView] = useState('board'), [panel, setPanel] = useState(null), [message, setMessage] = useState('');
  const version = useRef(0), sending = useRef(false), pending = useRef(recovery.value);
  const items = materialize(saved?.plan || emptyPlan());
  const query = filters.query.trim().toLowerCase();
  const filtered = filterItems(items, { ...filters, query: '' }).filter(item => !query || [item.id, item.title, item.outcome, item.owner, item.next, item.notes, item.myTests?.notes, titleFor(item), summaryFor(item), nextFor(item), ...item.dependencies].join(' ').toLowerCase().includes(query));
  const owners = [...new Set(items.map(item => item.owner))].filter(Boolean).sort();
  const selectedApp = apps.find(app => app.id === filters.app);
  const hasFollowup = findings.some(finding => finding.id === 'WB-007');

  async function refresh() {
    if (sending.current) return;
    const requestVersion = ++version.current; setLoading(true);
    try { const data = await loadShared(); if (requestVersion === version.current) { setSaved(data); setError(''); } }
    catch (failure) { if (requestVersion === version.current) setError(failure.message); }
    finally { if (requestVersion === version.current) setLoading(false); }
  }
  useEffect(() => {
    void refresh();
    const focus = () => { if (document.visibilityState === 'visible') void refresh(); };
    window.addEventListener('focus', focus);
    return () => { version.current++; window.removeEventListener('focus', focus); };
  }, []);
  useEffect(() => { if (message) { const timer = setTimeout(() => setMessage(''), 6500); return () => clearTimeout(timer); } }, [message]);
  function keepRecovery(value) { pending.current = value; const warning = rememberPending(value); const retained = warning ? readPending() : null; setRecovery({ value, raw: retained?.raw || (value ? JSON.stringify(value) : null), error: warning }); }
  const open = item => saved && setPanel({ type: 'item', item, account: saved.account, plan: saved.plan });
  const transfer = () => saved && setPanel({ type: 'transfer', account: saved.account, plan: saved.plan, imports: saved.imports });
  function create(app = filters.app || 'milepost') {
    if (!saved) return;
    setPanel({ type: 'item', account: saved.account, plan: saved.plan, isNew: true, item: { id: `LOCAL-${crypto.randomUUID()}`, app, title: '', outcome: '', priority: 'P2', status: 'Planned', owner: 'Unassigned', dependencies: [], next: '', notes: '', scheduledDate: '', relatedApps: [], custom: true } });
  }
  async function transmit(operation) {
    if (sending.current) throw new Error('A save is already being checked.');
    if (!saved || operation.request.account !== saved.account) { const message = 'This draft belongs to a different account. Sign back in to that account or download the draft.'; setError(message); throw new Error(message); }
    sending.current = true; setSaving(true); setError(''); version.current++; setLoading(false);
    try {
      const data = await saveShared(operation.request);
      setSaved(data); keepRecovery(null); setPanel(null); setMessage(data.receipt.replayed ? 'The earlier save was confirmed. The latest shared plan is shown.' : 'Saved to your shared board.');
    } catch (failure) {
      if (['conflict', 'already_imported'].includes(failure.code) && failure.response?.plan) {
        const latest = { ...failure.response, plan: validatePlan(failure.response.plan) };
        setSaved(latest); keepRecovery(null);
        if (failure.code === 'already_imported') { setPanel(null); setMessage(failure.message); return; }
        if (operation.importSource) setPanel({ type: 'transfer', account: latest.account, plan: latest.plan, imports: latest.imports, initialIncoming: operation.importSource });
        else setPanel({ type: 'conflict', account: latest.account, base: operation.base, desired: operation.request.plan, current: latest.plan });
        setMessage('The plan changed. Review the latest differences; your input is retained.');
        return;
      }
      if (failure.code === 'invalid') keepRecovery(null);
      setError(failure.message); throw failure;
    } finally { sending.current = false; setSaving(false); }
  }
  async function commit(plan, base, extra = {}, importSource) {
    if (!saved) throw new Error('Load the shared plan before saving.');
    if (panel?.account !== saved.account) throw new Error('The signed-in account changed. Keep your draft and return to the original account.');
    if (pending.current) throw new Error('Check the earlier save first so its result is known. Your current edit remains in this form.');
    const operation = { base, importSource, request: { account: saved.account, operationId: crypto.randomUUID(), expectedRevision: base.revision, plan, ...extra } };
    keepRecovery(operation); await transmit(operation);
  }
  const save = draft => commit(updateItem(panel.plan, panel.item.id, draft), panel.plan);
  const reset = id => commit(resetItem(panel.plan, id), panel.plan);
  const restore = (plan, importDigest, importMapping, importSource) => commit(plan, panel.plan, { importDigest, importMapping }, importSource);
  const status = saving ? 'Saving…' : loading ? 'Loading shared plan…' : error ? 'Shared saving needs attention' : saved?.plan.updatedAt ? `Shared plan saved ${new Date(saved.plan.updatedAt).toLocaleString()}` : 'Shared board ready';

  return <><a className="skip-link" href="#main">Skip to tasks</a><header className="topbar"><span className="wordmark">8 West <span>/ IT 365</span></span><span className="preview-label">Private work board</span></header><div className="app-shell"><Navigation selected={filters.app} onSelect={app => setFilters(previous => ({ ...previous, app }))} onEvidence={() => setPanel({ type: 'evidence' })} onTransfer={transfer} onHelp={() => setPanel({ type: 'help' })} storageError={error} storageStatus={status} /><main id="main" tabIndex={-1}>
    <div className="page-heading"><div><h1>{selectedApp ? selectedApp.name : 'All tasks'}</h1><p>{selectedApp ? appDescriptions[selectedApp.id] : 'Plan the work across your four apps.'}</p></div><div className="page-actions"><div className="view-switch" aria-label="Task layout"><button aria-label="Board view" aria-pressed={view === 'board'} onClick={() => setView('board')}><Icon name="board" size={16} /><span>Board</span></button><button aria-label="List view" aria-pressed={view === 'list'} onClick={() => setView('list')}><Icon name="list" size={16} /><span>List</span></button><button aria-label="Calendar view" aria-pressed={view === 'calendar'} onClick={() => setView('calendar')}><Icon name="calendar" size={16} /><span>Calendar</span></button></div><button className="button primary" disabled={!saved} onClick={() => create()}><Icon name="plus" />Add task</button></div></div>
    <div className="sync-status"><span role="status">{status}</span><button className="text-button" disabled={loading || saving} onClick={refresh}>Refresh shared plan</button></div>
    {error && <div role="alert" className="error-message">{error}</div>}
    {recovery.error && <p role="alert" className="error-message">{recovery.error}</p>}
    {recovery.value && <section className="recovery-panel"><strong>A save needs checking</strong><p>Your pending draft is retained in this tab. Checking repeats the same save safely, without creating another task.</p><button className="button secondary" disabled={saving || !saved} onClick={() => void transmit(recovery.value).catch(() => {})}>Check this save</button><button className="text-button" onClick={() => downloadJson(recovery.value.request?.plan || recovery.raw, 'it365-backlog-unsaved-draft.json')}>Download pending draft</button></section>}
    {!recovery.value && recovery.raw && <button className="text-button" onClick={() => downloadJson(recovery.raw, 'it365-backlog-recovery-data.json')}>Download unreadable recovery data</button>}
    {saved && <><button className="acceptance-banner" onClick={() => setPanel({ type: 'evidence' })}><Icon name="info" size={21} /><span><strong>{hasFollowup ? 'Cleanup worked. Browser and Notepad need follow-up.' : 'Laptop testing is still open.'}</strong><small>Saved test reports · Read results</small></span></button><div className="board-explainer"><span><strong>Original request</strong> = one of the first 13 tasks. <strong>Added by you</strong> = a task you created. Both save to your shared board.</span><button className="text-button" onClick={() => setPanel({ type: 'help' })}>How this works</button></div>{legacy.raw && <div className="legacy-notice">An older plan is still stored in this browser. <button className="text-button" onClick={transfer}>Review older plan</button></div>}<Toolbar filters={filters} setFilters={setFilters} owners={owners} count={filtered.length} total={items.length} />{view === 'board' ? <Board items={filtered} appFilter={filters.app} onOpen={open} onCreate={create} /> : view === 'calendar' ? <Calendar items={filtered} onOpen={open} /> : <ItemList items={filtered} onOpen={open} />}<footer className="main-footer"><span>Progress is your plan. Test results record what happened.</span><button className="text-button" onClick={() => setPanel({ type: 'evidence' })}>Read test results</button></footer></>}
    </main></div>{message && <div className="toast" role="status">{message}</div>}{panel?.type === 'item' && <Details key={panel.item.id} item={panel.item} items={items} isNew={panel.isNew} onClose={() => setPanel(null)} onSave={save} onReset={reset} onOpen={open} />}{panel?.type === 'evidence' && <Evidence onClose={() => setPanel(null)} />}{panel?.type === 'transfer' && <Transfer key={panel.plan.revision} plan={panel.plan} legacy={legacy} imports={panel.imports} initialIncoming={panel.initialIncoming} onClose={() => setPanel(null)} onImport={restore} />}{panel?.type === 'conflict' && <Conflict key={panel.current.revision} base={panel.base} desired={panel.desired} current={panel.current} onClose={() => setPanel(null)} onSave={plan => commit(plan, panel.current)} />}{panel?.type === 'help' && <Help onClose={() => setPanel(null)} onTransfer={transfer} />}</>;
}
