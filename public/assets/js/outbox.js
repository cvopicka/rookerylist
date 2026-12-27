// Offline changes (v0.4.1). When the server can't be reached, these changes are kept on this
// device and sent, in order, as soon as it can be reached again:
//   * adding an item           POST  /api/lists/{id}/items   { title }
//   * checking off / editing   PATCH /api/items/{id}         { completed, important, title, notes, dueDate }
// Both are safe to send twice: adding is "add or bump" on the server and edits are absolute
// values ("completed: true", not "toggle"). Each change is also applied to the saved copy of
// your lists right away (marked pending, shown as ⏳) so the screens show what you did.
// Everything else (new lists, photos, sharing, steps, removing…) needs a connection.
//
// While anything is still waiting, new changes of these kinds join the end of the queue even
// when online, so they can never overtake an older change.
import { local } from './store.js';

const KEY = 'outbox';
const SEQ = 'outbox:seq';
const IDS = 'outbox:ids';         // { "-7": 1234 }: temporary ids of offline-added items → real ids
export const KEEP_KEYS = [KEY, SEQ, IDS, 'outbox:failed', 'meta:owner'];

const ADD = /^\/api\/lists\/(\d+)\/items$/;
const PATCH = /^\/api\/items\/(-?\d+)$/;
const FIELDS = ['title', 'notes', 'dueDate', 'important', 'completed'];
const LIST_KEY = /^api:\/api\/lists\/\d+$/;

let me = { id: null, name: null };
export const setOutboxUser = (user) => { me = user ? { id: user.id, name: user.displayName } : { id: null, name: null }; };

const listeners = [];
/** fn(count) whenever the number of waiting changes may have changed. */
export const onOutboxChange = (fn) => { listeners.push(fn); };
const changed = async () => { const n = (await all()).length; listeners.forEach((fn) => fn(n)); };

// Every read-modify-write of the outbox runs one at a time.
let chain = Promise.resolve();
function locked(fn) {
  const run = chain.then(fn);
  chain = run.catch(() => {});
  return run;
}

const all = async () => (await local.get(KEY)) || [];
export const pendingCount = async () => (await all()).length;
export const hasPending = async () => (await all()).length > 0;
export const nextOp = async () => (await all())[0] || null;

export function queueable(method, path, body) {
  if (!body || typeof body !== 'object') return false;
  const keys = Object.keys(body);
  if (method === 'POST' && ADD.test(path)) return keys.length === 1 && typeof body.title === 'string';
  if (method === 'PATCH' && PATCH.test(path)) return keys.length > 0 && keys.every((k) => FIELDS.includes(k));
  return false;
}

/** Rewrites temporary ids (of items added offline) once the server has given them real ids. */
export async function resolvePath(path) {
  if (!/\/-\d+(\/|$)/.test(path)) return path;
  const ids = (await local.get(IDS)) || {};
  return path.replace(/\/(-\d+)(?=\/|$)/g, (m, t) => (ids[t] ? `/${ids[t]}` : m));
}

/** Keep a change for later; returns a response shaped like the server's. */
export function enqueue(method, path, body) {
  return locked(async () => {
    const ops = await all();
    const seq = ((await local.get(SEQ)) || 0) + 1;
    await local.set(SEQ, seq);
    const op = { seq, method, path, body, at: Date.now(), tries: 0, label: null, tempId: null };
    const result = method === 'POST' ? await applyAdd(op) : await applyPatch(op);
    ops.push(op);
    await local.set(KEY, ops);
    return result;
  }).finally(changed);
}

/** The change was sent (or given up on): take it off the queue. */
export function done(seq) {
  return locked(async () => { await local.set(KEY, (await all()).filter((o) => o.seq !== seq)); }).finally(changed);
}

export function retryLater(seq) {
  return locked(async () => {
    const ops = await all();
    const op = ops.find((o) => o.seq === seq);
    if (op) op.tries += 1;
    await local.set(KEY, ops);
    return op?.tries ?? 0;
  });
}

/** An item added offline now exists on the server: point later changes at its real id. */
export function mapTempId(tempId, realId) {
  return locked(async () => {
    const ids = (await local.get(IDS)) || {};
    ids[tempId] = realId;
    await local.set(IDS, ids);
    const ops = await all();
    for (const o of ops) o.path = o.path.replace(new RegExp(`/${tempId}(?=/|$)`), `/${realId}`);
    await local.set(KEY, ops);
  });
}

/** Nothing waiting any more: temporary ids are no longer needed. */
export const forgetTempIds = () => locked(async () => { if (!(await all()).length) await local.delete(IDS); });

// ---------- applying a change to the saved copy ----------

const clean = (s) => String(s).replace(/[\p{Cc}\s]+/gu, ' ').trim();
const fold = (s) => clean(s).normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
const now = () => new Date().toISOString().replace('T', ' ').slice(0, 23);

