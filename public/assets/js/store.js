// A tiny key/value store on this device (IndexedDB), used to keep a copy of your lists for
// offline use, plus changes made offline that are still waiting to be sent (outbox.js).
// Everything here is wiped when you sign out or another account signs in.
// Every call fails soft: if the browser blocks storage (private mode…), the app simply has
// no offline copy.

const DB = 'rookery';
const STORE = 'cache';
let dbPromise = null;

function open() {
  if (!('indexedDB' in self)) return Promise.resolve(null);
  dbPromise ??= new Promise((resolve) => {
    let req;
    try { req = indexedDB.open(DB, 1); } catch { return resolve(null); }
    req.onupgradeneeded = () => req.result.createObjectStore(STORE);
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => resolve(null);
    req.onblocked = () => resolve(null);
  });
  return dbPromise;
}

function run(mode, fn) {
  return open().then((db) => new Promise((resolve) => {
    if (!db) return resolve(undefined);
    try {
      const tx = db.transaction(STORE, mode);
      const req = fn(tx.objectStore(STORE));
      tx.oncomplete = () => resolve(req?.result);
      tx.onerror = () => resolve(undefined);
      tx.onabort = () => resolve(undefined);
    } catch { resolve(undefined); }
  }));
}

export const local = {
  get: (key) => run('readonly', (s) => s.get(key)),
  set: (key, value) => run('readwrite', (s) => s.put(value, key)),
  delete: (key) => run('readwrite', (s) => s.delete(key)),
  keys: () => run('readonly', (s) => s.getAllKeys()).then((k) => k || []),
  clear: () => run('readwrite', (s) => s.clear()),
  /** Wipe everything except these keys. */
  clearExcept: async (keep) => {
    for (const k of await local.keys()) if (!keep.includes(k)) await local.delete(k);
  },
};
