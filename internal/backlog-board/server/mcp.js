import { apps, statuses } from '../src/data/seed.js';
import { materialize, validatePlan } from '../src/model.js';
import { matchesApp } from '../src/app-assignment.js';
import { CALENDAR_TIMEZONE, validDate } from '../src/calendar.js';
import { titleFor } from '../src/presentation.js';
import { boundedJson, digest, saveRequest, snapshot } from './plan-service.js';

const tools = [
  { name: 'list_tasks', description: 'Read this signed-in account’s shared task calendar. Returns the current revision and task IDs for schedule_task. Dates are all-day America/Los_Angeles plans; this never starts work.', inputSchema: { type: 'object', properties: { app: { type: 'string', enum: apps.map(app => app.id) }, from: { type: 'string', description: 'Inclusive YYYY-MM-DD' }, through: { type: 'string', description: 'Inclusive YYYY-MM-DD' }, unscheduled: { type: 'boolean' }, status: { type: 'string', enum: statuses } }, additionalProperties: false }, annotations: { readOnlyHint: true, destructiveHint: false, openWorldHint: false } },
  { name: 'schedule_task', description: 'Set, reschedule or clear ONE existing task’s all-day planned date. Read list_tasks first; pass its exact revision, a fresh UUID operationId, and scheduledDate YYYY-MM-DD (empty string clears). On an uncertain result retry exactly the same arguments and operationId. On conflict read again and review before a new operation. Never runs jobs or changes task progress.', inputSchema: { type: 'object', properties: { taskId: { type: 'string' }, scheduledDate: { type: 'string' }, expectedRevision: { type: 'string' }, operationId: { type: 'string', format: 'uuid' } }, required: ['taskId', 'scheduledDate', 'expectedRevision', 'operationId'], additionalProperties: false }, annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false } },
];
const json = (body, status = 200) => Response.json(body, { status, headers: { 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff' } });
const compact = plan => ({ revision: plan.revision, updatedAt: plan.updatedAt, timezone: CALENDAR_TIMEZONE, tasks: materialize(plan).map(item => ({ id: item.id, title: titleFor(item), app: item.app, status: item.status, priority: item.priority, owner: item.owner, scheduledDate: item.scheduledDate })) });
function argsOnly(args, allowed) { if (!args || typeof args !== 'object' || Array.isArray(args) || Object.keys(args).some(key => !allowed.includes(key))) throw new Error('Invalid tool arguments.'); }
function listArgs(args) {
  argsOnly(args, ['app', 'from', 'through', 'unscheduled', 'status']);
  if (args.app !== undefined && !apps.some(app => app.id === args.app) || args.status !== undefined && !statuses.includes(args.status) || args.unscheduled !== undefined && typeof args.unscheduled !== 'boolean') throw new Error('Invalid calendar filter.');
  for (const key of ['from', 'through']) if (args[key] !== undefined && (!args[key] || !validDate(args[key]))) throw new Error('Use a real YYYY-MM-DD date.');
  if (args.from && args.through && args.from > args.through) throw new Error('Date range is reversed.');
}
export async function handleMcp(request, env, owner) {
  if (request.method !== 'POST') return json({ error: 'Use POST for this stateless MCP endpoint.' }, 405);
  // OAuth callers have no browser Origin. Reject foreign browser-origin writes.
  if (request.headers.has('Origin') && request.headers.get('Origin') !== new URL(request.url).origin) return json({ error: 'Invalid origin.' }, 403);
  if (!request.headers.get('Content-Type')?.startsWith('application/json')) return json({ error: 'Use application/json.' }, 415);
  let message;
  try { message = await boundedJson(request); } catch { return json({ jsonrpc: '2.0', id: null, error: { code: -32700, message: 'Invalid JSON request.' } }, 400); }
  const id = message?.id ?? null;
  const reply = result => json({ jsonrpc: '2.0', id, result });
  const error = (code, text) => json({ jsonrpc: '2.0', id, error: { code, message: text } });
  if (!message || Array.isArray(message) || message.jsonrpc !== '2.0' || typeof message.method !== 'string' || (id !== null && typeof id !== 'string' && typeof id !== 'number')) return error(-32600, 'Invalid request.');
  if (!Object.hasOwn(message, 'id')) return new Response(null, { status: 202, headers: { 'Cache-Control': 'no-store' } });
  if (message.method === 'initialize') return reply({ protocolVersion: '2025-03-26', capabilities: { tools: {} }, serverInfo: { name: 'suite-task-calendar', version: '1.0.0' }, instructions: 'Read the shared calendar before scheduling. Dates are planning only; no work runs automatically. Use the returned revision and preserve the same operationId and arguments when checking an uncertain save.' });
  if (message.method === 'ping') return reply({});
  if (message.method === 'tools/list') return reply({ tools });
  if (message.method !== 'tools/call') return error(-32601, 'Method not found.');
  const { name, arguments: args = {} } = message.params || {};
  if (!tools.some(tool => tool.name === name)) return error(-32602, 'Unknown tool.');
  const result = (value, isError = false) => reply({ content: [{ type: 'text', text: JSON.stringify(value) }], isError });
  try {
    if (name === 'list_tasks') listArgs(args);
    else {
      argsOnly(args, ['taskId', 'scheduledDate', 'expectedRevision', 'operationId']);
      if (typeof args.taskId !== 'string' || !validDate(args.scheduledDate) || typeof args.expectedRevision !== 'string' || args.expectedRevision.length > 100 || !/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/.test(args.operationId)) throw new Error('Provide an existing task ID, valid date (or empty string), expectedRevision and UUID operationId.');
    }
  } catch (failure) { return result({ code: 'invalid', error: failure.message }, true); }
  if (!env.DB) return result({ code: 'unavailable', error: 'Shared saving is unavailable. No save was confirmed.' }, true);
  try {
    const current = await snapshot(env.DB, owner);
    if (name === 'list_tasks') {
      const view = compact(current.plan);
      const items = new Map(materialize(current.plan).map(item => [item.id, item]));
      view.tasks = view.tasks.filter(item => matchesApp(items.get(item.id), args.app) && (!args.status || item.status === args.status) && (args.unscheduled === undefined || !item.scheduledDate === args.unscheduled) && (!args.from || item.scheduledDate && item.scheduledDate >= args.from) && (!args.through || item.scheduledDate && item.scheduledDate <= args.through));
      return result(view);
    }
    const plan = structuredClone(current.plan);
    const custom = plan.custom.find(item => item.id === args.taskId);
    if (custom) custom.scheduledDate = args.scheduledDate;
    else if (materialize(plan).some(item => item.id === args.taskId)) plan.overrides[args.taskId] = { ...plan.overrides[args.taskId], scheduledDate: args.scheduledDate };
    else return result({ code: 'not_found', error: 'Task not found. Read list_tasks for current IDs.' }, true);
    const input = { account: owner, operationId: args.operationId, expectedRevision: args.expectedRevision, plan: validatePlan(plan) };
    const response = await saveRequest(env.DB, owner, input, await digest({ tool: name, arguments: args }));
    const data = await response.json();
    return result({ ...(data.plan ? compact(data.plan) : {}), ...(data.receipt ? { receipt: data.receipt } : {}), ...(data.code ? { code: data.code, error: data.error } : {}) }, !response.ok);
  } catch {
    console.error('backlog_mcp_storage_unavailable');
    return result({ code: 'unavailable', error: 'The result could not be confirmed. Keep the operationId and arguments; retry them exactly to check, or read the calendar. Do not assume the save failed.' }, true);
  }
}
