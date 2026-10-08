import React from 'react';
import { apps } from '../data/seed.js';
import Icon from './Icon.jsx';

export default function Navigation({ selected, onSelect, onEvidence, onTransfer, storageError }) {
  return <aside className="sidebar">
    <nav aria-label="App views">
      <button className={`nav-button ${!selected ? 'selected' : ''}`} aria-current={!selected ? 'page' : undefined} onClick={() => onSelect('')}><Icon name="board" />Suite backlog</button>
      <span className="nav-label">APPLICATIONS</span>
      {apps.map(app => <button key={app.id} className={`nav-button ${selected === app.id ? 'selected' : ''}`} aria-current={selected === app.id ? 'page' : undefined} onClick={() => onSelect(app.id)}><span className={`app-dot ${app.id}`} />{app.name}</button>)}
      <div className="nav-divider" />
      <button className="nav-button" onClick={onEvidence}><Icon name="file" />Acceptance record</button>
    </nav>
    <div className="sidebar-bottom">
      <span className={`storage-note ${storageError ? 'text-error' : ''}`}><Icon name="save" />{storageError ? 'Storage needs attention' : 'Saved in this browser'}</span>
      <p>Local planning only.<br />No shared sync or live updates.</p>
      <button className="nav-button" onClick={onTransfer}><Icon name="export" />Export / Import</button>
    </div>
  </aside>;
}
