import React from 'react';
import { checkpoint, findings, documents, sourceBase } from '../data/seed.js';
import Dialog from './Dialog.jsx';

export function Findings({ itemId }) {
  const visible = itemId ? findings.filter(finding => finding.related.includes(itemId)) : findings;
  if (!visible.length) return null;
  return <section className="evidence-section"><h3>Observed results</h3>{visible.map(finding => <article className="finding" key={finding.id}><span className="item-id">{finding.id} · {finding.test}</span><h4>{finding.title}</h4><p>{finding.result}</p><p className="muted">{finding.meaning}</p></article>)}</section>;
}

export default function Evidence({ onClose }) {
  return <Dialog title="Acceptance record" onClose={onClose} wide><div className="drawer-body">
    <h2>Evidence before completion</h2><p className="intro">A source snapshot for planning. App documentation and coordinator records remain authoritative.</p>
    <div className="checkpoint-note"><strong>Westy {checkpoint.version}</strong><span>{checkpoint.label}</span><p>{checkpoint.summary}</p><small>{checkpoint.origin}</small></div>
    <div className="tier-list">{checkpoint.tiers.map(([title, status, description]) => <div key={title}><div><strong>{title}</strong><p>{description}</p></div><span className={`status-badge ${['Pending', 'Open'].includes(status) ? 'pending' : 'verified'}`}>{status}</span></div>)}</div>
    <details><summary>Exact source and backend identities</summary><dl className="hash-list"><dt>Milepost reviewed source</dt><dd>{checkpoint.sourceMilepost}</dd><dt>Safeharbor reviewed source</dt><dd>{checkpoint.sourceSafeharbor}</dd><dt>Milepost installed backend</dt><dd>{checkpoint.deployedMilepost}</dd><dt>Safeharbor installed backend</dt><dd>{checkpoint.deployedSafeharbor}</dd></dl></details>
    <Findings />
    <p className="notice">Tests 1–3 have no explicit owner pass report in the source record. Manual laptop Stop acceptance remains untested. A signed installer, passing provider probe or deployed backend does not close laptop acceptance.</p>
    <h3>Source documents</h3><ul className="source-list">{documents.map(doc => <li key={doc.path}><a href={sourceBase + doc.path} target="_blank" rel="noreferrer">{doc.path.split('/').pop()}</a><small>Frozen file SHA-256</small><code>{doc.sha256}</code></li>)}</ul>
    <p className="muted">The 13 source requests are preserved. Dependencies are planning links inferred from those requirements; they do not assign work or change existing ownership. ID and Coastmark have no independently supplied backlog requests in this snapshot.</p>
  </div></Dialog>;
}
