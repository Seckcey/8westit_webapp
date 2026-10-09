import { appAssignments, appName } from '../app-assignment.js';
import { testStatuses, testsFor } from '../test-results.js';
import { dateLabel } from '../calendar.js';
import React, { useRef, useState } from 'react';
import { statuses, priorities, priorityNames, seedItems, sourceBase } from '../data/seed.js';
import { nextFor, originFor, ownerFor, statusLabels, summaryFor, titleFor } from '../presentation.js';
import { Findings } from './Evidence.jsx';
import { Priority } from './Board.jsx';
import Dialog from './Dialog.jsx';

export default function Details({ item, items, onClose, onSave, onReset, onOpen, isNew }) {
  const [draft, setDraft] = useState(() => ({ ...item, myTests: structuredClone(testsFor(item)), dependencies: [...item.dependencies] }));
  const [editing, setEditing] = useState(Boolean(isNew));
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [query, setQuery] = useState('');
  const editButton = useRef(null);
  const source = seedItems.find(value => value.id === item.id);
  const change = (key, value) => setDraft(previous => ({ ...previous, [key]: value }));
  async function submit(event) {
    event.preventDefault(); setBusy(true); setError('');
    try { await onSave(draft); } catch (failure) { setError(failure.message); } finally { setBusy(false); }
  }
  async function reset() {
    setBusy(true); setError('');
    try { await onReset(item.id); } catch (failure) { setError(failure.message); } finally { setBusy(false); }
  }
  function cancelEdit() { setDraft({ ...item, myTests: structuredClone(testsFor(item)), dependencies: [...item.dependencies] }); setError(''); setEditing(false); requestAnimationFrame(() => editButton.current?.focus()); }
  const selected = draft.dependencies.map(id => items.find(value => value.id === id)).filter(Boolean);
  return <Dialog title={isNew ? 'Add a task' : originFor(item)} onClose={onClose}>
    <form onSubmit={submit} className="detail-form"><div className="drawer-body">
      <h2>{isNew ? 'What needs to be done?' : titleFor(item)}</h2>
      {!isNew && <p className="intro">{summaryFor(item)}</p>}
      {!isNew && !editing && <div className="detail-actions"><span className="status-badge">{statusLabels[item.status]}</span><button type="button" ref={editButton} className="button primary" onClick={() => setEditing(true)}>Edit task</button></div>}
      {!isNew && <section className="my-tests" aria-label="My test results"><h3>My test results</h3><label>Test result<select aria-label="Test result" value={draft.myTests.status} onChange={event => change('myTests', { ...draft.myTests, status: event.target.value })}>{testStatuses.map(status => <option key={status}>{status}</option>)}</select></label><label>Test notes<textarea aria-label="Test notes" rows={3} maxLength={8000} value={draft.myTests.notes} onChange={event => change('myTests', { ...draft.myTests, notes: event.target.value })} placeholder="What did you try, and what happened?" /></label><p className="field-help">Your result is separate from task progress. Saved results stay in the test history.</p></section>}
      {editing ? <>
        <p className="field-help">Save changes to your private shared board.</p>
        {item.custom && <><label>Task name<input data-initial-focus autoFocus required maxLength={160} value={draft.title} onChange={event => change('title', event.target.value)} placeholder="For example, review the next invoice" /></label><label>What should happen?<textarea aria-label="What should happen?" required maxLength={2000} rows={2} value={draft.outcome} onChange={event => change('outcome', event.target.value)} /></label><label>App<select aria-label="App" value={draft.app} onChange={event => change('app', event.target.value)}>{appAssignments.map(app => <option key={app.id} value={app.id}>{app.name}</option>)}</select></label></>}
        <div className="form-row"><label>Progress<select aria-label="Progress" autoFocus={!item.custom} value={draft.status} onChange={event => change('status', event.target.value)}>{statuses.map(status => <option key={status} value={status}>{statusLabels[status]}</option>)}</select></label><label>Priority<select aria-label="Priority" value={draft.priority} onChange={event => change('priority', event.target.value)}>{priorities.map(value => <option key={value} value={value}>{priorityNames[value]}</option>)}</select></label></div>
        <label>Planned date<input type="date" min="1900-01-01" max="9999-12-31" value={draft.scheduledDate || ''} onChange={event => change('scheduledDate', event.target.value)} /><small>All day · Pacific time. Leave empty for unscheduled.</small></label>{draft.scheduledDate && <button type="button" className="text-button" onClick={() => change('scheduledDate', '')}>Clear planned date</button>}<details className="optional-fields" open={isNew ? undefined : true}><summary>Person, next step & notes</summary><label>Who is responsible?<input list="owner-suggestions" maxLength={100} value={draft.owner === 'Unassigned' ? '' : draft.owner} onChange={event => change('owner', event.target.value)} placeholder="Not assigned yet" /><datalist id="owner-suggestions">{[...new Set(items.map(value => value.owner))].filter(Boolean).map(value => <option key={value} value={value} />)}</datalist></label><label>Next step<textarea aria-label="Next step" rows={2} maxLength={1000} value={draft.next} onChange={event => change('next', event.target.value)} /></label><label>Notes<textarea aria-label="Notes" rows={3} maxLength={8000} value={draft.notes} onChange={event => change('notes', event.target.value)} /></label></details>
        <section className="waiting-section"><h3>Waiting on</h3>{selected.length ? <ul className="selected-tasks">{selected.map(value => <li key={value.id}>{titleFor(value)}<button type="button" className="text-button" aria-label={`Remove ${titleFor(value)} from waiting on`} onClick={() => change('dependencies', draft.dependencies.filter(id => id !== value.id))}>Remove</button></li>)}</ul> : <p className="muted">No other tasks listed.</p>}<details className="dependency-picker"><summary>Choose tasks to wait for</summary><label>Find a task<input value={query} onChange={event => setQuery(event.target.value)} type="search" /></label><div className="dependency-options">{items.filter(value => value.id !== item.id && `${titleFor(value)} ${value.id}`.toLowerCase().includes(query.toLowerCase())).map(value => <label key={value.id}><input type="checkbox" checked={draft.dependencies.includes(value.id)} onChange={event => change('dependencies', event.target.checked ? [...draft.dependencies, value.id] : draft.dependencies.filter(id => id !== value.id))} /><span>{titleFor(value)}</span></label>)}</div></details></section>
      </> : <>
        <details className="task-details"><summary>Details</summary><dl className="task-facts"><dt>Priority</dt><dd><Priority value={item.priority} /></dd><dt>Planned date</dt><dd>{dateLabel(item.scheduledDate)}{item.scheduledDate && ' · all day, Pacific time'}</dd><dt>Responsible</dt><dd>{ownerFor(item)}</dd><dt>App</dt><dd>{appName(item.app)}</dd>{item.relatedApps.length > 0 && <><dt>Also affects</dt><dd>{item.relatedApps.map(id => appName(id)).join(', ')}</dd></>}<dt>Next step</dt><dd>{nextFor(item)}</dd><dt>Waiting on</dt><dd>{item.dependencies.length ? item.dependencies.map(id => { const other = items.find(value => value.id === id); return other && <button type="button" className="dependency-link" key={id} onClick={() => onOpen(other)}><span>{titleFor(other)}<small>{statusLabels[other.status]}</small></span></button>; }) : 'No other tasks listed.'}</dd>{item.notes && <><dt>Notes</dt><dd className="user-notes">{item.notes}</dd></>}</dl>
        <p className="field-help">Progress is your plan. Marking a task done does not change its test results.</p>
        <Findings itemId={item.id} />
        <section className="test-history"><h3>My test history</h3>{testsFor(item).history.length ? <ol>{testsFor(item).history.map(entry => <li key={entry.id}><strong>{entry.status}</strong> · <time dateTime={entry.at}>{new Date(entry.at).toLocaleString()}</time>{entry.notes && <p className="user-notes">{entry.notes}</p>}</li>)}</ol> : <p>No test results saved yet.</p>}</section>
        <section className="requirements"><h3>Full task & original requirements</h3><p><strong>Reference:</strong> <code>{item.id}</code></p><h4>{item.title}</h4><p className="user-notes">{item.outcome}</p>{source && <>{source.requirements.map((paragraph, index) => <p key={index}>{paragraph}</p>)}<p><strong>Original recorded status:</strong> {source.sourceStatus}</p><p><strong>Starting plan:</strong> {source.priority} · {source.status} · {source.owner}</p><p><strong>Starting next step:</strong> {source.next}</p><a href={`${sourceBase}docs/MILEPOST_PRE_MARKETING_BACKLOG.md`} target="_blank" rel="noreferrer">Read the original document</a></>}{item.edited && !item.custom && <button type="button" className="text-button reset-item" onClick={reset} disabled={busy}>Reset my edits to the starting plan</button>}</section>
        </details>
      </>}
      {error && <p role="alert" className="error-message">{error}</p>}
    </div><footer className="drawer-footer"><button type="button" className="button secondary" onClick={editing && !isNew ? cancelEdit : onClose}>{editing ? 'Cancel' : 'Close'}</button><button className="button primary" type="submit" disabled={busy}>{busy ? 'Saving…' : isNew ? 'Add task' : editing ? 'Save changes' : 'Save test results'}</button></footer></form>
  </Dialog>;
}
