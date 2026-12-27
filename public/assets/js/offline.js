// Offline support. Automatic: there is no "offline mode" to switch on.
//  * While online, a copy of every list you're on is kept on this device and refreshed every
//    minute (only lists that changed are downloaded again), so nothing needs syncing before
//    you walk into a store with no signal.
//  * When the server can't be reached, screens open from that copy and a slim amber bar
//    says so. Adding, checking off and editing items still works: those changes wait in the
//    outbox (outbox.js) and are sent, in order, as soon as the server can be reached again.
//    A change that can no longer be made (say, someone removed the item meanwhile) is listed
//    in the bar afterwards.
//  * Signing out wipes the copy and anything still waiting (the app warns first). Being found
//    signed out (session ended) keeps waiting changes, so they're sent after you sign in again
//    as the same person. Someone else signing in on this device wipes everything first.
import { api, setNetworkListener } from './api.js';
import { local } from './store.js';
import { h, mount } from './dom.js';
import {
  onOutboxChange, pendingCount, nextOp, done, retryLater, mapTempId, forgetTempIds, setOutboxUser, KEEP_KEYS,
} from './outbox.js';

let online = true;
let lastSync = null;
let userId = null;
let syncing = false;
let flushing = false;
let flushAgain = false;
let waiting = 0;
let failed = [];
let flash = null;
let flashTimer = null;
let bar = null;

export const isOnline = () => online;
export { pendingCount };

export function initOffline() {
  bar = document.getElementById('netbar');
  setNetworkListener(setOnline);
  onOutboxChange((n) => {
    waiting = n;
    render();
    if (online && n > 0) flush();
  });
  window.addEventListener('offline', () => setOnline(false));
  window.addEventListener('online', () => sync());
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') sync(); });
  setInterval(() => { if (document.visibilityState === 'visible') sync(); }, 60000);
  if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js').catch(() => { /* not available */ });
  // Ask the browser not to clear this device's copy when space runs low (quietly ignored if refused).
  navigator.storage?.persist?.().catch(() => {});
}

/**
 * Who is signed in (null: nobody). A different person signing in wipes this device's copy
 * first. Nobody signed in drops the saved lists but keeps changes still waiting to be sent.
 */
export async function setOfflineUser(user) {
  const owner = await local.get('meta:owner');
  setOutboxUser(user);
  if (!user) {
    userId = null;
    if (await pendingCount()) await local.clearExcept(KEEP_KEYS);
    else if (owner !== undefined) await local.clear();
  } else {
    if (owner !== user.id) {
      await local.clear();
      await local.set('meta:owner', user.id);
    }
    userId = user.id;
    lastSync = (await local.get('meta:lastSync')) || null;
  }
  failed = (await local.get('outbox:failed')) || [];
  waiting = await pendingCount();
  render();
  // Startup has just asked the server who you are, and the first screen is loading its own data:
  // refresh the copy a moment later, so it never competes with what you're waiting to see.
  // A device with no copy yet starts at once (someone may go offline soon after opening it).
  if (user) setTimeout(() => sync({ justChecked: true }), lastSync ? 2500 : 0);
}

/** Signing out: wipe this device's copy, including anything still waiting to be sent. */
export async function forgetDevice() {
  userId = null;
  setOutboxUser(null);
  await local.clear();
  waiting = 0;
  failed = [];
  render();
}

function setOnline(value) {
  if (value === online) return;
  online = value;
  render();
  if (online) {
    if (!waiting) showFlash('✓ Back online');
    sync();
  }
}

function showFlash(text) {
  clearTimeout(flashTimer);
  flash = text;
  render();
  flashTimer = setTimeout(() => { flash = null; render(); }, 3000);
}

const changes = (n) => `${n} ${n === 1 ? 'change' : 'changes'}`;