async function applyAdd(op) {
  const listId = Number(ADD.exec(op.path)[1]);
  const title = clean(op.body.title);
  op.label = title;
  const key = `api:/api/lists/${listId}`;
  const saved = await local.get(key);
  const items = saved?.data?.items || [];
  const top = Math.min(0, ...items.map((i) => i.position)) - 1;
  let item = items.find((i) => fold(i.title) === fold(title));
  let existing = false;
  let reopened = false;
  if (item) {
    existing = true;
    if (item.completedAt) {
      // Same rule as the server: back on the list, due date and ⭐ cleared, you're the adder.
      reopened = true;
      Object.assign(item, { completedAt: null, completedBy: null, completedById: null, dueDate: null, important: false, addedBy: me.name, addedById: me.id });
    }
    Object.assign(item, { position: top, addedAt: now(), pending: true });
  } else {
    op.tempId = -op.seq;
    item = {
      id: op.tempId, title, notes: null, dueDate: null, important: false,
      completedAt: null, completedBy: null, completedById: null,
      addedAt: now(), addedBy: me.name, addedById: me.id, position: top, version: 0,
      steps: [], alsoOn: [], photos: [], onLists: [], staple: null, pending: true,
    };
    items.unshift(item);
  }
  if (saved) await saveList(key, saved);
  return { item: structuredClone(item), existing, reopened, linked: false, queued: true };
}

function applyFields(item, f) {
  if ('title' in f) item.title = clean(f.title);
  if ('notes' in f) item.notes = f.notes === null || !String(f.notes).trim() ? null : String(f.notes).trim();
  if ('dueDate' in f) item.dueDate = f.dueDate || null;
  if ('important' in f) item.important = !!f.important;
  if ('completed' in f) {
    if (f.completed) {
      if (!item.completedAt) Object.assign(item, { completedAt: now(), completedBy: me.name, completedById: me.id });
      (item.steps || []).forEach((s) => { s.completedAt ||= item.completedAt; });
    } else {
      if (item.completedAt) (item.steps || []).forEach((s) => { s.completedAt = null; });
      Object.assign(item, { completedAt: null, completedBy: null, completedById: null });
    }
  }
}

/** A parent is finished exactly when all of its steps are (same rule as the server). */
function syncParent(item) {
  const open = item.steps.some((s) => !s.completedAt);
  if (!open && !item.completedAt) Object.assign(item, { completedAt: now(), completedBy: me.name, completedById: me.id });
  if (open) Object.assign(item, { completedAt: null, completedBy: null, completedById: null });
}

/** Applies the change to one item (or one of its steps); returns what happened, if found. */
function patchIn(items, id, f) {
  for (const item of items) {
    if (item.id === id) {
      applyFields(item, f);
      item.pending = true;
      return { title: item.title };
    }
    const step = (item.steps || []).find((s) => s.id === id);
    if (step) {
      if ('title' in f) step.title = clean(f.title);
      if ('completed' in f) step.completedAt = f.completed ? (step.completedAt || now()) : null;
      syncParent(item);
      item.pending = true;
      return { title: step.title, parentCompletedAt: item.completedAt };
    }
  }
  return null;
}

async function applyPatch(op) {
  const id = Number(PATCH.exec(op.path)[1]);
  let hit = null;
  // A linked item is on several lists: change it on every saved list it's on.
  for (const key of await local.keys()) {
    if (!LIST_KEY.test(key)) continue;
    const saved = await local.get(key);
    const r = saved?.data?.items ? patchIn(saved.data.items, id, op.body) : null;
    if (r) { hit ??= r; await saveList(key, saved); }
  }
  const all = await local.get('api:/api/everything');
  if (all?.data?.items) {
    const r = patchIn(all.data.items, id, op.body);
    if (r) {
      hit ??= r;
      all.data.items = all.data.items.filter((i) => !i.completedAt);
      await local.set('api:/api/everything', all);
    }
  }
  op.label = hit?.title ?? null;
  const out = { ok: true, version: 0, sameNameElsewhere: [], queued: true };
  if (hit && 'parentCompletedAt' in hit) out.parentCompletedAt = hit.parentCompletedAt;
  return out;
}

/** Saves a changed list and updates its counts on the overview. */
async function saveList(key, saved) {
  // A changed copy no longer matches any server version: make the next sync download it again.
  saved.data.list.rev = -1;
  await local.set(key, saved);
  const overview = await local.get('api:/api/lists');
  const l = overview?.data?.lists?.find((x) => x.id === saved.data.list.id);
  if (l) {
    l.openCount = saved.data.items.filter((i) => !i.completedAt).length;
    l.doneCount = saved.data.items.length - l.openCount;
    await local.set('api:/api/lists', overview);
  }
}
