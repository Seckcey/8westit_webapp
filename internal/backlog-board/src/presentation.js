// Display wording only. Permanent IDs, stored values and original records stay unchanged.
export const statusLabels = { Planned: 'To do', 'In progress': 'In progress', Blocked: 'Waiting on something', 'Acceptance pending': 'Needs testing', 'Ready for review': 'Ready to review', 'Complete (planning)': 'Done in my plan' };
export const appDescriptions = { milepost: 'Computers & Westy', id: 'Accounts & sign-in', safeharbor: 'Customer support', coastmark: 'Billing' };
export const taskCopy = {
  'MP-PRE-001': ['Give employees their own accounts', 'Let a customer add employees, choose what each person can access, and remove access when needed.'],
  'MP-PRE-002': ['Connect to a work computer from home', 'Let employees safely use the computers assigned or shared with them.'],
  'MP-PRE-003': ['Copy a Westy answer', 'Add a copy button to each completed answer, with clear success or failure feedback.'],
  'MP-PRE-004': ['Show the computer’s local time', 'Show times in the time zone of the computer being discussed.'],
  'MP-PRE-005': ['Keep Westy connected', 'Stop unexpected logouts and disconnections without losing track of work already running.'],
  'MP-PRE-006': ['Show only the right computers', 'Each person should see and use only the computers they have permission to access.'],
  'MP-PRE-007': ['Start Westy when Windows starts', 'Keep Westy available after Windows sign-in and help it reconnect when needed.'],
  'MP-PRE-008': ['Keep Westy’s answer options up to date', 'Offer the requested supported services for Westy’s answers and show accurate choices and prices.'],
  'MP-PRE-009': ['Let company admins manage Westy settings', 'Keep company-wide Westy service choices in the hands of the company’s authorized administrators.'],
  'MP-PRE-010': ['Make more room for the conversation', 'Shrink the bottom bar while keeping typing, connection information and Stop easy to use.'],
  'MP-PRE-011': ['Show which screen Westy is using', 'Add a clear blue outline around the screen or browser tab Westy controls.'],
  'MP-PRE-012': ['Make feedback easy to review', 'Collect thumbs-up and thumbs-down feedback so the team can find and improve unhelpful answers.'],
  'MP-PRE-013': ['Put Westy’s computer tools in one place', 'Add a Westy tab below Bitdefender for computer alerts, troubleshooting and past work.'],
};
const nextCopy = {
  'Map existing invitations, membership and customer roles before assigning implementation.': 'Check how employee invitations and access work today.',
  'Verify supported remote transport and employee device assignments.': 'Check how employees connect and which computers they can use.',
  'Include accessible copy feedback in the bounded companion UI batch.': 'Add the copy button and test keyboard use and copy feedback.',
  'Verify device timezone metadata and common display formatting.': 'Check that each computer’s time zone is known and shown correctly.',
  'Finish the private 1.26.10 signing handoff, then owner installation and laptop acceptance.': 'Finish preparing the private installer, then have Frankie install and test it.',
  'Verify current membership and assignments in both selection and server action paths.': 'Check access when computers are listed and whenever work starts.',
  'Verify ordinary Windows startup continuity after the active connection repair.': 'Test Windows sign-in and reconnection after the connection repair.',
  'Verify actual tenant provider model IDs, capabilities and prices. Codex labels are not API proof.': 'Confirm which Westy services are available, what they support and what they cost.',
  'Verify current tenant-admin placement and enforcement before changing it.': 'Check where company settings appear and who can change them.',
  'Reduce footer space while keeping input, connection state and Stop usable.': 'Make the bottom bar smaller and check that its controls stay easy to use.',
  'Establish native and browser boundary feasibility without implying broader control.': 'Check how to outline the screen or tab that is actually being used.',
  'Define feedback attribution, access, retention and export fields before implementation.': 'Decide what feedback to save, who can see it and how long to keep it.',
  'Map alert, computer, diagnostic and history workflows for a Westy navigation tab.': 'Plan where alerts, computers, troubleshooting and past work belong in the Westy tab.',
};
export const titleFor = item => item.custom ? item.title : taskCopy[item.id]?.[0] || item.title;
// A display excerpt only; the full outcome remains in Details and storage.
export const summaryFor = item => {
  const text = (item.custom ? item.outcome : taskCopy[item.id]?.[1] || item.outcome).replace(/\s+/g, ' ').trim();
  const sentence = text.match(/^.*?[.!?](?:\s|$)/)?.[0].trim() || text;
  if (sentence.length <= 180) return sentence;
  return `${sentence.slice(0, 177).replace(/\s+\S*$/, '')}…`;
};
export const nextFor = item => nextCopy[item.next] || item.next || 'No next step added yet.';
export const ownerFor = item => item.owner === 'Unassigned' || !item.owner ? 'Not assigned yet' : item.owner;
export const originFor = item => item.custom ? 'Added by you' : 'Original request';
export const groupFor = item => ['Blocked', 'Acceptance pending', 'Ready for review'].includes(item.status) ? 'review' : item.status === 'Complete (planning)' ? 'done' : item.status === 'In progress' ? 'active' : 'todo';
