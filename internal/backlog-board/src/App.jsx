import React, { useEffect, useState } from 'react';
import { apps, checkpoint } from './data/seed.js';
import { filterItems, materialize, resetItem, STORAGE_KEY, updateItem } from './model.js';
import { importPlan, readPlan, savePlan } from './storage.js';
import Navigation from './components/Navigation.jsx';
import Toolbar from './components/Toolbar.jsx';
import Board, { ItemList } from './components/Board.jsx';
import Details from './components/Details.jsx';
import Evidence from './components/Evidence.jsx';
import Transfer from './components/Transfer.jsx';
import Icon from './components/Icon.jsx';

export default function App() {
  const [saved, setSaved] = useState(() => readPlan());
  const [filters, setFilters] = useState({ app: '', query: '', priority: '', status: '', owner: '' });
  const [view, setView] = useState('board');
  const [panel, setPanel] = useState(null);
  const [message, setMessage] = useState('');
  const items = materialize(saved.plan);
  const filtered = filterItems(items, filters);
  const owners = [...new Set(items.map(item => item.owner))].filter(Boolean).sort();
  const selectedApp = apps.find(app => app.id === filters.app);

  useEffect(() => {
    const sync = event => { if (event.key === STORAGE_KEY || event.key === null) { setSaved(readPlan()); setMessage('Planning changed in another tab. Reopen an open item before editing.'); } };
    window.addEventListener('storage', sync);
    return () => window.removeEventListener('storage', sync);
  }, []);
  useEffect(() => { if (message) { const timer = setTimeout(() => setMessage(''), 6500); return () => clearTimeout(timer); } }, [message]);

  const open = item => setPanel({ type: 'item', item, revision: saved.plan.revision, plan: saved.plan });
  function create(app = filters.app || 'milepost') {
    setPanel({ type: 'item', revision: saved.plan.revision, plan: saved.plan, isNew: true, item: { id: `LOCAL-${crypto.randomUUID()}`, app, title: '', outcome: '', priority: 'P2', status: 'Planned', owner: 'Unassigned', dependencies: [], next: '', notes: '', relatedApps: [], custom: true } });
  }
  function accepted(plan, text) { setSaved({ plan, error: '', raw: JSON.stringify(plan) }); setPanel(null); setMessage(text); }
  async function save(draft) { const plan = await savePlan(updateItem(panel.plan, panel.item.id, draft), panel.revision); accepted(plan, 'Planning saved in this browser. Source evidence is unchanged.'); }
  async function reset(id) { const plan = await savePlan(resetItem(panel.plan, id), panel.revision); accepted(plan, 'Source planning restored for this item.'); }
  async function restore(incoming, raw) {
    const action = () => importPlan(incoming, raw);
    const plan = await (navigator.locks ? navigator.locks.request(STORAGE_KEY, action) : action());
    accepted(plan, 'Planning imported. All source requests and evidence are unchanged.');
  }

  return <>
    <a className="skip-link" href="#main">Skip to backlog</a>
    <header className="topbar"><span className="wordmark">8 West <span>/ IT 365</span></span><span className="preview-label"><span />Internal preview</span></header>
    <div className="app-shell">
      <Navigation selected={filters.app} onSelect={app => setFilters(previous => ({ ...previous, app }))} onEvidence={() => setPanel({ type: 'evidence' })} onTransfer={() => setPanel({ type: 'transfer', raw: saved.raw, plan: saved.plan })} storageError={saved.error} />
      <main id="main" tabIndex={-1}>
        <div className="page-heading"><div><h1>{selectedApp ? selectedApp.name : 'Suite backlog'}</h1><p>{selectedApp ? `${selectedApp.purpose} · owned work and shared dependencies` : 'Four apps. One clear next step.'}</p></div><div className="page-actions"><div className="view-switch" aria-label="Backlog layout"><button aria-label="Board view" aria-pressed={view === 'board'} onClick={() => setView('board')}><Icon name="board" size={16} /><span>Board</span></button><button aria-label="List view" aria-pressed={view === 'list'} onClick={() => setView('list')}><Icon name="list" size={16} /><span>List</span></button></div><button className="button primary" onClick={() => create()}><Icon name="plus" />New item</button></div></div>
        <button className="acceptance-banner" onClick={() => setPanel({ type: 'evidence' })}><Icon name="info" size={21} /><span><strong>Acceptance is still open.</strong> {checkpoint.summary}<small>Checkpoint: {checkpoint.label} · View evidence</small></span><Icon name="arrow" size={17} /></button>
        {saved.error && <div role="alert" className="error-message">{saved.error} Use Export / Import to download saved data or restore a valid plan.</div>}
        <Toolbar filters={filters} setFilters={setFilters} owners={owners} count={filtered.length} total={items.length} />
        {view === 'board' ? <Board items={filtered} appFilter={filters.app} onOpen={open} onCreate={create} /> : <ItemList items={filtered} onOpen={open} />}
        <footer className="main-footer"><span>13 original requests preserved · source snapshot Oct 8, 2026</span><button className="text-button" onClick={() => setPanel({ type: 'evidence' })}>Sources & acceptance boundaries<Icon name="arrow" size={13} /></button></footer>
      </main>
    </div>
    {message && <div className="toast" role="status"><Icon name="check" size={17} />{message}</div>}
    {panel?.type === 'item' && <Details key={panel.item.id} item={panel.item} items={items} isNew={panel.isNew} onClose={() => setPanel(null)} onSave={save} onReset={reset} onOpen={open} />}
    {panel?.type === 'evidence' && <Evidence onClose={() => setPanel(null)} />}
    {panel?.type === 'transfer' && <Transfer plan={panel.plan} raw={panel.raw} onClose={() => setPanel(null)} onImport={restore} />}
  </>;
}
