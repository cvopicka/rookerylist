// JSON API client. Sends the CSRF token on every change and, when the server
// asks for a fresh sign-in (reauth_required), runs the provided confirm step
// and retries once.
//
// Offline copy: successful GETs of the list screens are kept on this device (store.js).
// When the server can't be reached, those GETs are answered from that copy instead, so
// your lists still open in a store with no signal. Adding, checking off and editing items
// offline is kept in the outbox (outbox.js) and sent when the server can be reached again.
import { local } from './store.js';
import { queueable, enqueue, hasPending, resolvePath } from './outbox.js';

const CACHEABLE = [/^\/api\/session$/, /^\/api\/lists$/, /^\/api\/lists\/\d+$/, /^\/api\/everything$/,
  /^\/api\/notices$/, /^\/api\/account\/safety$/, /^\/api\/trash\/lists$/, /^\/api\/guide$/, /^\/api\/about$/];
export const cacheable = (path) => CACHEABLE.some((re) => re.test(path));
let onNetwork = () => {};
/** Called with true/false whenever a request does or doesn't reach the server. */
export const setNetworkListener = (fn) => { onNetwork = fn; };

export class ApiError extends Error {
  constructor(status, code, message, extra = {}) {
    super(message);
    this.status = status;
    this.code = code;
    this.extra = extra;
  }
}

const state = { csrf: null, onReauth: null, onAdminLocked: null };

export const setCsrf = (t) => { state.csrf = t; };
export const setReauthHandler = (fn) => { state.onReauth = fn; };
export const setAdminLockedHandler = (fn) => { state.onAdminLocked = fn; };

// List screens that already show changes still waiting to be sent.
const LIST_DATA = [/^\/api\/lists$/, /^\/api\/lists\/\d+$/, /^\/api\/everything$/];

// The same GET already on its way (two parts of a screen asking at once): share its answer.
const inFlight = new Map();

// Changes made from this device: started (a counter) and still on their way. A screen drawn from
// the saved copy uses them to tell whether the server's answer could be older than your own change.
const changes = { started: 0, open: 0 };
export const changeState = () => ({ ...changes });
function tracked(p) {
  changes.started++;
  changes.open++;
  return p.finally(() => { changes.open--; });
}

/** queue: false is used when sending the outbox itself. */
export function api(method, path, body, opts = {}) {
  if (method !== 'GET') return tracked(request(method, path, body, opts));
  const key = `${path}|${opts.queue !== false}`;
  if (!inFlight.has(key)) {
    inFlight.set(key, request(method, path, body, opts).finally(() => inFlight.delete(key)));
  }
  return inFlight.get(key).then((d) => (d && typeof d === 'object' ? structuredClone(d) : d));
}

async function request(method, path, body, { retry = true, queue = true } = {}) {
  path = await resolvePath(path);
  if (queue && await hasPending()) {
    // Changes are still waiting: new ones join the queue (so they can't overtake older ones),
    // and list screens show the saved copy, which already includes the waiting changes.
    if (method !== 'GET' && queueable(method, path, body)) return enqueue(method, path, body);
    if (method === 'GET' && LIST_DATA.some((re) => re.test(path))) {
      const hit = await local.get(`api:${path}`);
      if (hit) return hit.data;
    }
  }
  const headers = { Accept: 'application/json' };
  if (body !== undefined) headers['Content-Type'] = 'application/json';
  if (method !== 'GET' && state.csrf) headers['X-CSRF-Token'] = state.csrf;
  let res;
  try {
    res = await fetch(path, {
      method,
      headers,
      body: body === undefined ? undefined : JSON.stringify(body),
      credentials: 'same-origin',
      cache: 'no-store',
    });
  } catch {
    return offline(method, path, body, queue);
  }
  // The host itself is down or restarting: treat it like having no connection.
  if ([502, 503, 504].includes(res.status)) return offline(method, path, body, queue);
  onNetwork(true);
  const data = res.status === 204 ? null : await res.json().catch(() => null);
  if (res.ok && method === 'GET' && cacheable(path)) local.set(`api:${path}`, { data, at: Date.now() });
  if (data?.csrfToken) state.csrf = data.csrfToken;
  if (res.ok) return data;

  const code = data?.error || 'error';
  if (code === 'reauth_required' && retry && state.onReauth) {
    await state.onReauth();
    return request(method, path, body, { retry: false, queue });
  }
  if (code === 'admin_locked' && retry && state.onAdminLocked) {
    await state.onAdminLocked();
    return request(method, path, body, { retry: false });
  }
  if (code === 'bad_csrf' && retry) {
    await refreshSession();
    return request(method, path, body, { retry: false, queue });
  }
  throw new ApiError(res.status, code, data?.message || `Request failed (${res.status}).`, data || {});
}

async function offline(method, path, body, queue) {
  onNetwork(false);
  if (queue && method !== 'GET' && queueable(method, path, body)) return enqueue(method, path, body);
  if (method === 'GET' && cacheable(path)) {
    const hit = await local.get(`api:${path}`);
    if (hit) return hit.data;
  }
  throw new ApiError(0, 'offline', method === 'GET'
    ? 'You\'re offline, and this page needs a connection. It will open again when you\'re back online.'
    : 'You\'re offline, so this can\'t be saved right now. Try again when you\'re connected.');
}

/**
 * The answer saved on this device for a GET (null: none). Screens draw this at once, then
 * replace it with the server's answer (lists.js savedFirst), so online feels as quick as offline.
 */
export async function saved(path) {
  if (!cacheable(path)) return null;
  const hit = await local.get(`api:${path}`);
  return hit ? hit.data : null;
}

export async function refreshSession() {
  const s = await api('GET', '/api/session');
  state.csrf = s.csrfToken;
  return s;
}

/** Upload a binary body (e.g. a JPEG photo). Same CSRF/session rules as api(). */
export function apiUpload(path, blob, contentType = 'image/jpeg') {
  return tracked(upload(path, blob, contentType));
}

async function upload(path, blob, contentType) {
  let res;
  try {
    res = await fetch(path, {
      method: 'POST',
      headers: { 'Content-Type': contentType, 'X-CSRF-Token': state.csrf || '', Accept: 'application/json' },
      body: blob,
      credentials: 'same-origin',
    });
  } catch {
    throw new ApiError(0, 'offline', 'Photos need a connection. Add it when you\'re back online.');
  }
  const data = await res.json().catch(() => null);
  if (!res.ok) throw new ApiError(res.status, data?.error || 'error', data?.message || `Upload failed (${res.status}).`);
  return data;
}
