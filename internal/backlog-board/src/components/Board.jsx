import React from 'react';
import { apps } from '../data/seed.js';
import Icon from './Icon.jsx';

export function Priority({ value }) { return <span className={`priority ${value.toLowerCase()}`}>{value}</span>; }
export function ItemCard({ item, onOpen, linked = false }) {
  return <button className={`item-card ${linked ? 'linked-card' : ''}`} onClick={() => onOpen(item)} aria-label={`Open ${item.id}: ${item.title}`}>
    <span className="item-id">{item.custom ? 'LOCAL ITEM' : item.id}<Icon name={linked ? 'link' : 'arrow'} size={15} /></span>
    <strong>{item.title}</strong>
    {!linked && <><span className="item-tags"><Priority value={item.priority} /><span className={`status-badge ${item.status === 'Acceptance pending' ? 'pending' : ''}`}>{item.status}</span></span><span className="item-owner"><Icon name="person" size={13} />{item.owner || 'Unassigned'}</span>{item.dependencies.length > 0 && <span className="dependency-count"><Icon name="link" size={13} />{item.dependencies.length} {item.dependencies.length === 1 ? 'dependency' : 'dependencies'}</span>}{item.edited && <span className="local-marker">Local planning</span>}</>}
    {linked && <span className="muted">Owned by Milepost · shared dependency</span>}
  </button>;
}

export default function Board({ items, appFilter, onOpen, onCreate }) {
  const visibleApps = apps.filter(app => !appFilter || app.id === appFilter);
  return <div className={`board ${appFilter ? 'single-app' : ''}`}>
    {visibleApps.map(app => {
      const owned = items.filter(item => item.app === app.id);
      const linked = items.filter(item => item.app !== app.id && item.relatedApps.includes(app.id));
      return <section key={app.id} className="lane" aria-label={`${app.name} backlog`}>
        <header className="lane-header"><span className={`app-dot ${app.id}`} /><h2>{app.name}</h2><span className="count" aria-label={`${owned.length} owned items`}>{owned.length}</span></header>
        <p className="lane-purpose">{app.purpose}</p>
        <div className="lane-items">{owned.map(item => <ItemCard key={item.id} item={item} onOpen={onOpen} />)}</div>
        {!owned.length && <div className="empty-lane"><Icon name="file" size={36} /><strong>{app.empty}</strong><p>{appFilter || items.length < 13 ? 'No owned items match this view. Clear filters or add verified work.' : 'Add verified work when it is ready. This does not mean the app has no work.'}</p></div>}
        {linked.length > 0 && <div className="linked-items"><h3><Icon name="link" size={14} />Shared dependencies <span>{linked.length}</span></h3>{linked.map(item => <ItemCard key={item.id} item={item} onOpen={onOpen} linked />)}</div>}
        <button className="add-lane" onClick={() => onCreate(app.id)}><Icon name="plus" size={15} />Add item to {app.name}</button>
      </section>;
    })}
  </div>;
}

export function ItemList({ items, onOpen }) {
  return <div className="table-scroll"><table className="item-table"><caption className="sr-only">Filtered backlog items</caption><thead><tr><th>Item</th><th>App</th><th>Priority</th><th>Planning status</th><th>Owner</th><th>Dependencies</th></tr></thead><tbody>{items.map(item => <tr key={item.id}><td><button onClick={() => onOpen(item)} className="table-item"><span className="item-id">{item.custom ? 'LOCAL ITEM' : item.id}</span><strong>{item.title}</strong></button></td><td><span className="app-inline"><span className={`app-dot ${item.app}`} />{apps.find(app => app.id === item.app).name}</span></td><td><Priority value={item.priority} /></td><td>{item.status}</td><td>{item.owner || 'Unassigned'}</td><td>{item.dependencies.length || '—'}</td></tr>)}</tbody></table>{!items.length && <div className="empty-lane"><Icon name="search" size={32} /><strong>No matching items</strong><p>Try a different search or clear your filters.</p></div>}</div>;
}
