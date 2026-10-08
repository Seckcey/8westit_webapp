import React from 'react';
import { statuses, priorities, priorityNames } from '../data/seed.js';
import Icon from './Icon.jsx';

export default function Toolbar({ filters, setFilters, owners, count, total }) {
  const change = (key, value) => setFilters(current => ({ ...current, [key]: value }));
  const active = filters.query || filters.priority || filters.status || filters.owner;
  return <>
    <div className="toolbar">
      <label className="search-field"><span className="sr-only">Search backlog</span><Icon name="search" /><input type="search" placeholder="Search by ID, title, owner or keyword…" value={filters.query} onChange={event => change('query', event.target.value)} /></label>
      <label>Priority<select aria-label="Priority" value={filters.priority} onChange={event => change('priority', event.target.value)}><option value="">All priorities</option>{priorities.map(value => <option key={value} value={value}>{value} · {priorityNames[value]}</option>)}</select></label>
      <label>Status<select aria-label="Status" value={filters.status} onChange={event => change('status', event.target.value)}><option value="">All statuses</option>{statuses.map(value => <option key={value}>{value}</option>)}</select></label>
      <label>Owner<select aria-label="Owner" value={filters.owner} onChange={event => change('owner', event.target.value)}><option value="">All owners</option>{owners.map(value => <option key={value}>{value}</option>)}</select></label>
    </div>
    <div className="results-bar"><span role="status">{count} of {total} unique items · priority order</span>{active && <button className="text-button" onClick={() => setFilters(current => ({ ...current, query: '', priority: '', status: '', owner: '' }))}>Clear filters</button>}<span className="planning-label">Statuses are planning labels, not acceptance proof.</span></div>
  </>;
}
