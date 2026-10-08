import source from './source.json' with { type: 'json' };

export const SEED_VERSION = source.version;
export const documents = source.documents;
export const sourceBase = 'https://github.com/Seckcey/8westit_webapp/blob/3c607109151006a994e73abe219cc68bfc21f990/';
export const apps = [
  { id: 'milepost', name: 'Milepost', initials: 'MP', purpose: 'Devices & endpoint operations', empty: 'No owned items recorded.' },
  { id: 'id', name: '8 West ID', initials: 'ID', purpose: 'Identity & access', empty: 'No owned items recorded.' },
  { id: 'safeharbor', name: 'Safeharbor', initials: 'SH', purpose: 'Support & shared Westy workflows', empty: 'No owned items recorded.' },
  { id: 'coastmark', name: 'Coastmark', initials: 'CM', purpose: 'Billing', empty: 'No items recorded.' },
];
export const statuses = ['Planned', 'In progress', 'Blocked', 'Acceptance pending', 'Ready for review', 'Complete (planning)'];
export const priorities = ['P0', 'P1', 'P2', 'P3'];
export const priorityNames = { P0: 'Critical', P1: 'High', P2: 'Normal', P3: 'Low' };

const connections = {
  'MP-PRE-001': { relatedApps: ['id', 'safeharbor'], dependencies: [], next: 'Map existing invitations, membership and customer roles before assigning implementation.' },
  'MP-PRE-002': { relatedApps: ['id'], dependencies: ['MP-PRE-001', 'MP-PRE-006'], next: 'Verify supported remote transport and employee device assignments.' },
  'MP-PRE-003': { relatedApps: [], dependencies: [], next: 'Include accessible copy feedback in the bounded companion UI batch.' },
  'MP-PRE-004': { relatedApps: ['safeharbor'], dependencies: [], next: 'Verify device timezone metadata and common display formatting.' },
  'MP-PRE-005': { relatedApps: ['safeharbor'], dependencies: [], next: 'Finish the 1.26.11 repair, update both apps’ servers, and sign and prepare the private installer for delivery. Frankie then installs it and tests it on the laptop.' },
  'MP-PRE-006': { relatedApps: ['id', 'safeharbor'], dependencies: [], next: 'Verify current membership and assignments in both selection and server action paths.' },
  'MP-PRE-007': { relatedApps: [], dependencies: ['MP-PRE-005'], next: 'Verify ordinary Windows startup continuity after the active connection repair.' },
  'MP-PRE-008': { relatedApps: ['safeharbor'], dependencies: [], next: 'Verify actual tenant provider model IDs, capabilities and prices. Codex labels are not API proof.' },
  'MP-PRE-009': { relatedApps: ['safeharbor'], dependencies: [], next: 'Verify current tenant-admin placement and enforcement before changing it.' },
  'MP-PRE-010': { relatedApps: [], dependencies: [], next: 'Reduce footer space while keeping input, connection state and Stop usable.' },
  'MP-PRE-011': { relatedApps: [], dependencies: [], next: 'Establish native and browser boundary feasibility without implying broader control.' },
  'MP-PRE-012': { relatedApps: ['safeharbor'], dependencies: [], next: 'Define feedback attribution, access, retention and export fields before implementation.' },
  'MP-PRE-013': { relatedApps: ['safeharbor'], dependencies: ['MP-PRE-006'], next: 'Map alert, computer, diagnostic and history workflows for a Westy navigation tab.' },
};

export const seedItems = source.items.map(item => ({
  ...item, ...connections[item.id],
  status: item.id === 'MP-PRE-005' ? 'Acceptance pending' : 'Planned',
  owner: item.id === 'MP-PRE-005' ? 'Westy repair worker' : 'Unassigned',
  notes: '', custom: false,
}));

export const checkpoint = {
  at: '2026-10-08T21:10:33Z',
  label: 'Oct 8, 2026 · 2:10 PM PDT',
  version: '1.26.10',
  summary: 'Backend and provider checks passed. Private signing and owner laptop acceptance are pending at this checkpoint.',
  origin: 'Milepost coordinator paired-readiness review and board handoff; a fixed snapshot, not live monitoring.',
  sourceMilepost: '71b20143bed6760e0faeb70482e1f5a31890c519',
  sourceSafeharbor: '9c5e6b25728a2d4bb28ca8dcd52453155b1a506a',
  deployedMilepost: '44d441439433a3253f5938755f897697dfd32916',
  deployedSafeharbor: 'eb7d18515f2d801834b93dab85a06f602a3f4df4',
  tiers: [
    ['Reviewed source', 'Recorded', 'Exact reviewed Milepost and Safeharbor source identities retained below.'],
    ['Backend release', 'Verified', 'Installed backend identities verified separately from reviewed source.'],
    ['Provider readiness', 'Passed', 'Actual paired provider probes passed; this is not laptop acceptance.'],
    ['Private signing', 'Pending', 'Pending at the checkpoint; no 1.26.10 signed package claimed here.'],
    ['Laptop installation', 'Pending', 'Owner-owned; no 1.26.10 installation result recorded.'],
    ['Laptop acceptance', 'Open', 'No corrected physical acceptance is recorded.'],
  ],
};

