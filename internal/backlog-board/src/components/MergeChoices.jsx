import React from 'react';
import { seedItems } from '../data/seed.js';
import { titleFor } from '../presentation.js';
const labels = { myTests: 'My test results', scheduledDate: 'Planned date', status: 'Progress', priority: 'Priority', owner: 'Responsible person', next: 'Next step', notes: 'Notes', dependencies: 'Waiting on', title: 'Task name', outcome: 'Desired result', app: 'App' };
const display = value => value === undefined ? 'Starting plan / no saved value' : typeof value === 'object' ? JSON.stringify(value, null, 2) : String(value || '(empty)');
export default function MergeChoices({ review, choices, setChoices, importing = false }) {
  if (!review.rows.length) return <p>This plan is already represented in the shared board. No changes are needed.</p>;
  return <div className="merge-choices">{review.rows.map(row => {
    const seed = seedItems.find(item => item.id === row.id);
    const title = row.kind === 'custom' ? row.incoming.title : seed ? titleFor(seed) : review.current.custom.find(item => item.id === row.id)?.title || row.id;
    return <section className="merge-choice" key={row.key}><h3>{title}{row.field ? ` · ${(labels[row.field] || row.field)}` : ''}</h3>{row.conflict && <p className="notice">Both copies contain this task or field. Choose what to keep.</p>}<div className="merge-values"><div><strong>Shared board</strong><pre>{display(row.current)}</pre></div><div><strong>{importing ? 'Incoming file' : 'Your edit'}</strong><pre>{display(row.incoming)}</pre></div></div><label>Keep for {title}{row.field ? ` — ${(labels[row.field] || row.field)}` : ''}<select aria-label={`Keep ${row.key}`} value={choices[row.key] ?? row.choice} onChange={event => setChoices(previous => ({ ...previous, [row.key]: event.target.value }))}><option value="" disabled>Choose a version</option><option value="current">{row.current === undefined ? 'Skip this addition' : 'Keep shared version'}</option><option value="incoming">{row.current === undefined ? 'Add incoming value' : importing ? 'Use incoming version' : 'Use my edit'}</option>{importing && row.kind === 'custom' && row.current && <option value="both">Keep both as separate tasks</option>}</select></label></section>;
  })}</div>;
}
