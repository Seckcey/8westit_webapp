import React, { useState } from 'react';
import { parsePlan, MAX_BYTES } from '../model.js';
import { downloadJson } from '../storage.js';
import Dialog from './Dialog.jsx';
import Icon from './Icon.jsx';

export default function Transfer({ plan, raw, onClose, onImport }) {
  const [incoming, setIncoming] = useState(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  async function inspect(event) {
    const file = event.target.files?.[0]; setIncoming(null); setError('');
    if (!file) return;
    try {
      if (file.size > MAX_BYTES) throw new Error('Planning file is too large (maximum 1 MB).');
      setIncoming(parsePlan(await file.text()));
    } catch (failure) { setError(failure.message); }
  }
  async function apply() {
    setBusy(true); setError('');
    try { await onImport(incoming, raw); } catch (failure) { setError(failure.message); } finally { setBusy(false); }
  }
  return <Dialog title="Export / Import" onClose={onClose}><div className="drawer-body">
    <h2>Keep your planning portable</h2><p className="intro">This preview saves to this browser’s local storage. Other browsers, profiles and URLs have separate copies. Clearing site data removes local edits.</p>
    <section className="transfer-section"><h3>Export planning</h3><p>Download local edits and locally added items. Original requirements and acceptance evidence stay in the source snapshot.</p><button className="button secondary" onClick={() => downloadJson(plan, 'it365-backlog-planning.json')}><Icon name="export" />Export planning JSON</button>{raw && <button className="text-button raw-export" onClick={() => downloadJson(raw, 'it365-backlog-saved-data.json')}>Download saved data as-is</button>}</section>
    <section className="transfer-section"><h3>Import a saved plan</h3><p>Review the file, then replace this browser’s planning. Export current edits first if you want to keep them. Source requirements and recorded evidence cannot be replaced.</p><label className="file-label">Planning JSON<input type="file" accept=".json,application/json" onChange={inspect} /></label>
      {incoming && <div className="import-preview"><strong>Ready to import</strong><p>{Object.keys(incoming.overrides).length} source-item planning edits · {incoming.custom.length} local items</p><p>All 13 original requests and the acceptance record will remain unchanged.</p><button className="button primary" disabled={busy} onClick={apply}>{busy ? 'Importing…' : 'Replace local planning'}</button></div>}
      {error && <p className="error-message" role="alert">{error}</p>}
    </section><p className="notice">This is a private preview without an account system or shared backend. Anyone able to open this preview can read its seed data; anyone using this browser profile can read its saved planning. Keep private clips, raw logs and credentials out.</p>
  </div></Dialog>;
}