// A separate dated report; never rewrite the historical checkpoint above.
export const currentUpdate = {
  label: 'Coordinator update · Oct 8, 2026',
  origin: 'Suite superintendent report relayed by the Milepost coordinator for the board’s final content review.',
  delivery: 'The private 1.26.10 installer delivery is complete. Delivery does not confirm which version is installed or that laptop testing passed.',
  laptop: 'Frankie confirmed temporary-file cleanup worked. Browser work failed to reach the requested page, and the Notepad result is uncertain. The change to stop only for deliberate Stop or Take control still needs to be proven on the laptop.',
  repair: 'The next repair is 1.26.11. Safeharbor’s code change is approved and combined with its main code, with automated checks passed. Its running server has not received that change. Milepost’s code review is complete; combining and releasing it are still pending in this report.',
  checks: 'The earlier connected-service checks remain historical results. This update records no new service checks, installed laptop version or successful laptop test.',
  references: 'Safeharbor PR #187 merged as 36f1f21; main CI passed; runtime still old. Milepost PR #637 at ec8 reviewed; normal merge and release pending at this report.',
};

export const findings = [
  { id: 'WB-001', test: 'Test 4', title: 'Cleanup approval expired', result: 'The preview found 104 eligible files (24.1 MB). Approval expired; no removal result was recorded. A disabled approval showed a stale technician banner.', meaning: 'A preview is not a deletion. Expiry alone is expected; the stale banner and approval presentation require correction.', related: ['MP-PRE-005', 'MP-PRE-013'] },
  { id: 'WB-002', test: 'Test 4', title: 'Wrong temporary-file scope', result: 'A user temporary-files request produced a Windows system-temp proposal.', meaning: 'The system-temp recipe must not silently replace the requested user-temp location.', related: ['MP-PRE-013'] },
  { id: 'WB-003', test: 'Tests 5–6', title: 'Browser and Notepad stopped', result: 'Browser windows were listed, but selection stopped. The Notepad connection also stopped. No destination or edit was completed.', meaning: 'Backend events reported user_took_over. The owner reported no mouse or keyboard use. The triggering input was not retained; false takeover remains suspected.', related: ['MP-PRE-005', 'MP-PRE-011'] },
  { id: 'WB-004', test: 'Test 7', title: 'Unrequested disconnect', result: 'Sampling disconnected at pairing expiry and showed the connection-expired welcome screen. The native process remained running.', meaning: 'Retained metadata does not support a native-process crash. The expiry cutoff interrupted the requested sample.', related: ['MP-PRE-005', 'MP-PRE-007'] },
  { id: 'WB-005', test: 'Test 7', title: 'Partial output; outcome unknown', result: 'Reconnect showed partial output, an unknown outcome, repeated output/Stop cards and an another-tab message.', meaning: 'Repeated cards do not prove repeated execution or another tab. Preserve the historical unknown result; do not replay it for a pass.', related: ['MP-PRE-005', 'MP-PRE-013'] },
  { id: 'WB-006', test: 'Test 8', title: 'Retired / STOPPED diagnostic handoff', result: 'The troubleshooting link opened historical stopped session 4 with an administrator-retired handoff.', meaning: 'No new diagnosis, repair or recovery was recorded. The historical session must not be revived as new work.', related: ['MP-PRE-013'] },
  { id: 'Owner report · 1.26.9', test: 'Later owner report', title: 'False first connection, disabled tools, automatic disconnect', result: 'The owner reported false first-connect behavior, disabled tools and automatic disconnection after 1.26.9.', meaning: 'This report is preserved from the coordinator handoff. The 1.26.10 backend and provider checks do not establish that these laptop symptoms are resolved.', related: ['MP-PRE-005', 'MP-PRE-007'] },
  { id: 'WB-007', test: 'Oct 8 owner follow-up', title: 'Temporary-file cleanup passed', result: 'The owner confirmed that temporary-file cleanup worked.', meaning: 'Actual owner pass for cleanup. The test was not repeated. This does not replace the earlier expired-approval and wrong-scope findings or establish browser/desktop acceptance.', related: ['MP-PRE-005', 'MP-PRE-013'] },
  { id: 'WB-008', test: 'Oct 8 · browser follow-up', title: 'Chrome origin unavailable', result: 'Connect was active, window selection executed and a window read was observed; browser control returned browser_origin_unavailable.', meaning: 'No example.com navigation, heading, click or destination was established. The screenshot minute was 3:01 PM Pacific, not an exact operation timestamp. Actual installed source/version and the precise UI Automation cause are not inferred from the report.', related: ['MP-PRE-005', 'MP-PRE-011'] },
  { id: 'WB-009', test: 'Oct 8 · Notepad follow-up', title: 'Launch refused or uncertain; computer checks paused', result: 'The owner saw support_busy, an Outcome unknown device-tool row alongside Complete, and a paused footer directing Resume computer checks.', meaning: 'Model narrative and a Complete row do not prove Notepad launched or text was entered. The screenshot minute was 3:03 PM Pacific. Preserve the uncertain receipt; no launch replay or new acceptance test was performed.', related: ['MP-PRE-005', 'MP-PRE-007', 'MP-PRE-011'] },
  { id: 'WB-010', test: 'Oct 8 · owner requirement', title: 'Only deliberate takeover ends control', result: 'Ordinary mouse and keyboard activity must not stop, pause or revoke Westy control for any MSP or client.', meaning: 'Control continues until task completion, an actual inability to continue, explicit Take control or explicit Stop. A patch is authorized; implementation and planning status are not live acceptance.', related: ['MP-PRE-005', 'MP-PRE-011'] },
];
