import React, { useState } from 'react';
import { applyEdit, reviewEdit } from '../merge.js';
import { downloadJson } from '../storage.js';
import Dialog from './Dialog.jsx';
import MergeChoices from './MergeChoices.jsx';
export default function Conflict({ base, desired, current, onSave, onClose }) {
  const [review] = useState(() => reviewEdit(base, desired, current));
  const [choices, setChoices] = useState({}), [error, setError] = useState(''), [busy, setBusy] = useState(false);
  async function save() { setBusy(true); setError(''); try { await onSave(applyEdit(review, choices)); } catch (failure) { setError(failure.message); } finally { setBusy(false); } }
  return <Dialog title="Review changed plan" onClose={onClose}><div className="drawer-body"><h2>The shared plan changed</h2><p>Your edit is still here. Newer changes to other fields are kept. Choose between differing values before saving.</p><button className="text-button" onClick={() => downloadJson(desired, 'it365-backlog-unsaved-draft.json')}>Download my draft</button><MergeChoices review={review} choices={choices} setChoices={setChoices} />{error && <p className="error-message" role="alert">{error}</p>}</div><footer className="drawer-footer"><button className="button secondary" onClick={onClose}>Close without saving</button><button className="button primary" disabled={busy} onClick={save}>{busy ? 'Saving…' : 'Save reviewed changes'}</button></footer></Dialog>;
}