function render() {
  if (!bar) return;
  bar.hidden = false;
  if (failed.length) {
    const ok = h('button', { class: 'link' }, 'OK');
    ok.addEventListener('click', async () => { failed = []; await local.delete('outbox:failed'); render(); });
    bar.className = 'netbar problem';
    return mount(bar,
      h('strong', {}, `${failed.length === 1 ? '1 change' : `${failed.length} changes`} made offline couldn't be saved:`),
      h('ul', {}, failed.map((f) => h('li', {}, f.label ? `${f.label}: ${f.message}` : f.message))),
      ok);
  }
  if (!online) {
    bar.className = 'netbar offline';
    const when = lastSync ? new Date(lastSync).toLocaleString(undefined, { weekday: 'short', hour: 'numeric', minute: '2-digit' }) : null;
    return mount(bar, waiting
      ? `📴 Offline · ${changes(waiting)} waiting, sent when you're back online`
      : `📴 Offline · ${when ? `your lists as of ${when}` : 'showing what this phone has saved'}`);
  }
  if (waiting && userId === null) {
    bar.className = 'netbar offline';
    return mount(bar, `⏳ ${changes(waiting)} waiting · sign in again to send them`);
  }
  if (waiting) {
    bar.className = 'netbar offline';
    return mount(bar, `Back online · catching up (${changes(waiting)})…`);
  }
  if (flash) {
    bar.className = 'netbar back';
    return mount(bar, flash);
  }
  bar.hidden = true;
}

/**
 * Send waiting changes, oldest first. Stops (keeping the rest) when the server can't be reached
 * or you're signed out. A change the server refuses is dropped and listed in the bar.
 * Returns true when nothing is left waiting.
 */
export async function flush() {
  if (userId === null) return false;
  if (flushing) { flushAgain = true; return false; }
  flushing = true;
  let sent = 0;
  let stopped = false;
  try {
    do {
      flushAgain = false;
      stopped = await sendWaiting((n) => { sent += n; });
    } while (flushAgain && !stopped);
  } finally {
    flushing = false;
  }
  const left = await pendingCount();
  if (!left) await forgetTempIds();
  if (!left && sent) {
    showFlash('All caught up ✓');
    window.dispatchEvent(new Event('rookery:caughtup')); // screens show the server's version
  }
  return left === 0;
}

/** One pass over the queue. Returns true if it had to stop early. */
async function sendWaiting(count) {
  for (let op = await nextOp(); op; op = await nextOp()) {
    try {
      const r = await api(op.method, op.path, op.body, { queue: false });
      if (op.tempId && r?.item?.id) await mapTempId(op.tempId, r.item.id);
      await done(op.seq);
      count(1);
    } catch (e) {
      // No connection, signed out, or too busy: keep it (and everything after it) for later.
      if (e.code === 'offline' || e.status === 401 || e.status === 429) return true;
      // Server trouble: try again next time, give up after three goes.
      if (e.status >= 500 && (await retryLater(op.seq)) < 3) return true;
      const message = e.status === 404 ? 'it (or its list) was removed while you were offline.' : e.message;
      failed.push({ label: op.label, message });
      await local.set('outbox:failed', failed);
      await done(op.seq);
    }
  }
  return false;
}

/** Refresh this device's copy: first send waiting changes, then download what changed. */
export async function sync({ justChecked = false } = {}) {
  if (syncing || userId === null) return;
  syncing = true;
  try {
    if (!justChecked) await api('GET', '/api/session');
    if (!online) return; // answered from the copy: still offline
    // Never replace the copy while it holds changes the server hasn't got yet.
    if (!(await flush())) return;
    await refreshCopy();
  } catch { /* offline or signed out: next time */ } finally {
    syncing = false;
  }
}

async function refreshCopy() {
  try {
    // The overview the screen loaded seconds ago is still current: don't ask for it again.
    const recent = await local.get('api:/api/lists');
    const { lists } = recent && Date.now() - recent.at < 10_000 ? recent.data : await api('GET', '/api/lists');
    const keep = new Set();
    const stale = [];
    for (const l of lists) {
      const key = `api:/api/lists/${l.id}`;
      keep.add(key);
      const saved = await local.get(key);
      if (saved?.data?.list?.rev !== l.rev) stale.push(l.id);
    }
    // Changed lists, three at a time (each one is a trip to the server).
    for (let i = 0; i < stale.length; i += 3) {
      await Promise.all(stale.slice(i, i + 3).map((id) => api('GET', `/api/lists/${id}`).catch(() => { /* removed meanwhile */ })));
      if (!online) return;
    }
    await Promise.all([api('GET', '/api/everything').catch(() => {}), api('GET', '/api/notices').catch(() => {})]);
    // Forget lists you're no longer on.
    for (const k of await local.keys()) {
      if (/^api:\/api\/lists\/\d+$/.test(k) && !keep.has(k)) await local.delete(k);
    }
    lastSync = Date.now();
    await local.set('meta:lastSync', lastSync);
  } catch { /* offline or signed out: next time */ }
}
