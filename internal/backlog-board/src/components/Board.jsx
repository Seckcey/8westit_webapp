import React from 'react';
import { apps, priorityNames } from '../data/seed.js';
import { appName, assignedToApp } from '../app-assignment.js';
import { groupFor, nextFor, originFor, ownerFor, statusLabels, titleFor } from '../presentation.js';
import Icon from './Icon.jsx';

export function Priority({ value }) { return <span className={`priority ${value.toLowerCase()}`}>{priorityNames[value]}</span>; }
export function ItemCard({ item, onOpen }) {
  return <button className="item-card" onClick={() => onOpen(item)} aria-label={`Open ${titleFor(item)}`} data-item-id={item.id}>
    <span className="card-app"><span className={`app-dot ${item.app}`} />{appName(item.app)}<span className="origin-label">{originFor(item)}</span></span>
    <strong>{titleFor(item)}</strong>
    <span className="item-tags"><Priority value={item.priority} /><span className={`status-badge ${item.status === 'Acceptance pending' ? 'pending' : ''}`}>{statusLabels[item.status]}</span></span>
    <span className="item-owner"><Icon name="person" size={15} />{ownerFor(item)}</span>
    <span className="card-next"><b>Next:</b> {nextFor(item)}</span>
    {item.dependencies.length > 0 && <span className="dependency-count"><Icon name="link" size={15} />Waiting on {item.dependencies.length} {item.dependencies.length === 1 ? 'task' : 'tasks'}</span>}
  </button>;
}
const groups = [ ['todo', 'To do', 'Not started yet'], ['active', 'In progress', 'Work is underway'], ['review', 'Needs attention', 'Waiting, testing or review'], ['done', 'Done in my plan', 'Your plan; test results are separate'] ];
export default function Board({ items, appFilter, onOpen, onCreate }) {
  if (appFilter) {
    const app = apps.find(value => value.id === appFilter);
    const owned = items.filter(item => assignedToApp(item, appFilter));
    const related = items.filter(item => !assignedToApp(item, appFilter));
    return <div className="app-work">
      <section aria-label={`${app.name} tasks`}><div className="section-title"><h2>{app.name} tasks <span className="count">{owned.length}</span></h2><button className="text-button" onClick={() => onCreate(app.id)}>Add a task</button></div>
        <div className="task-grid">{owned.map(item => <ItemCard key={item.id} item={item} onOpen={onOpen} />)}</div>
        {!owned.length && <div className="empty-lane"><Icon name="file" size={30} /><strong>No tasks here yet</strong><p>No tasks for this app match this view. You can add one or change your filters. This board may not include all work for this app.</p></div>}
      </section>
      {related.length > 0 && <section className="related-work" aria-label={`Work connected to ${app.name}`}><h2>Work in other apps that also affects {app.name}</h2><p>These are the same tasks shown under their main app, not extra work.</p><div className="task-grid">{related.map(item => <ItemCard key={item.id} item={item} onOpen={onOpen} />)}</div></section>}
    </div>;
  }
  return <div className="board">{groups.map(([id, name, help]) => {
    const tasks = items.filter(item => groupFor(item) === id);
    return <section className={`lane lane-${id}`} key={id} aria-label={`${name} tasks`}><header className="lane-header"><h2>{name}</h2><span className="count">{tasks.length}</span></header><p className="lane-purpose">{help}</p><div className="lane-items">{tasks.map(item => <ItemCard key={item.id} item={item} onOpen={onOpen} />)}</div>{!tasks.length && <p className="empty-group">No tasks in this group.</p>}</section>;
  })}</div>;
}
export function ItemList({ items, onOpen }) {
  return <div className="table-scroll"><table className="item-table"><caption className="sr-only">Tasks in this view</caption><thead><tr><th>Task</th><th>App</th><th>Priority</th><th>Progress</th><th>Responsible</th><th>Waiting on</th></tr></thead><tbody>{items.map(item => <tr key={item.id}><td><button onClick={() => onOpen(item)} className="table-item" data-item-id={item.id}><strong>{titleFor(item)}</strong><span className="origin-label">{originFor(item)}</span></button></td><td>{appName(item.app)}</td><td><Priority value={item.priority} /></td><td>{statusLabels[item.status]}</td><td>{ownerFor(item)}</td><td>{item.dependencies.length ? `${item.dependencies.length} tasks` : 'Nothing listed'}</td></tr>)}</tbody></table>{!items.length && <div className="empty-lane"><strong>No matching tasks</strong><p>Try a different search or clear your filters.</p></div>}</div>;
}
