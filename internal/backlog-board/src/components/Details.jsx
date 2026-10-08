import React, { useState } from 'react';
import { apps, statuses, priorities, priorityNames, seedItems, sourceBase } from '../data/seed.js';
import { Findings } from './Evidence.jsx';
import Dialog from './Dialog.jsx';
import Icon from './Icon.jsx';

export default function Details({ item, items, onClose, onSave, onReset, onOpen, isNew }) {
  const [draft, setDraft] = useState(() => ({ ...item, dependencies: [...item.dependencies] }));
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const source = seedItems.find(value => value.id === item.id);
  const change = (key, value) => setDraft(previous => ({ ...previous, [key]: value }));
  async function submit(event) {
    event.preventDefault();
    setBusy(true); setError('');
    try { await onSave(draft); } catch (failure) { setError(failure.message); } finally { setBusy(false); }
  }
  async function reset() {
    setBusy(true); setError('');
    try { await onReset(item.id); } catch (failure) { setError(failure.message); } finally { setBusy(false); }
  }
  return <Dialog title={isNew ? 'New local item' : item.custom ? 'Local planning item' : item.id} onClose={onClose}>
    <form onSubmit={submit} className="detail-form">
      <div className="drawer-body">
        <h2>{isNew ? 'Add verified work' : item.title}</h2>
        {item.custom ? <><label>Title<input required maxLength={160} value={draft.title} onChange={event => change('title', event.target.value)} /></label><label>App<select aria-label="App" value={draft.app} onChange={event => change('app', event.target.value)}>{apps.map(app => <option key={app.id} value={app.id}>{app.name}</option>)}</select></label><label>Requested outcome<textarea required maxLength={2000} rows={3} value={draft.outcome} onChange={event => change('outcome', event.target.value)} /></label><p className="muted">This is a local planning item. Adding it does not assign a worker or authorize implementation.</p></> : <section className="source-outcome"><h3>Original request</h3><p>{source.outcome}</p><a href={`${sourceBase}docs/MILEPOST_PRE_MARKETING_BACKLOG.md#${item.id.toLowerCase()}--${source.title.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`} target="_blank" rel="noreferrer">Read source document <Icon name="link" size={13} /></a></section>}
        <h3 className="section-heading">Your planning</h3><p className="field-help">Saved only in this browser. These labels never change the recorded evidence.</p>
        <label>Planning status<select aria-label="Planning status" value={draft.status} onChange={event => change('status', event.target.value)}>{statuses.map(status => <option key={status}>{status}</option>)}</select></label>
        <div className="form-row"><label>Priority<select aria-label="Planning priority" value={draft.priority} onChange={event => change('priority', event.target.value)}>{priorities.map(value => <option key={value} value={value}>{value} · {priorityNames[value]}</option>)}</select></label><label>Owner<input list="owner-suggestions" maxLength={100} value={draft.owner} onChange={event => change('owner', event.target.value)} placeholder="Unassigned" /><datalist id="owner-suggestions">{[...new Set(items.map(value => value.owner))].filter(Boolean).map(value => <option key={value} value={value} />)}</datalist></label></div>
        <label>Next action<textarea rows={2} maxLength={1000} value={draft.next} onChange={event => change('next', event.target.value)} /></label>
        <fieldset className="dependency-picker"><legend>Dependencies <span>{draft.dependencies.length}</span></legend><p className="field-help">Work this item depends on. Links do not transfer ownership.</p><div className="dependency-options">{items.filter(value => value.id !== item.id).map(value => <label key={value.id}><input type="checkbox" checked={draft.dependencies.includes(value.id)} onChange={event => change('dependencies', event.target.checked ? [...draft.dependencies, value.id] : draft.dependencies.filter(id => id !== value.id))} /><span><code>{value.custom ? 'LOCAL' : value.id}</code> {value.title}</span></label>)}</div></fieldset>
        <label>Planning notes<textarea rows={4} maxLength={8000} value={draft.notes} onChange={event => change('notes', event.target.value)} placeholder="Add decisions and next steps. Keep credentials and private logs out." /></label>
        {source && <details className="requirements"><summary>Original requirements & acceptance</summary>{source.requirements.map((paragraph, index) => <p key={index}>{paragraph}</p>)}<p className="muted">Source planning baseline: {source.priority} · {source.status}. The historical status in the source document may precede the current evidence checkpoint.</p></details>}
        <Findings itemId={item.id} />
        {item.dependencies.length > 0 && <section className="evidence-section"><h3>Open a dependency</h3>{item.dependencies.map(id => { const dependency = items.find(value => value.id === id); return dependency && <button type="button" className="dependency-link" key={id} onClick={() => onOpen(dependency)}><span><code>{dependency.custom ? 'LOCAL' : id}</code><strong>{dependency.title}</strong></span><Icon name="arrow" size={15} /></button>; })}<small className="muted">Save your changes before navigating to another item.</small></section>}
        {item.edited && !item.custom && <button type="button" className="text-button reset-item" onClick={reset} disabled={busy}>Restore this item’s source planning</button>}
        {error && <p role="alert" className="error-message">{error}</p>}
      </div>
      <footer className="drawer-footer"><button type="button" className="button secondary" onClick={onClose}>Cancel</button><button className="button primary" type="submit" disabled={busy}><Icon name="check" size={16} />{busy ? 'Saving…' : isNew ? 'Add local item' : 'Save planning changes'}</button></footer>
    </form>
  </Dialog>;
}
