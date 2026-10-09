import React, { useEffect, useState } from 'react';
import { apps, findings } from './data/seed.js';
import { filterItems, materialize, resetItem, STORAGE_KEY, updateItem } from './model.js';
import { importPlan, readPlan, savePlan } from './storage.js';
import { appDescriptions, nextFor, summaryFor, titleFor } from './presentation.js';
import Navigation from './components/Navigation.jsx';
import Toolbar from './components/Toolbar.jsx';
import Board, { ItemList } from './components/Board.jsx';
import Details from './components/Details.jsx';
import Evidence from './components/Evidence.jsx';
import Transfer from './components/Transfer.jsx';
import Help from './components/Help.jsx';
import Icon from './components/Icon.jsx';
export default function App() {
  const [saved, setSaved] = useState(() => readPlan());
  const [filters, setFilters] = useState({ app: '', query: '', priority: '', status: '', owner: '' });
  const [view, setView] = useState('board'), [panel, setPanel] = useState(null), [message, setMessage] = useState('');
  const items = materialize(saved.plan);
  const query = filters.query.trim().toLowerCase();
  const filtered = filterItems(items, { ...filters, query: '' }).filter(item => !query || [item.id, item.title, item.outcome, item.owner, item.next, item.notes, titleFor(item), summaryFor(item), nextFor(item), ...item.dependencies].join(' ').toLowerCase().includes(query));
  const owners = [...new Set(items.map(item => item.owner))].filter(Boolean).sort();
  const selectedApp = apps.find(app => app.id === filters.app);
  const hasFollowup = findings.some(finding => finding.id === 'WB-007');
  useEffect(() => {
    const sync = event => { if (event.key === STORAGE_KEY || event.key === null) { setSaved(readPlan()); setMessage('Your plan changed in another tab. Close and reopen a task to see the latest version.'); } };
    window.addEventListener('storage', sync); return () => window.removeEventListener('storage', sync);
  }, []);
  useEffect(() => { if (message) { const timer = setTimeout(() => setMessage(''), 6500); return () => clearTimeout(timer); } }, [message]);
  const open = item => setPanel({ type: 'item', item, revision: saved.plan.revision, plan: saved.plan });
  const transfer = () => setPanel({ type: 'transfer', raw: saved.raw, plan: saved.plan });
  function create(app = filters.app || 'milepost') { setPanel({ type: 'item', revision: saved.plan.revision, plan: saved.plan, isNew: true, item: { id: `LOCAL-${crypto.randomUUID()}`, app, title: '', outcome: '', priority: 'P2', status: 'Planned', owner: 'Unassigned', dependencies: [], next: '', notes: '', relatedApps: [], custom: true } }); }
  function accepted(plan, text) { setSaved({ plan, error: '', raw: JSON.stringify(plan) }); setPanel(null); setMessage(text); }
  async function save(draft) { const plan = await savePlan(updateItem(panel.plan, panel.item.id, draft), panel.revision); accepted(plan, 'Saved in this browser. Test results stay unchanged.'); }
  async function reset(id) { const plan = await savePlan(resetItem(panel.plan, id), panel.revision); accepted(plan, 'Your edits were reset to the starting plan.'); }
  async function restore(incoming, raw) { const action = () => importPlan(incoming, raw); const plan = await (navigator.locks ? navigator.locks.request(STORAGE_KEY, action) : action()); accepted(plan, 'Your saved plan is loaded. Original requests and test results stay unchanged.'); }
  return <><a className="skip-link" href="#main">Skip to tasks</a><header className="topbar"><span className="wordmark">8 West <span>/ IT 365</span></span><span className="preview-label">Private work board</span></header><div className="app-shell"><Navigation selected={filters.app} onSelect={app => setFilters(previous => ({ ...previous, app }))} onEvidence={() => setPanel({ type: 'evidence' })} onTransfer={transfer} onHelp={() => setPanel({ type: 'help' })} storageError={saved.error} /><main id="main" tabIndex={-1}><div className="page-heading"><div><h1>{selectedApp ? selectedApp.name : 'All tasks'}</h1><p>{selectedApp ? appDescriptions[selectedApp.id] : 'Plan the work across your four apps.'}</p></div><div className="page-actions"><div className="view-switch" aria-label="Task layout"><button aria-label="Board view" aria-pressed={view === 'board'} onClick={() => setView('board')}><Icon name="board" size={16} /><span>Board</span></button><button aria-label="List view" aria-pressed={view === 'list'} onClick={() => setView('list')}><Icon name="list" size={16} /><span>List</span></button></div><button className="button primary" onClick={() => create()}><Icon name="plus" />Add task</button></div></div><button className="acceptance-banner" onClick={() => setPanel({ type: 'evidence' })}><Icon name="info" size={21} /><span><strong>{hasFollowup ? 'Cleanup worked. Browser and Notepad need follow-up.' : 'Laptop testing is still open.'}</strong><small>Saved test reports · Read results</small></span></button><div className="board-explainer"><span><strong>Original request</strong> = one of the first 13 tasks. <strong>Added by you</strong> = a task you created. Edits to both stay in this browser.</span><button className="text-button" onClick={() => setPanel({ type: 'help' })}>How this works</button></div>{saved.error && <div role="alert" className="error-message">{saved.error} Use Save or load a file to recover your data.</div>}<Toolbar filters={filters} setFilters={setFilters} owners={owners} count={filtered.length} total={items.length} />{view === 'board' ? <Board items={filtered} appFilter={filters.app} onOpen={open} onCreate={create} /> : <ItemList items={filtered} onOpen={open} />}<footer className="main-footer"><span>Progress is your plan. Test results record what happened.</span><button className="text-button" onClick={() => setPanel({ type: 'evidence' })}>Read test results</button></footer></main></div>{message && <div className="toast" role="status">{message}</div>}{panel?.type === 'item' && <Details key={panel.item.id} item={panel.item} items={items} isNew={panel.isNew} onClose={() => setPanel(null)} onSave={save} onReset={reset} onOpen={open} />}{panel?.type === 'evidence' && <Evidence onClose={() => setPanel(null)} />}{panel?.type === 'transfer' && <Transfer plan={panel.plan} raw={panel.raw} onClose={() => setPanel(null)} onImport={restore} />}{panel?.type === 'help' && <Help onClose={() => setPanel(null)} onTransfer={transfer} />}</>;
}
