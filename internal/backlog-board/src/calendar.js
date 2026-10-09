export const CALENDAR_TIMEZONE = 'America/Los_Angeles';
export function validDate(value) {
  if (value === '') return true;
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value) || value < '1900-01-01' || value > '9999-12-31') return false;
  const date = new Date(`${value}T12:00:00Z`);
  return Number.isFinite(date.getTime()) && date.toISOString().slice(0, 10) === value;
}
export function today(now = new Date()) {
  const parts = Object.fromEntries(new Intl.DateTimeFormat('en-US', { timeZone: CALENDAR_TIMEZONE, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(now).map(part => [part.type, part.value]));
  return `${parts.year}-${parts.month}-${parts.day}`;
}
export function dateLabel(value, options = { month: 'short', day: 'numeric', year: 'numeric' }) {
  return value ? new Intl.DateTimeFormat('en-US', { ...options, timeZone: 'UTC' }).format(new Date(`${value}T12:00:00Z`)) : 'Unscheduled';
}
export function shiftMonth(month, offset) {
  const date = new Date(`${month}-01T12:00:00Z`);
  date.setUTCMonth(date.getUTCMonth() + offset);
  return date.toISOString().slice(0, 7);
}
export function monthDays(month) {
  const start = new Date(`${month}-01T12:00:00Z`), offset = start.getUTCDay();
  const count = new Date(Date.UTC(start.getUTCFullYear(), start.getUTCMonth() + 1, 0)).getUTCDate();
  return Array.from({ length: Math.ceil((offset + count) / 7) * 7 }, (_, index) => index < offset || index >= offset + count ? null : `${month}-${String(index - offset + 1).padStart(2, '0')}`);
}

// Legacy clients and imports omit dates. Only an explicit empty string clears one.
export function preserveOmittedDates(incoming, current) {
  const plan = structuredClone(incoming);
  for (const [id, value] of Object.entries(current.overrides)) {
    if (value.scheduledDate && !Object.hasOwn(plan.overrides[id] || {}, 'scheduledDate')) plan.overrides[id] = { ...plan.overrides[id], scheduledDate: value.scheduledDate };
  }
  const dates = new Map(current.custom.map(item => [item.id, item.scheduledDate]));
  for (const item of plan.custom) if (!Object.hasOwn(item, 'scheduledDate') && dates.get(item.id) !== undefined) item.scheduledDate = dates.get(item.id);
  return plan;
}
