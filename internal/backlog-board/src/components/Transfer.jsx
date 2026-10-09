import React, { useEffect, useState } from 'react';
import { parsePlan, MAX_BYTES } from '../model.js';
import { downloadJson } from '../storage.js';
import { fingerprint } from '../shared.js';
import { reviewImport, applyImport } from '../merge.js';
import MergeChoices from './MergeChoices.jsx';
import Dialog from './Dialog.jsx';

export default function Transfer({ plan, legacy, imports, initialIncoming, onClose, onImport }) {
  const [review, setReview] = useState(null), [choices, setChoices] = useState({}), [digest, setDigest] = useState('');
  const [error, setError] = useState(''), [busy, setBusy] = useState(false);
  async function inspectText(text) {
    setReview(null); setChoices({}); setError('');
    try {
      const incoming = parsePlan(text), hash = await fingerprint(incoming);
      if (imports.includes(hash)) throw new Error('This exact plan was already merged. It will not be added twice.');
      setDigest(hash); setReview(reviewImport(plan, incoming));
    } catch (failure) { setError(failure.message); }
  }
  useEffect(() => { if (initialIncoming) void inspectText(JSON.stringify(initialIncoming)); }, []);
  async function inspect(event) {
    const file = event.target.files?.[0]; if (!file) return;
    if (file.size > MAX_BYTES) { setReview(null); setError('This file is too large (maximum 1 MB).'); return; }
    try { await inspectText(await file.text()); } catch { setError('This file could not be read. It has not been changed.'); }
  }
  async function apply() {
    setBusy(true); setError('');
    try { const { plan: merged, mapping } = applyImport(review, choices); await onImport(merged, digest, mapping, review.incoming); }
    catch (failure) { setError(failure.message); }
    finally { setBusy(false); }
  }
  return <Dialog title="Save or load a file" onClose={onClose}><div className="drawer-body"><h2>Bring your plans together</h2><p className="intro">Your saved board is shared across browsers when you sign in to the same account. Older browser plans stay untouched until you choose to merge them.</p><section className="transfer-section"><h3>Save a copy</h3><button className="button secondary" onClick={() => downloadJson(plan, 'it365-backlog-planning.json')}>Download my plan</button></section>{legacy.raw && <section className="transfer-section"><h3>Older plan in this browser</h3><p>Review it before adding it to the shared board. This keeps the old browser copy unchanged.</p><button className="button secondary" onClick={() => inspectText(legacy.raw)}>Review this browser’s old plan</button><button className="text-button" onClick={() => downloadJson(legacy.raw, 'it365-backlog-saved-data.json')}>Download saved data as-is</button>{legacy.error && <p role="alert" className="error-message">{legacy.error}</p>}</section>}<section className="transfer-section"><h3>Merge a saved plan</h3><p>Export from each older browser and load one file at a time here. Missing tasks in a file never remove tasks from the shared board. Conflicting changes need your choice.</p><label>Choose a plan file<input disabled={busy} type="file" accept=".json,application/json" onChange={inspect} /></label>{review && <><h3>Review changes before merging</h3><p>All 13 original requests and their test reports stay unchanged. Keeping both copies of an added task gives the incoming copy a new reference and updates its incoming links.</p><MergeChoices review={review} choices={choices} setChoices={setChoices} importing /><button className="button primary" disabled={busy || !review.rows.length} onClick={apply}>{busy ? 'Saving…' : 'Merge into shared board'}</button></>}{error && <p className="error-message" role="alert">{error}</p>}</section></div></Dialog>;
}
