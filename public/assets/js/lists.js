// Lists, items and steps screens.
import { api, apiUpload, saved, changeState } from './api.js';
import { h, mount, toast, busy, linkBox, shareText, when, switchRow } from './dom.js';

const SORTS = [
  ['newest', 'Newest first'],
  ['manual', 'My order (drag)'],
  ['alpha', 'A to Z'],
  ['due', 'Due date'],
  ['important', 'Important first'],
];
const CLEARS = [[null, 'Never'], [7, 'After 7 days'], [30, 'After 30 days'], [90, 'After 90 days'], [365, 'After a year']];

// ---------- small helpers ----------

// Your lists (from GET /api/lists), kept to tell same-name lists apart: when a shared list has the
// same name as another of your lists, it shows as "Costco · Ben's" everywhere.
let listCache = null;
function remember(lists) { listCache = lists; return lists; }
async function ensureLists() {
  if (listCache) return;
  const copy = await saved('/api/lists');
  const fresh = api('GET', '/api/lists').then((r) => remember(r.lists));
  if (copy) { remember(copy.lists); fresh.catch(() => {}); return; }
  try { await fresh; } catch { listCache = []; }
}

/**
 * Draw a screen from this device's saved copy at once, then from the server's answer.
 * load(get) fetches the screen's data with get(path) (get returns null when there is no copy);
 * show(data) draws it and returns a function telling whether it may be redrawn right now
 * (still on screen, nobody typing or dragging). fresh: true skips the copy (used right after a
 * change you made, so an older copy never flashes back).
 */
async function savedFirst(main, load, show, { fresh = false } = {}) {
  const get = (path) => api('GET', path);
  const fromServer = load(get);
  const started = changeState().started;
  const copy = fresh ? null : await load(saved).catch(() => null);
  if (!copy) {
    mount(main, h('p', { class: 'muted center' }, 'Loading…'));
    let data;
    try { data = await fromServer; } catch (e) { return mount(main, h('p', { class: 'error center' }, e.message)); }
    show(data);
    return;
  }
  const canRedraw = show(copy);
  let data;
  try { data = await fromServer; } catch { return; } // offline or signed out: the copy stays
  if (JSON.stringify(data) === JSON.stringify(copy)) return;
  afterYourChanges(canRedraw, started, () => load(get), show, data);
}

/**
 * Redraw with the server's answer once the screen is idle. If you changed something since that
 * answer was asked for, it may be older than your change: wait until your changes are sent, then
 * ask again (refetch()), so a tick you just made never flips back.
 */
function afterYourChanges(canRedraw, started, refetch, show, data) {
  const later = () => setTimeout(() => afterYourChanges(canRedraw, started, refetch, show, data), 1500);
  if (!canRedraw('shown')) return;
  const now = changeState();
  if (!canRedraw() || now.open > 0) return later();
  if (now.started !== started) {
    refetch().then((d) => afterYourChanges(canRedraw, now.started, refetch, show, d), () => {});
    return;
  }
  show(data);
}

/** For show(): may this screen be redrawn now? canRedraw('shown') only asks whether it is still on screen. */
function redrawCheck(marker, busy = () => false) {
  return (what) => marker.isConnected && (what === 'shown' || (!busy() && !document.querySelector('.dragging, dialog[open]')));
}
function nameOf(l) {
  const full = listCache?.find((x) => x.id === l.id) || l;
  const clash = !full.isOwner && full.ownerName && listCache?.some((x) => x.id !== full.id && fold(x.name) === fold(full.name));
  return clash ? `${full.name} · ${full.ownerName}'s` : (l.name ?? full.name);
}

const store = {
  get(k, d) { try { const v = localStorage.getItem(k); return v === null ? d : JSON.parse(v); } catch { return d; } },
  set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch { /* private mode */ } },
};

function todayStr(offset = 0) {
  const d = new Date();
  d.setDate(d.getDate() + offset);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}

function dueLabel(due) {
  if (!due) return null;
  if (due < todayStr()) return { text: `Overdue · ${shortDate(due)}`, cls: 'due overdue' };
  if (due === todayStr()) return { text: 'Today', cls: 'due today' };
  if (due === todayStr(1)) return { text: 'Tomorrow', cls: 'due' };
  return { text: shortDate(due), cls: 'due' };
}

function shortDate(ymd) {
  const [y, m, d] = ymd.split('-').map(Number);
  const dt = new Date(y, m - 1, d);
  return dt.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: y === new Date().getFullYear() ? undefined : 'numeric' });
}

/** "in 6 days" style label for when trash is emptied (purgeAt is UTC "Y-m-d H:i:s"). */
function purgeWhen(purgeAt) {
  const days = Math.ceil((new Date(purgeAt.replace(' ', 'T') + 'Z') - Date.now()) / 86400000);
  return days <= 0 ? 'soon' : days === 1 ? 'tomorrow' : `in ${days} days`;
}

function sortItems(items, mode) {
  const newest = (a, b) => (b.addedAt || '').localeCompare(a.addedAt || '') || b.id - a.id;
  const cmp = {
    newest,
    manual: (a, b) => a.position - b.position || newest(a, b),
    alpha: (a, b) => a.title.localeCompare(b.title, undefined, { sensitivity: 'base', numeric: true }),
    due: (a, b) => (a.dueDate || '9999').localeCompare(b.dueDate || '9999') || newest(a, b),
    important: (a, b) => Number(b.important) - Number(a.important) || newest(a, b),
  }[mode] || newest;
  return [...items].sort(cmp);
}

const sameName = (a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' }) === 0;

/**
 * Other open things on the list with the same name as `title`: steps inside other
 * open recipes, and plain items. Used for "also check off Carrots in Soup?".
 */
function sameNameMatches(items, title, exceptId) {
  const out = [];
  for (const it of items) {
    if (it.completedAt) continue;
    if (it.id !== exceptId && !it.steps.length && sameName(it.title, title)) out.push({ id: it.id, where: 'on the list' });
    for (const s of it.steps) {
      if (s.id !== exceptId && !s.completedAt && sameName(s.title, title)) out.push({ id: s.id, where: `in ${it.title}` });
    }
  }
  return out;
}

/** Offer (never force) to tick off the same thing elsewhere on this list. */
function offerSameName(items, title, exceptId, after, elsewhere = []) {
  const matches = [...sameNameMatches(items, title, exceptId), ...elsewhere.map((e) => ({ id: e.id, where: `on ${e.listName}` }))];
  if (!matches.length) return false;
  const places = [...new Set(matches.map((m) => m.where))];
  const label = places.length <= 2 ? places.join(' and ') : `${places.slice(0, 2).join(', ')} and ${places.length - 2} more`;
  toast(`Also check off ${title} ${label}?`, 8000, {
    label: 'Yes',
    onClick: async () => {
      try {
        for (const m of matches) await api('PATCH', `/api/items/${m.id}`, { completed: true });
      } catch (e) { toast(e.message); }
      after();
    },
  });
  return true;
}

/**
 * Shrink a photo to at most `max` px on its long side and re-encode it as JPEG.
 * Re-encoding through a canvas also drops EXIF metadata such as GPS location.
 */
async function shrinkPhoto(file, max = 1600, quality = 0.82) {
  const bmp = await createImageBitmap(file, { imageOrientation: 'from-image' });
  const scale = Math.min(1, max / Math.max(bmp.width, bmp.height));
  const w = Math.max(1, Math.round(bmp.width * scale));
  const hgt = Math.max(1, Math.round(bmp.height * scale));
  const canvas = document.createElement('canvas');
  canvas.width = w;
  canvas.height = hgt;
  canvas.getContext('2d').drawImage(bmp, 0, 0, w, hgt);
  bmp.close?.();
  return new Promise((resolve, reject) => canvas.toBlob((b) => (b ? resolve(b) : reject(new Error('Could not process that photo.'))), 'image/jpeg', quality));
}

function showPhoto(url) {
  const dlg = h('dialog', { class: 'photo-view' });
  const close = () => { dlg.close(); dlg.remove(); };
  mount(dlg, h('img', { src: url, alt: 'Photo' }), h('button', { class: 'secondary', onclick: close }, 'Close'));
  dlg.addEventListener('click', (e) => { if (e.target === dlg) close(); });
  document.body.append(dlg);
  dlg.showModal();
}

/**
 * Near-live updates: while a screen is showing and the app is in front, ask the server
 * every 15 s (and when you come back to the app) whether anything changed. pick(changes)
 * returns what this screen cares about; onChange runs when that differs from last time.
 * Only one screen watches at a time.
 */
let stopWatching = () => {};
function watchChanges(stillHere, pick, onChange, ms = 15000) {
  stopWatching();
  let last = null;
  const tick = async () => {
    if (!stillHere()) return stop();
    if (document.visibilityState !== 'visible' || document.querySelector('.dragging, dialog[open]')) return;
    try {
      const c = await api('GET', '/api/changes');
      const sig = JSON.stringify(pick(c));
      if (last !== null && sig !== last) onChange(c);
      last = sig;
    } catch { /* offline or signed out: try again next time */ }
  };
  const onVis = () => { if (document.visibilityState === 'visible') tick(); };
  // Changes made offline have just reached the server: show the server's version.
  const onCaughtUp = () => { if (stillHere()) onChange(null); else stop(); };
  const timer = setInterval(tick, ms);
  document.addEventListener('visibilitychange', onVis);
  window.addEventListener('rookery:caughtup', onCaughtUp);
  function stop() {
    clearInterval(timer);
    document.removeEventListener('visibilitychange', onVis);
    window.removeEventListener('rookery:caughtup', onCaughtUp);
  }
  stopWatching = stop;
  tick();
}

/** Modal dialog; build(close) returns its contents. */
function dialog(build) {
  const dlg = h('dialog', {});
  const close = () => { dlg.close(); dlg.remove(); };
  mount(dlg, build(close));
  document.body.append(dlg);
  dlg.showModal();
  return close;
}

function checkButton(done, label, onToggle) {
  const b = h('button', { class: `check${done ? ' done' : ''}`, 'aria-label': label, 'aria-pressed': done ? 'true' : 'false' }, done ? '✓' : '');
  b.addEventListener('click', (ev) => { ev.stopPropagation(); onToggle(b); });
  return b;
}

function starButton(on, onToggle) {
  const b = h('button', { class: `star${on ? ' on' : ''}`, 'aria-label': on ? 'Marked important' : 'Mark important', 'aria-pressed': on ? 'true' : 'false' }, on ? '★' : '☆');
  b.addEventListener('click', (ev) => { ev.stopPropagation(); onToggle(b); });
  return b;
}

// ---------- home: all lists ----------

export function listsHome(main, user, opts) {
  return savedFirst(main, async (get) => {
    const [l, n, s] = await Promise.all([get('/api/lists'), get('/api/notices'),
      Promise.resolve().then(() => get('/api/account/safety')).catch(() => null)]);
    return l && n ? { lists: l.lists, notices: n.notices, warnings: s?.warnings ?? [], recovery: s?.recovery } : null;
  }, (d) => drawHome(main, user, d), opts);
}

/**
 * Recovery links (v0.6.9): an administrator can always help someone back in, but never quietly.
 * An unused link can be canceled; a used one asks every other device "Was that you?" until answered
 * there. These cards have no "Later": they are rare, and they are about who can get into the account.
 */
function recoveryNotices(recovery, again) {
  if (!recovery) return [];
  const fine = store.get('rookery.recoveryLinkOk', {});
  const links = recovery.links.filter((l) => !fine[l.id]).map((l) => {
    const cancel = h('button', { class: 'danger' }, 'Cancel the link');
    const asked = h('button', { class: 'secondary' }, 'I asked for it');
    const card = h('div', { class: 'card notice warn stack', role: 'status' },
      h('span', {}, `🔑 A recovery link for your account was made by ${l.madeBy} on ${when(l.createdAt)}. `
        + `Whoever opens it can add a passkey and sign in as you until ${when(l.expiresAt)}. `
        + "If you didn't ask for it, or you're back in and don't need it anymore, cancel it."),
      h('div', { class: 'row' }, cancel, asked));
    cancel.addEventListener('click', busy(cancel, async () => {
      try { await api('DELETE', `/api/account/recovery-links/${l.id}`); } catch (e) { if (e.status !== 404) throw e; }
      toast('Canceled. That link no longer works.');
      again();
    }));
    asked.addEventListener('click', () => {
      store.set('rookery.recoveryLinkOk', { ...store.get('rookery.recoveryLinkOk', {}), [l.id]: true });
      card.remove();
    });
    return card;
  });
  const alerts = recovery.alerts.map((a) => {
    const ok = h('button', { class: a.mine ? '' : 'secondary' }, a.mine ? 'OK' : 'Yes, that was me');
    const card = h('div', { class: 'card notice warn stack', role: 'status' });
    ok.addEventListener('click', busy(ok, async () => {
      await api('POST', `/api/account/recovery-alerts/${a.id}/ok`, {});
      card.remove();
    }));
    if (a.mine) {
      mount(card, h('span', {}, `🔑 You are back in with a recovery link from ${a.madeBy}. `
        + 'To keep you safe, your other devices will ask whether this was really you.'), h('div', { class: 'row' }, ok));
      return card;
    }
    const remove = h('button', { class: 'danger' }, 'No, remove it');
    remove.addEventListener('click', busy(remove, async () => {
      await api('POST', `/api/account/recovery-alerts/${a.id}/remove`, {});
      toast('Removed. Anyone using that passkey has been signed out.', 6000);
      again();
    }));
    mount(card,
      h('span', {}, `🔑 On ${when(a.usedAt)}, a recovery link from ${a.madeBy} was used to add a new passkey `
        + `("${a.passkeyName}") to your account. Was that you?`),
      h('div', { class: 'row' }, ok, remove));
    return card;
  });
  return [...alerts, ...links];
}

function drawHome(main, user, { lists, notices, warnings, recovery }) {
  remember(lists);
  const again = () => listsHome(main, user, { fresh: true });
  const recoveryCards = recoveryNotices(recovery, again);

  // Lockout warnings: "Later" hides one on this device for 14 days; it comes back until fixed.
  const snoozed = store.get('rookery.safetySnooze', {});
  const fixes = {
    one_device: [{ href: '#/settings/passkeys', label: 'Add a device' }, { href: '#/settings/totp', label: 'Use an authenticator app', secondary: true }],
    recovery_codes: [{ href: '#/settings/recovery', label: 'Make recovery codes' }],
    only_admin: [{ href: '#/admin/people', label: 'Open Admin' }],
  };
  const warningCards = warnings.filter((w) => !(snoozed[w.code] > Date.now())).map((w) => {
    const fix = (fixes[w.code] || [{ href: '#/settings', label: 'Open Settings' }])
      .map((f) => h('a', { class: f.secondary ? 'btn secondary' : 'btn', href: f.href }, f.label));
    const later = h('button', { class: 'link' }, 'Later');
    const card = h('div', { class: 'card notice warn stack', role: 'status' },
      h('span', {}, `⚠️ ${w.message}`),
      h('div', { class: 'row' }, fix, later));
    later.addEventListener('click', () => {
      store.set('rookery.safetySnooze', { ...store.get('rookery.safetySnooze', {}), [w.code]: Date.now() + 14 * 86400000 });
      card.remove();
    });
    return card;
  });

  const noticeCards = notices.map((n) => {
    const ok = h('button', { class: 'secondary' }, 'OK');
    const card = h('div', { class: 'card notice row nowrap', role: 'status' }, h('span', { class: 'grow' }, `🐧 ${n.message}`), ok);
    ok.addEventListener('click', busy(ok, async () => { await api('POST', `/api/notices/${n.id}/dismiss`, {}); card.remove(); }));
    return card;
  });

  const name = h('input', { id: 'newlist', maxlength: 100, placeholder: 'e.g. Costco', autocomplete: 'off' });
  const staples = h('input', { id: 'newstaples', type: 'checkbox' });
  const add = h('button', { type: 'submit' }, 'Create');
  const form = h('form', { class: 'card stack' },
    h('label', { for: 'newlist' }, 'New list'), h('div', { class: 'row nowrap' }, name, add),
    switchRow(staples, '📌 Staples list', 'Things you buy again and again, added to shopping lists with one tap'));
  form.addEventListener('submit', busy(add, async () => {
    const r = await api('POST', '/api/lists', { name: name.value, kind: staples.checked ? 'staples' : 'normal' });
    location.hash = `#/list/${r.list.id}`;
  }));

  const deleted = h('div', {});
  api('GET', '/api/trash/lists').then(({ lists: gone }) => {
    if (!gone.length) return;
    mount(deleted, h('details', { class: 'card' },
      h('summary', {}, `Recently deleted lists (${gone.length})`),
      h('ul', { class: 'list' }, gone.map((l) => {
        const restore = h('button', { class: 'secondary' }, 'Restore');
        restore.addEventListener('click', busy(restore, async () => {
          await api('POST', `/api/lists/${l.id}/restore`, {});
          toast(`Restored ${l.name}.`);
          again();
        }));
        return h('li', {}, h('div', {}, h('strong', {}, l.name), h('div', { class: 'muted' }, `Deleted for good ${purgeWhen(l.purgeAt)}`)), restore);
      }))));
  }).catch(() => {});

  const card = (l) => h('li', { 'data-id': l.id, class: 'list-row' },
    h('span', { class: 'handle', 'aria-hidden': 'true', title: 'Drag to reorder' }, '⠿'),
    h('a', { href: `#/list/${l.id}`, class: 'list-card' },
      h('span', { class: 'list-name' }, nameOf(l)),
      l.memberCount > 1 ? h('span', { class: 'shared-mark', title: l.isOwner ? `Shared with ${l.memberCount - 1} other(s)` : `${l.ownerName}'s list, shared with you` }, '👥') : null,
      l.private ? h('span', { class: 'shared-mark', title: 'Private: never shared' }, '🔒') : null,
      h('span', { class: 'count', 'aria-label': `${l.openCount} ${l.kind === 'staples' ? 'staples' : 'open'}` }, String(l.openCount))));
  const hiddenLists = lists.filter((l) => l.hidden);
  const shown = lists.filter((l) => !l.hidden);
  const shopping = shown.filter((l) => l.kind !== 'staples');
  const staplesLists = shown.filter((l) => l.kind === 'staples');
  const inAll = shopping.filter((l) => l.showInAll);
  const shopUl = h('ul', { class: 'lists' }, shopping.map(card));
  const stapUl = h('ul', { class: 'lists staples' }, staplesLists.map(card));
  const saveOrder = async () => {
    const ids = [...shopUl.children, ...stapUl.children].map((li) => Number(li.dataset.id)).concat(hiddenLists.map((l) => l.id));
    try { await api('POST', '/api/lists/reorder', { ids }); } catch (e) { toast(e.message); }
  };
  enableDrag(shopUl, saveOrder);
  enableDrag(stapUl, saveOrder);
  const everything = inAll.length > 1 ? h('a', { href: '#/everything', class: 'list-card everything' },
    h('span', { class: 'list-name' }, '🐧 Everything'),
    h('span', { class: 'count' }, '…')) : null;
  if (everything) api('GET', '/api/everything').then(({ items }) => { everything.querySelector('.count').textContent = String(items.reduce((n, i) => n + (i.steps.length ? i.steps.filter((s) => !s.completedAt).length : 1), 0)); }).catch(() => {});

  const hiddenBox = hiddenLists.length ? h('details', { class: 'card' },
    h('summary', {}, `Hidden lists (${hiddenLists.length})`),
    h('ul', { class: 'list' }, hiddenLists.map((l) => {
      const show = h('button', { class: 'secondary' }, 'Show again');
      show.addEventListener('click', busy(show, async () => { await api('PATCH', `/api/lists/${l.id}`, { hidden: false }); again(); }));
      return h('li', {}, h('a', { href: `#/list/${l.id}` }, nameOf(l)), show);
    }))) : null;

  const findInput = h('input', { id: 'find', type: 'search', maxlength: 200, placeholder: 'Search all lists', autocomplete: 'off', 'aria-label': 'Search all lists' });
  const findForm = h('form', { class: 'row nowrap search-row', role: 'search' }, findInput, h('button', { type: 'submit', class: 'secondary', 'aria-label': 'Search' }, '🔍'));
  findForm.addEventListener('submit', (e) => {
    e.preventDefault();
    if (findInput.value.trim()) location.hash = `#/search/${encodeURIComponent(findInput.value.trim())}`;
  });

  const typing = () => name.value || findInput.value || [name, findInput].includes(document.activeElement);
  watchChanges(() => ['', '#', '#/'].includes(location.hash), (c) => c, () => { if (!typing()) again(); });

  const hello = h('h1', {}, `Hi, ${user.displayName}!`);
  mount(main,
    recoveryCards,
    warningCards,
    noticeCards,
    hello,
    lists.length ? findForm : null,
    shown.length
      ? [everything,
         shopping.length ? shopUl : null,
         staplesLists.length ? [h('h2', { class: 'section-title' }, '📌 Staples'), stapUl] : null]
      : h('div', { class: 'card center stack' },
          h('img', { src: '/assets/img/icon.svg', alt: '', width: 96, height: 96 }),
          h('p', {}, 'No lists yet. Make your first one below. Maybe a shopping list?')),
    form, hiddenBox, deleted);
  return redrawCheck(hello, typing);
}

// ---------- one list ----------

export async function listView(main, listId, user) {
  // The copy saved on this device draws at once; the server's answer replaces it if it differs.
  const fromServer = api('GET', `/api/lists/${listId}`);
  const started = changeState().started;
  const copy = await saved(`/api/lists/${listId}`);
  let data = copy;
  if (copy) await ensureLists();
  else {
    mount(main, h('p', { class: 'muted center' }, 'Loading…'));
    try { [data] = await Promise.all([fromServer, ensureLists()]); } catch (e) {
      return mount(main, h('div', { class: 'card stack center' }, h('p', {}, e.message), h('a', { class: 'btn', href: '#/' }, 'Back to lists')));
    }
  }
  const state = { list: data.list, items: data.items };
  const isStaples = () => state.list.kind === 'staples';
  const shared = () => state.list.memberCount > 1;
  const byOther = (id) => id != null && id !== user?.id;
  // "Ana + Ben" (or "Ana + you"): whoever asked for an open item. Empty when it is only you, or when you
  // turned "Show who added items" off in Settings (that only changes what you see).
  const askers = (item) => {
    if (user?.showAddedBy === false) return '';
    const people = [{ id: item.addedById, name: item.addedBy }, ...(item.askedBy || [])].filter((p) => p.id != null && p.name);
    if (!people.some((p) => byOther(p.id))) return '';
    const names = people.map((p) => (p.id === user?.id ? 'you' : p.name));
    return names.length > 3 ? `${names.slice(0, 2).join(' + ')} + ${names.length - 2} more` : names.join(' + ');
  };
  const lastKey = `rookery.addTo.${listId}`;
  let targets = null; // shopping lists for "Add to…", loaded on first use
  const loadTargets = async () => {
    targets ??= remember((await api('GET', '/api/lists')).lists).filter((l) => l.kind !== 'staples' && l.id !== Number(listId));
    return targets;
  };
  const addTo = async (item, target) => {
    const r = await api('POST', `/api/lists/${listId}/items/${item.id}/add-to`, { toListId: target.id });
    store.set(lastKey, target.id);
    const others = item.onLists.filter((l) => l.id !== target.id).map(nameOf);
    const msg = {
      added: `Added ${item.title} to ${target.name}.`,
      reopened: `${item.title} is back on ${target.name}.`,
      already: `${item.title} is already on ${target.name}.`,
      linked: `${item.title} is now on ${[...others, target.name].join(' and ')}. Check it off at either and it's done.`,
    }[r.status];
    if (!item.onLists.some((l) => l.id === target.id)) item.onLists.push({ id: target.id, name: target.name });
    render();
    toast(msg, r.status === 'linked' ? 4500 : 2500);
  };
  const chooseTarget = async (item) => {
    const lists = await loadTargets();
    if (!lists.length) return toast('Make a shopping list first, then you can add staples to it.');
    const dlg = h('dialog', {});
    const close = () => { dlg.close(); dlg.remove(); };
    mount(dlg, h('h2', {}, `Add ${item.title} to…`),
      h('div', { class: 'stack' }, lists.map((l) => h('button', { class: 'secondary big', onclick: async () => { close(); try { await addTo(item, l); } catch (e) { toast(e.message); } } }, nameOf(l)))),
      h('div', { class: 'center' }, h('button', { class: 'link', onclick: close }, 'Cancel')));
    document.body.append(dlg);
    dlg.showModal();
  };
  const openKey = `rookery.completedOpen.${listId}`;
  const foldKey = `rookery.foldedSteps.${listId}`;
  const collapsedSteps = new Set(store.get(foldKey, []));

  const title = h('h1', { class: 'list-title' }, state.list.name);
  const sharedLine = h('p', { class: 'muted shared-line' });
  const optsBtn = h('button', { class: 'secondary', 'aria-expanded': 'false' }, 'Options');
  const peopleBtn = h('button', { class: 'secondary', 'aria-expanded': 'false' });
  const optsPanel = h('div', { hidden: true });
  const peoplePanel = h('div', { hidden: true });
  const toggle = (btn, panel, other, otherBtn, fill) => {
    const show = panel.hidden;
    panel.hidden = !show;
    btn.setAttribute('aria-expanded', String(show));
    if (show) { other.hidden = true; otherBtn.setAttribute('aria-expanded', 'false'); fill(); }
  };
  optsBtn.addEventListener('click', () => toggle(optsBtn, optsPanel, peoplePanel, peopleBtn, () => mount(optsPanel, optionsCard())));
  peopleBtn.addEventListener('click', () => toggle(peopleBtn, peoplePanel, optsPanel, optsBtn, () => peopleCard()));
  const renderHeader = () => {
    title.textContent = state.list.name;
    peopleBtn.textContent = shared() ? `👥 ${state.list.memberCount}` : state.list.private ? '🔒 Private' : (state.list.isOwner ? '👥 Share' : '👥');
    peopleBtn.setAttribute('aria-label', shared() ? `People on this list (${state.list.memberCount})` : 'Share this list');
    sharedLine.textContent = !shared() ? '' : state.list.isOwner
      ? `Shared with ${state.list.memberCount - 1} ${state.list.memberCount === 2 ? 'person' : 'people'}.`
      : `${state.list.ownerName}'s list, shared with you.`;
    sharedLine.hidden = !shared() && !state.list.hidden;
    if (state.list.hidden) sharedLine.textContent += ' Hidden from your lists (Options → Show again).';
  };

  // Quick add: stays focused for rapid entry (shopping-list style).
  const input = h('input', { id: 'additem', maxlength: 500, placeholder: 'Add an item', autocomplete: 'off', enterkeyhint: 'done' });
  const addBtn = h('button', { type: 'submit', 'aria-label': 'Add item' }, 'Add');
  const addForm = h('form', { class: 'add-row' }, input, addBtn);
  addForm.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const text = input.value.trim();
    if (!text) return;
    input.value = '';
    try {
      const { item, existing, reopened, linked, lookAlike } = await api('POST', `/api/lists/${listId}/items`, { title: text });
      state.items = state.items.filter((i) => i.id !== item.id);
      state.items.unshift(item);
      if (state.list.sortMode === 'manual') item.position = Math.min(0, ...state.items.map((i) => i.position)) - 1;
      render();
      const who = askers(item) ? ` (added by ${askers(item)})` : '';
      if (existing) toast(reopened ? `${item.title} was completed: brought it back to the top.` : `${item.title} is already on the list${who}: moved it to the top.`, 3500);
      if (linked) {
        toast(`${item.title} is also on ${item.alsoOn.map(nameOf).join(' and ')}: it's the same item, check it off at either.`, 7000, {
          label: 'Keep separate',
          onClick: async () => {
            try { await api('POST', `/api/lists/${listId}/items/${item.id}/separate`, {}); toast('Made it a separate item.', 2000); refresh(); }
            catch (e) { toast(e.message); }
          },
        });
      }
      if (lookAlike) didYouMean(item, lookAlike);
    } catch (e) { input.value = text; toast(e.message); }
    input.focus();
  });

  // Just added something that looks like an item already here (Kibbles / Kibble): offer the existing one.
  // Ignoring it changes nothing; cleanup later is Options → Find similar items.
  function didYouMean(added, other) {
    const done = other.completedAt ? ' (completed)' : '';
    toast(`Looks like ${other.title}${done}, already on this list.`, 9000, [
      {
        label: `Use ${other.title}`,
        onClick: async () => {
          try {
            const r = await api('POST', `/api/lists/${listId}/items/${added.id}/use-instead`, { instead: other.id });
            state.items = state.items.filter((i) => i.id !== added.id && i.id !== r.item.id);
            state.items.unshift(r.item);
            render();
            toast(r.reopened ? `${r.item.title} brought back to the top.` : `${r.item.title} moved to the top.`, 2500);
          } catch (e) { toast(e.message); refresh(); }
        },
      },
      {
        label: 'Keep both',
        onClick: async () => {
          try { await api('POST', `/api/lists/${listId}/similar/different`, { ids: [added.id, other.id] }); toast('OK, won\'t ask about these again.', 2500); }
          catch (e) { toast(e.message); }
        },
      },
    ]);
  }

  const refresh = async (given) => {
    try {
      const d = given ?? await api('GET', `/api/lists/${listId}`);
      state.items = d.items;
      state.list = d.list;
      renderHeader();
      render();
    } catch (e) {
      if (e.status === 404) { toast('This list is no longer available to you.', 5000); location.hash = '#/'; return; }
      toast(e.message);
    }
  };

  const openUl = h('ul', { class: 'items' });
  const doneWrap = h('div', {});

  function render() {
    title.textContent = state.list.name;
    const open = sortItems(state.items.filter((i) => !i.completedAt), state.list.sortMode);
    const done = [...state.items.filter((i) => i.completedAt)].sort((a, b) => b.completedAt.localeCompare(a.completedAt));
    const emptyMsg = isStaples() ? 'Add the things you buy again and again. Then tap ＋ to put them on a shopping list.' : 'All caught up! Your colony can rest. 🐧';
    mount(openUl, open.length ? open.map((i) => itemRow(i)) : h('li', { class: 'empty muted' }, emptyMsg));
    if (state.list.sortMode === 'manual') enableDrag(openUl, async (ids) => {
      ids.forEach((id, idx) => { const it = state.items.find((x) => x.id === id); if (it) it.position = idx; });
      try { await api('POST', `/api/lists/${listId}/reorder`, { ids }); } catch (e) { toast(e.message); }
    });
    if (!done.length) return mount(doneWrap);
    const det = h('details', { class: 'completed', open: store.get(openKey, false) },
      h('summary', {}, `Completed (${done.length})`),
      h('ul', { class: 'items' }, done.map((i) => itemRow(i))));
    det.addEventListener('toggle', () => store.set(openKey, det.open));
    mount(doneWrap, det);
  }

  function itemRow(item) {
    const done = !!item.completedAt;
    const showSteps = !done && item.steps.length > 0;
    const collapsed = showSteps && collapsedSteps.has(item.id);
    const meta = [];
    if (item.pending) meta.push(waitingMark());
    const due = dueLabel(item.dueDate);
    if (due && !done) meta.push(h('span', { class: due.cls }, due.text));
    if (item.steps.length) meta.push(h('span', {}, `${item.steps.filter((s) => s.completedAt).length} of ${item.steps.length}`));
    if (item.notes) meta.push(h('span', { 'aria-label': 'has notes' }, '📝'));
    if (item.photos?.length) meta.push(h('span', { 'aria-label': `${item.photos.length} photo(s)` }, `📷${item.photos.length > 1 ? item.photos.length : ''}`));
    if (item.alsoOn.length) meta.push(h('span', {}, `also on ${item.alsoOn.map(nameOf).join(', ')}`));
    if (shared() && !done && askers(item)) meta.push(h('span', { class: 'who' }, `added by ${askers(item)}`));
    if (shared() && done && byOther(item.completedById)) meta.push(h('span', { class: 'who' }, `✓ ${item.completedBy}`));
    if (item.staple && !isStaples()) meta.push(h('span', { class: 'staple-mark', title: `From your ${item.staple.name} staples` }, `📌 ${item.staple.name}`));
    if (isStaples() && item.onLists?.length) meta.push(h('span', { class: 'on-list' }, `on ${item.onLists.map(nameOf).join(', ')}`));

    // One entry = the item row plus its steps. Only entries are draggable, so
    // steps always travel with their parent.
    const entry = h('li', { class: 'entry', 'data-id': item.id });
    const row = h('div', { class: `item${done ? ' is-done' : ''}` });
    if (state.list.sortMode === 'manual' && !done) row.append(h('span', { class: 'handle', 'aria-hidden': 'true' }, '⠿'));
    if (isStaples()) {
      const last = store.get(lastKey, null);
      const quick = h('button', { class: 'add-to', 'aria-label': `Add ${item.title} to a shopping list` }, '＋ Add to…');
      if (last && targets) {
        const t = targets.find((l) => l.id === last);
        if (t) quick.textContent = `＋ ${t.name}`;
      }
      quick.addEventListener('click', busy(quick, async () => {
        const lists = await loadTargets();
        const t = lists.find((l) => l.id === store.get(lastKey, null));
        if (t) await addTo(item, t); else await chooseTarget(item);
      }));
      const more = h('button', { class: 'fold', 'aria-label': 'Choose a list' }, '▾');
      more.addEventListener('click', () => chooseTarget(item).catch((e) => toast(e.message)));
      row.append(
        h('a', { class: 'item-main', href: `#/list/${listId}/item/${item.id}` },
          h('span', { class: 'item-title' }, item.title),
          meta.length ? h('span', { class: 'item-meta' }, meta) : null),
        quick, more);
      entry.append(row);
      return entry;
    }

    // Note: Element.append(null) would insert the text "null", so filter.
    row.append(...[
      checkButton(done, done ? `Bring back ${item.title}` : `Complete ${item.title}`, async () => {
        const was = item.completedAt;
        const wasSteps = item.steps.map((s) => s.completedAt);
        item.completedAt = done ? null : new Date().toISOString().slice(0, 19).replace('T', ' ');
        item.steps.forEach((s) => { s.completedAt = done ? null : (s.completedAt || item.completedAt); });
        render();
        let r;
        try { r = await api('PATCH', `/api/items/${item.id}`, { completed: !done }); }
        catch (e) { item.completedAt = was; item.steps.forEach((s, i) => { s.completedAt = wasSteps[i]; }); render(); toast(e.message); return; }
        if (r.queued) { item.pending = true; render(); }
        if (!done && !(item.steps.length === 0 && offerSameName(state.items, item.title, item.id, refresh, r.sameNameElsewhere || []))) toast(`Checked off ${item.title}`, 2000);
      }),
      h('a', { class: 'item-main', href: `#/list/${listId}/item/${item.id}` },
        h('span', { class: 'item-title' }, item.title),
        meta.length ? h('span', { class: 'item-meta' }, meta) : null),
      showSteps ? h('button', {
        class: 'fold', 'aria-expanded': String(!collapsed), 'aria-label': collapsed ? 'Show steps' : 'Hide steps',
        onclick: () => {
          if (collapsed) collapsedSteps.delete(item.id); else collapsedSteps.add(item.id);
          store.set(foldKey, [...collapsedSteps]);
          render();
        },
      }, collapsed ? '▸' : '▾') : null,
      done ? null : starButton(item.important, async () => {
        item.important = !item.important;
        render();
        try { if ((await api('PATCH', `/api/items/${item.id}`, { important: item.important })).queued) { item.pending = true; render(); } }
        catch (e) { item.important = !item.important; render(); toast(e.message); }
      }),
    ].filter(Boolean));
    entry.append(row);

    if (showSteps && !collapsed) {
      entry.append(h('ul', { class: 'substeps' }, item.steps.map((st) => h('li', { class: `substep${st.completedAt ? ' is-done' : ''}` },
        checkButton(!!st.completedAt, st.completedAt ? `Re-open ${st.title}` : `Complete ${st.title}`, async () => {
          const was = st.completedAt;
          st.completedAt = was ? null : 'now';
          render();
          try {
            const r = await api('PATCH', `/api/items/${st.id}`, { completed: !was });
            const finished = !item.completedAt && r.parentCompletedAt;
            item.completedAt = r.parentCompletedAt;
            if (r.queued) item.pending = true;
            render();
            const offered = !was && offerSameName(state.items, st.title, st.id, refresh, r.sameNameElsewhere || []);
            if (finished && !offered) toast(`All steps done: ${item.title} ✓`, 2500);
          } catch (e) { st.completedAt = was; render(); toast(e.message); }
        }),
        h('span', { class: 'item-title' }, st.title)))));
    }
    return entry;
  }

  /** The things still to do, as plain text anyone can read in a message ("☐ Milk"). */
  function listAsText() {
    const open = sortItems(state.items.filter((i) => !i.completedAt), state.list.sortMode);
    const lines = [state.list.name, ''];
    for (const i of open) {
      lines.push(`☐ ${i.title}${i.important ? ' ⭐' : ''}${i.dueDate ? ` (due ${i.dueDate})` : ''}`);
      for (const s of i.steps || []) if (!s.completedAt) lines.push(`    ☐ ${s.title}`);
    }
    if (!open.length) lines.push('Nothing left to do. 🐧');
    return lines.join('\n');
  }

  function optionsCard() {
    const owner = state.list.isOwner;
    const send = h('button', { class: 'secondary' }, '📤 Send this list');
    send.addEventListener('click', busy(send, () => shareText(state.list.name, listAsText())));
    const sendRow = h('div', { class: 'stack' }, h('div', { class: 'row' }, send),
      h('p', { class: 'muted' }, 'Sends what\'s still to do as plain text, through your phone\'s Share (Messages, email…). You choose who gets it.'),
      h('div', { class: 'row' }, h('a', { class: 'btn secondary', href: `#/list/${listId}/similar` }, '🔍 Find similar items')),
      h('p', { class: 'muted' }, 'Look-alikes such as "Kibble" and "Kibbles", to merge into one. Nothing changes until you choose.'));
    const name = h('input', { id: 'lname', value: state.list.name, maxlength: 100 });
    const sort = h('select', { id: 'lsort' }, SORTS.map(([v, t]) => h('option', { value: v, selected: v === state.list.sortMode }, t)));
    const clear = h('select', { id: 'lclear' }, CLEARS.map(([v, t]) => h('option', { value: v ?? '', selected: v === state.list.autoClearDays }, t)));
    const inAllBox = h('input', { id: 'linall', type: 'checkbox', checked: state.list.showInAll });
    const kind = h('select', { id: 'lkind' },
      h('option', { value: 'normal', selected: state.list.kind !== 'staples' }, 'Normal list'),
      h('option', { value: 'staples', selected: state.list.kind === 'staples' }, '📌 Staples list'));
    const privBox = h('input', { id: 'lprivate', type: 'checkbox', checked: state.list.private, disabled: shared() });
    const save = h('button', { type: 'submit' }, 'Save');
    const form = h('form', { class: 'stack' },
      owner ? h('div', {}, h('label', { for: 'lname' }, 'Name'), name) : null,
      h('div', {}, h('label', { for: 'lsort' }, shared() ? 'Sort open items (just for you)' : 'Sort open items'), sort),
      owner ? h('div', {}, h('label', { for: 'lclear' }, 'Delete completed items'), clear) : null,
      owner ? h('div', {}, h('label', { for: 'lkind' }, 'Type of list'), kind) : null,
      owner ? switchRow(privBox, '🔒 Private', shared() ? 'A shared list can\'t be private.' : 'Never share this list (for things like gifts or medical)') : null,
      state.list.kind === 'staples' ? null : switchRow(inAllBox, 'Show this list\'s items in my 🐧 Everything'),
      owner ? null : h('p', { class: 'muted' }, `Only ${state.list.ownerName} can rename this list, change its type or delete it.`),
      save);
    form.addEventListener('submit', busy(save, async () => {
      const r = await api('PATCH', `/api/lists/${listId}`, {
        ...(owner ? { name: name.value, autoClearDays: clear.value === '' ? null : Number(clear.value), kind: kind.value, private: privBox.checked } : {}),
        sortMode: sort.value,
        ...(state.list.kind === 'staples' ? {} : { showInAll: inAllBox.checked }),
      });
      state.list = { ...state.list, ...r.list };
      optsPanel.hidden = true;
      renderHeader();
      render();
      toast('Saved.');
    }));

    const hide = h('button', { class: 'secondary' }, state.list.hidden ? 'Show in my lists again' : 'Hide from my lists');
    hide.addEventListener('click', busy(hide, async () => {
      const r = await api('PATCH', `/api/lists/${listId}`, { hidden: !state.list.hidden });
      state.list = { ...state.list, ...r.list };
      optsPanel.hidden = true;
      renderHeader();
      toast(state.list.hidden ? 'Hidden. Find it under "Hidden lists" at the bottom of your lists.' : 'Back in your lists.', 4000);
    }));
    if (!owner) return h('section', { class: 'card stack' }, sendRow, h('hr', {}), form, h('hr', {}), h('div', { class: 'row' }, hide));

    const clearNow = h('button', { class: 'secondary' }, 'Clear completed now');
    clearNow.addEventListener('click', busy(clearNow, async () => {
      const r = await api('POST', `/api/lists/${listId}/clear-completed`, {});
      state.items = state.items.filter((i) => !i.completedAt);
      render();
      toast(`Moved ${r.removed} completed item(s) to the trash.`);
    }));
    const reallyDelete = async () => {
      await api('DELETE', `/api/lists/${listId}`);
      const name = state.list.name;
      location.hash = '#/';
      toast(`Deleted ${name}.`, 6000, {
        label: 'Undo',
        onClick: async () => { await api('POST', `/api/lists/${listId}/restore`, {}); location.hash = `#/list/${listId}`; },
      });
    };
    let del;
    if (shared()) {
      // Others use this list too: offer to hand it over instead of deleting it for everyone.
      del = h('button', { class: 'danger' }, 'Delete this list');
      del.addEventListener('click', busy(del, async () => {
        const { members } = await api('GET', `/api/lists/${listId}/members`);
        const heirs = members.filter((m) => !m.isOwner && m.active);
        dialog((close) => [
          h('h2', {}, `Delete ${state.list.name}?`),
          h('p', {}, 'Other people use this list too. You can give it to one of them and leave, or delete it for everyone.'),
          h('div', { class: 'stack' },
            heirs.map((m) => h('button', { class: 'secondary big', onclick: async () => {
              close();
              try {
                await api('POST', `/api/lists/${listId}/transfer`, { userId: m.id, leave: true });
                location.hash = '#/';
                toast(`${state.list.name} now belongs to ${m.displayName}. You have left it.`, 5000);
              } catch (e) { toast(e.message); }
            } }, `Give it to ${m.displayName} instead`)),
            h('button', { class: 'danger', onclick: async () => { close(); try { await reallyDelete(); } catch (e) { toast(e.message); } } },
              'Delete for everyone (trash, 7 days)')),
          h('div', { class: 'center' }, h('button', { class: 'link', onclick: close }, 'Cancel')),
        ]);
      }));
    } else {
      del = confirmButton('Delete this list', 'Tap again: it goes to the trash for 7 days', reallyDelete);
    }
    // Merge this list into another one: only your own, unshared, not-private lists.
    let merge = null;
    if (!shared() && !state.list.private) {
      merge = h('button', { class: 'secondary' }, 'Merge into another list…');
      merge.addEventListener('click', busy(merge, async () => {
        const all = remember((await api('GET', '/api/lists')).lists);
        const targets = all.filter((l) => l.id !== Number(listId) && l.kind === state.list.kind);
        if (!targets.length) return toast(state.list.kind === 'staples' ? 'You have no other 📌 staples list to merge into.' : 'You have no other list to merge into.');
        const n = state.items.length;
        const confirmMerge = (t, close) => {
          const theirs = !t.isOwner;
          mount(dlgBody,
            h('h2', {}, `Merge into ${nameOf(t)}?`),
            h('ul', {},
              h('li', {}, `${n === 1 ? 'The 1 item' : `All ${n} items`} from "${state.list.name}" move${n === 1 ? 's' : ''} to "${nameOf(t)}".`),
              theirs ? h('li', {}, 'That list is ', h('strong', {}, `${t.ownerName}'s`), `. Your items become part of it: everyone on it can see and change them, and only ${t.ownerName} can rename or delete it. If you leave it later, the items stay there.`) : null,
              h('li', {}, 'Things on both lists are combined into one (kept open if either is still to do; notes, steps and photos come along).'),
              h('li', {}, `"${state.list.name}" is then empty and goes to your recently deleted lists. This can't be undone.`)),
            h('div', { class: 'stack' },
              h('button', { class: 'big', onclick: async () => {
                close();
                try {
                  const r = await api('POST', `/api/lists/${listId}/merge`, { intoListId: t.id });
                  listCache = null;
                  location.hash = `#/list/${t.id}`;
                  const moved = r.merged.moved + r.merged.combined;
                  toast(`Merged ${moved} item${moved === 1 ? '' : 's'} into ${t.name}.`, 4000);
                } catch (e) { toast(e.message); }
              } }, `Merge into ${nameOf(t)}`)),
            h('div', { class: 'center' }, h('button', { class: 'link', onclick: close }, 'Cancel')));
        };
        let dlgBody;
        dialog((close) => {
          dlgBody = h('div', { class: 'stack' },
            h('h2', {}, `Merge "${state.list.name}" into…`),
            h('p', { class: 'muted' }, 'Pick the list to keep.'),
            h('div', { class: 'stack' }, targets.map((t) => h('button', { class: 'secondary big', onclick: () => confirmMerge(t, close) },
              `${t.private ? '🔒 ' : ''}${nameOf(t)}${t.memberCount > 1 ? ' 👥' : ''}`))),
            h('div', { class: 'center' }, h('button', { class: 'link', onclick: close }, 'Cancel')));
          return [dlgBody];
        });
      }));
    }
    return h('section', { class: 'card stack' }, sendRow, h('hr', {}), form, h('hr', {}), h('div', { class: 'row' }, clearNow, hide, merge, del));
  }

  async function peopleCard() {
    mount(peoplePanel, h('p', { class: 'muted center' }, 'Loading…'));
    let info;
    try { info = await api('GET', `/api/lists/${listId}/members`); } catch (e) { return mount(peoplePanel, h('p', { class: 'error' }, e.message)); }
    const reload = async () => { await refresh(); peopleCard(); };
    const owner = info.isOwner;

    const rows = info.members.map((m) => {
      const me = m.id === user?.id;
      const actions = [];
      if (owner && !m.isOwner) {
        if (m.active) {
          const give = confirmButton('Make owner', `Tap again: give ${state.list.name} to ${m.displayName}`, async () => {
            await api('POST', `/api/lists/${listId}/transfer`, { userId: m.id });
            toast(`${m.displayName} owns ${state.list.name} now. You are still on it.`, 4000);
            await reload();
          });
          give.classList.replace('danger', 'secondary');
          actions.push(give);
        }
        actions.push(confirmButton('Remove', 'Tap again to remove', async () => {
          await api('DELETE', `/api/lists/${listId}/members/${m.id}`);
          toast(`Took ${m.displayName} off ${state.list.name}.`);
          await reload();
        }));
      }
      return h('li', {},
        h('div', {}, h('strong', {}, m.displayName), m.isOwner ? h('span', { class: 'tag' }, 'owner') : null,
          me ? h('span', { class: 'tag' }, 'you') : null, m.active ? null : h('span', { class: 'tag' }, 'inactive')),
        actions.length ? h('div', { class: 'row' }, actions) : null);
    });

    const linkArea = h('div', { class: 'stack' });
    let shareBtn = null;
    if (owner && state.list.private) {
      shareBtn = h('p', { class: 'muted' }, '🔒 This list is private, so it can\'t be shared. To share it, turn off Private in Options first.');
    } else if (owner) {
      shareBtn = h('button', {}, '＋ Invite someone with a link');
      shareBtn.addEventListener('click', busy(shareBtn, async () => {
        const r = await api('POST', `/api/lists/${listId}/share`, {});
        mount(linkArea,
          h('p', {}, 'Have them scan this code with their phone, or send them the link. They need a RookeryList account and must be signed in.'),
          h('img', { class: 'qr', src: r.qr, alt: 'QR code to join this list' }),
          h('p', { class: 'muted' }, `Works once · expires in ${r.days} days · make one link per person`),
          linkBox(r.link, 'Or send this link:'));
      }));
    }
    const pending = owner && info.shares.length ? h('details', {},
      h('summary', {}, `Unused invite links (${info.shares.length})`),
      h('ul', { class: 'list' }, info.shares.map((sh) => {
        const cancel = h('button', { class: 'secondary' }, 'Cancel');
        cancel.addEventListener('click', busy(cancel, async () => { await api('DELETE', `/api/lists/${listId}/shares/${sh.id}`, {}); peopleCard(); }));
        return h('li', {}, h('span', { class: 'muted' }, `Expires ${purgeWhen(sh.expiresAt)}`), cancel);
      }))) : null;

    let leave = null;
    if (!owner) {
      leave = confirmButton('Leave this list', 'Tap again: you will no longer see it', async () => {
        await api('DELETE', `/api/lists/${listId}/members/${user.id}`);
        location.hash = '#/';
        toast(`You left ${state.list.name}. ${state.list.ownerName} can invite you again.`, 5000);
      });
    }

    mount(peoplePanel, h('section', { class: 'card stack' },
      h('h2', {}, 'People on this list'),
      h('p', { class: 'muted' }, owner
        ? 'Everyone here can add, change, check off and remove items. Only you can rename or delete the list, or invite people.'
        : `Everyone here can add, change, check off and remove items. ${state.list.ownerName} owns the list. Want someone else on it? Ask ${state.list.ownerName}: only the owner can invite people.`),
      h('ul', { class: 'list' }, rows),
      shareBtn, linkArea, pending,
      leave ? h('div', { class: 'row' }, leave) : null,
      owner && shared() ? h('p', { class: 'muted' }, 'To leave a list you own, make someone else the owner first, or delete it (you can give it away from there).') : null));
  }

  mount(main,
    h('div', { class: 'row spread' }, h('a', { href: '#/', class: 'back' }, '‹ Lists'), h('div', { class: 'row nowrap' }, peopleBtn, optsBtn)),
    title, sharedLine, isStaples() ? h('p', { class: 'muted' }, '📌 Staples: tap ＋ to add something to a shopping list.') : null,
    optsPanel, peoplePanel, addForm, openUl, doneWrap,
    h('a', { class: 'trash-link', href: `#/list/${listId}/trash` }, '🗑 Trash'));
  renderHeader();
  render();
  // Someone else changed this list? Reload it (but not while you are typing in it).
  watchChanges(() => location.hash === `#/list/${listId}`,
    (c) => c.lists.find((l) => l.id === Number(listId))?.rev ?? 'gone',
    () => { if (document.activeElement !== input || !input.value) refresh(); });
  if (isStaples()) loadTargets().then(render).catch(() => {}); // fills in "＋ Costco" labels
  if (!state.items.length) input.focus();
  if (copy) {
    const again = () => api('GET', `/api/lists/${listId}`);
    fromServer.then((d) => {
      if (JSON.stringify(d) !== JSON.stringify(copy)) afterYourChanges(redrawCheck(title), started, again, refresh, d);
    }, (e) => { if (e.status === 404 && title.isConnected) refresh(); });
  }
}

/** ⏳ on an item changed offline, until the change reaches the server. */
const waitingMark = () => h('span', { class: 'waiting', title: 'Changed offline: waiting to be sent', 'aria-label': 'waiting to be sent' }, '⏳');

/** Danger button that needs a second tap within 4 s. */
function confirmButton(label, confirmLabel, action) {
  const b = h('button', { class: 'danger' }, label);
  let armed = null;
  b.addEventListener('click', busy(b, async () => {
    if (!armed) {
      b.textContent = confirmLabel;
      armed = setTimeout(() => { armed = null; b.textContent = label; }, 4000);
      return;
    }
    clearTimeout(armed);
    await action();
  }));
  return b;
}

/**
 * Touch-friendly drag-to-reorder using the ⠿ handle. Calls onDone(ids) with the new order.
 * Listeners live on window: moving the row in the DOM drops pointer capture, so
 * handle-level listeners would miss the final pointerup.
 */
function enableDrag(ul, onDone) {
  ul.querySelectorAll('.handle').forEach((handle) => {
    handle.addEventListener('pointerdown', (ev) => {
      const li = handle.closest('li');
      ev.preventDefault();
      li.classList.add('dragging');
      const move = (e) => {
        if (e.pointerId !== ev.pointerId) return;
        e.preventDefault();
        const prev = li.previousElementSibling;
        const next = li.nextElementSibling;
        if (prev && e.clientY < prev.getBoundingClientRect().top + prev.offsetHeight / 2) ul.insertBefore(li, prev);
        else if (next && e.clientY > next.getBoundingClientRect().top + next.offsetHeight / 2) ul.insertBefore(next, li);
      };
      const up = (e) => {
        if (e.pointerId !== ev.pointerId) return;
        window.removeEventListener('pointermove', move);
        window.removeEventListener('pointerup', up);
        window.removeEventListener('pointercancel', up);
        li.classList.remove('dragging');
        onDone([...ul.querySelectorAll(':scope > li[data-id]')].map((x) => Number(x.dataset.id)));
      };
      window.addEventListener('pointermove', move, { passive: false });
      window.addEventListener('pointerup', up);
      window.addEventListener('pointercancel', up);
    });
  });
}

// ---------- one item ----------

export async function itemView(main, listId, itemId) {
  mount(main, h('p', { class: 'muted center' }, 'Loading…'));
  let data, lists;
  try {
    [data, { lists }] = await Promise.all([api('GET', `/api/lists/${listId}`), api('GET', '/api/lists')]);
    remember(lists);
  } catch (e) { return mount(main, h('p', { class: 'error center' }, e.message)); }
  const item = data.items.find((i) => i.id === Number(itemId));
  if (!item) return mount(main, h('div', { class: 'card stack center' }, h('p', {}, 'That item is no longer on this list.'), h('a', { class: 'btn', href: `#/list/${listId}` }, 'Back')));
  const back = () => { location.hash = `#/list/${listId}`; };
  const patch = async (fields) => {
    try { await api('PATCH', `/api/items/${item.id}`, fields); Object.assign(item, fields); }
    catch (e) { toast(e.message); throw e; }
  };

  // Title (saves when you leave the field)
  const titleIn = h('textarea', { id: 'ititle', class: 'title-input', rows: 1, maxlength: 500, 'aria-label': 'Item' }, item.title);
  titleIn.addEventListener('change', () => {
    if (titleIn.value.trim() && titleIn.value.trim() !== item.title) patch({ title: titleIn.value }).then(() => toast('Saved.', 1500)).catch(() => {});
  });

  const header = h('div', { class: 'row nowrap item-head' },
    data.list.kind === 'staples' ? null : checkButton(!!item.completedAt, item.completedAt ? 'Bring back' : 'Complete', async () => {
      await patch({ completed: !item.completedAt }).catch(() => {});
      back();
    }),
    titleIn,
    starButton(item.important, async () => {
      await patch({ important: !item.important }).catch(() => {});
      itemView(main, listId, itemId);
    }));

  // Steps
  const stepsUl = h('ul', { class: 'items steps' });
  const renderSteps = () => mount(stepsUl, item.steps.map((s) => {
    const del = h('button', { class: 'link', 'aria-label': `Delete step ${s.title}` }, '✕');
    del.addEventListener('click', busy(del, async () => {
      await api('DELETE', `/api/items/${s.id}`);
      item.steps = item.steps.filter((x) => x.id !== s.id);
      renderSteps();
    }));
    return h('li', { class: `item${s.completedAt ? ' is-done' : ''}` },
      checkButton(!!s.completedAt, s.completedAt ? `Re-open ${s.title}` : `Complete ${s.title}`, async () => {
        const was = s.completedAt;
        s.completedAt = was ? null : 'now';
        renderSteps();
        try {
          const r = await api('PATCH', `/api/items/${s.id}`, { completed: !was });
          const offered = !was && offerSameName(data.items, s.title, s.id, () => itemView(main, listId, itemId), r.sameNameElsewhere || []);
          if (!!r.parentCompletedAt !== !!item.completedAt) {
            if (r.parentCompletedAt && !offered) toast(`All steps done: ${item.title} ✓`, 2500);
            itemView(main, listId, itemId); // refresh the item's own checkmark
          }
        } catch (e) { s.completedAt = was; renderSteps(); toast(e.message); }
      }),
      h('span', { class: 'item-main item-title' }, s.title), del);
  }));
  const stepIn = h('input', { id: 'istep', maxlength: 500, placeholder: 'Add a step (e.g. carrots)', autocomplete: 'off', enterkeyhint: 'done' });
  const stepForm = h('form', { class: 'add-row' }, stepIn, h('button', { type: 'submit' }, 'Add'));
  stepForm.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const t = stepIn.value.trim();
    if (!t) return;
    stepIn.value = '';
    try {
      const { step } = await api('POST', `/api/items/${item.id}/steps`, { title: t });
      item.steps.push(step);
      item.completedAt = null;
      renderSteps();
    } catch (e) { stepIn.value = t; toast(e.message); }
    stepIn.focus();
  });
  renderSteps();

  // Due date + notes
  const due = h('input', { id: 'idue', type: 'date', value: item.dueDate || '' });
  due.addEventListener('change', () => patch({ dueDate: due.value || null }).then(() => toast('Saved.', 1500)).catch(() => {}));
  const clearDue = h('button', { class: 'link' }, 'Clear');
  clearDue.addEventListener('click', () => { due.value = ''; due.dispatchEvent(new Event('change')); });
  const notes = h('textarea', { id: 'inotes', rows: 4, maxlength: 10000, placeholder: 'Brand, size, price, where to find it…' }, item.notes || '');
  notes.addEventListener('change', () => patch({ notes: notes.value }).then(() => toast('Saved.', 1500)).catch(() => {}));

  // Photos
  const photoGrid = h('div', { class: 'photos' });
  // Two inputs: Android's photo picker (plain accept="image/*") offers no camera, so the
  // camera gets its own button with capture="environment" (opens the rear camera directly).
  const fileIn = h('input', { type: 'file', accept: 'image/*', hidden: true });
  const camIn = h('input', { type: 'file', accept: 'image/*', capture: 'environment', hidden: true });
  const takePhoto = h('button', { class: 'secondary' }, '📷 Take photo');
  const addPhoto = h('button', { class: 'secondary' }, '🖼 Choose from gallery');
  takePhoto.addEventListener('click', () => camIn.click());
  addPhoto.addEventListener('click', () => fileIn.click());
  const photoButtons = h('div', { class: 'row' }, takePhoto, addPhoto);
  const renderPhotos = () => {
    mount(photoGrid, item.photos.map((p) => {
      const del = h('button', { class: 'photo-del', 'aria-label': 'Delete photo' }, '✕');
      del.addEventListener('click', busy(del, async () => {
        await api('DELETE', `/api/photos/${p.id}`);
        item.photos = item.photos.filter((x) => x.id !== p.id);
        renderPhotos();
      }));
      return h('div', { class: 'photo' },
        h('img', { src: p.url, alt: `Photo of ${item.title}`, loading: 'lazy', onclick: () => showPhoto(p.url) }), del);
    }));
    photoButtons.hidden = item.photos.length >= 4;
  };
  const upload = async (input) => {
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    takePhoto.disabled = addPhoto.disabled = true;
    const label = takePhoto.textContent;
    takePhoto.textContent = 'Uploading…';
    try {
      const blob = await shrinkPhoto(file);
      const { photo } = await apiUpload(`/api/items/${item.id}/photos`, blob);
      item.photos.push(photo);
      renderPhotos();
    } catch (e) { toast(e.message); }
    takePhoto.disabled = addPhoto.disabled = false;
    takePhoto.textContent = label;
  };
  fileIn.addEventListener('change', () => upload(fileIn));
  camIn.addEventListener('change', () => upload(camIn));
  renderPhotos();

  // Move / copy
  const others = lists.filter((l) => l.id !== Number(listId));
  const target = h('select', { id: 'itarget' }, others.map((l) => h('option', { value: l.id }, nameOf(l))));
  const moveBtn = h('button', { class: 'secondary' }, 'Move');
  const copyBtn = h('button', { class: 'secondary' }, 'Copy');
  moveBtn.addEventListener('click', busy(moveBtn, async () => {
    await api('POST', `/api/lists/${listId}/items/${item.id}/move`, { toListId: Number(target.value) });
    toast(`Moved to ${target.selectedOptions[0].textContent}.`);
    back();
  }));
  copyBtn.addEventListener('click', busy(copyBtn, async () => {
    await api('POST', `/api/lists/${listId}/items/${item.id}/copy`, { toListId: Number(target.value) });
    toast(`Copied to ${target.selectedOptions[0].textContent}.`);
  }));

  const removeAll = item.alsoOn.length ? confirmButton(`Remove from all ${item.alsoOn.length + 1} lists`, 'Tap again to confirm', async () => {
    const ids = [Number(listId), ...item.alsoOn.map((l) => l.id)];
    for (const id of ids) await api('DELETE', `/api/lists/${id}/items/${item.id}`);
    back();
    toast(`Moved ${item.title} to the trash on all lists.`, 6000, {
      label: 'Undo',
      onClick: async () => {
        for (const id of ids) await api('POST', `/api/lists/${id}/trash/${item.id}/restore`, {});
        window.dispatchEvent(new HashChangeEvent('hashchange'));
      },
    });
  }) : null;
  const remove = confirmButton(item.alsoOn.length ? 'Remove from this list' : 'Move to trash', 'Tap again to confirm', async () => {
    await api('DELETE', `/api/lists/${listId}/items/${item.id}`);
    back();
    toast(`Moved ${item.title} to the trash.`, 6000, {
      label: 'Undo',
      onClick: async () => { await api('POST', `/api/lists/${listId}/trash/${item.id}/restore`, {}); location.hash = `#/list/${listId}`; window.dispatchEvent(new HashChangeEvent('hashchange')); },
    });
  });

  // Added offline and not on the server yet: only the basics can be changed until it is.
  const notSent = item.id < 0;
  mount(main,
    h('a', { href: `#/list/${listId}`, class: 'back' }, `‹ ${data.list.name}`),
    h('section', { class: 'card stack' }, header,
      notSent ? h('p', { class: 'muted' }, '⏳ Added while offline. Steps, photos, moving and removing work once it has been sent.') : null,
      item.alsoOn.length ? h('p', { class: 'muted' }, `Also on: ${item.alsoOn.map(nameOf).join(', ')}. Checking it off here checks it off there too.`) : null),
    notSent ? null : h('section', { class: 'card stack' }, h('h2', {}, 'Steps'), stepsUl, stepForm),
    notSent ? null : h('section', { class: 'card stack' }, h('h2', {}, 'Photos'), photoGrid, photoButtons, fileIn, camIn),
    h('section', { class: 'card stack' },
      h('div', {}, h('label', { for: 'idue' }, 'Due date'), h('div', { class: 'row nowrap' }, due, clearDue)),
      h('div', {}, h('label', { for: 'inotes' }, 'Notes'), notes)),
    others.length && !notSent ? h('section', { class: 'card stack' }, h('h2', {}, data.list.isOwner ? 'Move or copy' : 'Copy'),
      h('div', {}, h('label', { for: 'itarget' }, 'To list'), target),
      h('div', { class: 'row' }, data.list.isOwner ? moveBtn : null, copyBtn),
      data.list.isOwner ? null : h('p', { class: 'muted' }, `Only ${data.list.ownerName} can move things off this list. You can copy them to one of your lists.`)) : null,
    notSent ? null : h('section', { class: 'card row' }, remove, removeAll));
}

// ---------- a list's trash ----------

export async function trashView(main, listId, user) {
  mount(main, h('p', { class: 'muted center' }, 'Loading…'));
  let data;
  try { data = await api('GET', `/api/lists/${listId}/trash`); } catch (e) { return mount(main, h('p', { class: 'error center' }, e.message)); }
  const reload = () => trashView(main, listId, user);
  const isOwner = data.list.isOwner; // server enforces anyway
  const rows = data.items.map((i) => {
    const restore = h('button', { class: 'secondary' }, 'Restore');
    restore.addEventListener('click', busy(restore, async () => {
      await api('POST', `/api/lists/${listId}/trash/${i.id}/restore`, {});
      toast(`Restored ${i.title}.`);
      reload();
    }));
    const forever = isOwner ? confirmButton('Delete now', 'Tap again: gone for good', async () => {
      await api('DELETE', `/api/lists/${listId}/trash/${i.id}`);
      reload();
    }) : null;
    return h('li', {},
      h('div', {}, h('strong', {}, i.title), i.stepCount ? h('span', { class: 'tag' }, `${i.stepCount} steps`) : null,
        h('div', { class: 'muted' }, `${i.deletedBy ? `Removed by ${i.deletedBy} · ` : 'Cleared automatically · '}deleted for good ${purgeWhen(i.purgeAt)}`)),
      h('div', { class: 'row' }, restore, forever));
  });
  const empty = isOwner && rows.length ? confirmButton('Empty trash', 'Tap again: delete everything here for good', async () => {
    await api('DELETE', `/api/lists/${listId}/trash`);
    reload();
  }) : null;
  mount(main,
    h('a', { href: `#/list/${listId}`, class: 'back' }, `‹ ${data.list.name}`),
    h('h1', {}, '🗑 Trash'),
    h('p', { class: 'muted' }, `Removed items stay here for ${data.trashDays} days, then they are deleted for good.`),
    rows.length ? h('section', { class: 'card' }, h('ul', { class: 'list' }, rows)) : h('div', { class: 'card center muted' }, 'The trash is empty.'),
    empty ? h('section', { class: 'card' }, empty) : null);
}

// ---------- everything: all open items from all shopping lists ----------

export function everythingView(main, opts) {
  return savedFirst(main, async (get) => {
    const [e] = await Promise.all([get('/api/everything'), ensureLists()]);
    return e ? e.items : null;
  }, (items) => drawEverything(main, items), opts);
}

function drawEverything(main, items) {
  const reload = () => everythingView(main, { fresh: true });

  const row = (item) => {
    const meta = [];
    if (item.pending) meta.push(waitingMark());
    meta.push(h('span', { class: 'staple-mark' }, item.lists.map(nameOf).join(' · ')));
    const due = dueLabel(item.dueDate);
    if (due) meta.push(h('span', { class: due.cls }, due.text));
    if (item.steps.length) meta.push(h('span', {}, `${item.steps.filter((s) => s.completedAt).length} of ${item.steps.length}`));
    if (item.notes) meta.push(h('span', {}, '📝'));
    if (item.photos.length) meta.push(h('span', {}, '📷'));
    const entry = h('li', { class: 'entry' });
    entry.append(h('div', { class: 'item' }, ...[
      checkButton(false, `Complete ${item.title}`, async () => {
        try {
          const r = await api('PATCH', `/api/items/${item.id}`, { completed: true });
          entry.remove();
          if (!(item.steps.length === 0 && offerSameName(items, item.title, item.id, reload, r.sameNameElsewhere || []))) toast(`Checked off ${item.title}`, 2000);
        } catch (e) { toast(e.message); }
      }),
      h('a', { class: 'item-main', href: `#/list/${item.lists[0].id}/item/${item.id}` },
        h('span', { class: 'item-title' }, item.title), h('span', { class: 'item-meta' }, meta)),
      item.important ? h('span', { class: 'star on', 'aria-label': 'important' }, '★') : null,
    ].filter(Boolean)));
    if (item.steps.length) {
      entry.append(h('ul', { class: 'substeps' }, item.steps.map((st) => h('li', { class: `substep${st.completedAt ? ' is-done' : ''}` },
        checkButton(!!st.completedAt, st.completedAt ? `Re-open ${st.title}` : `Complete ${st.title}`, async () => {
          try {
            const r = await api('PATCH', `/api/items/${st.id}`, { completed: !st.completedAt });
            if (!st.completedAt && offerSameName(items, st.title, st.id, reload, r.sameNameElsewhere || [])) return;
            reload();
          } catch (e) { toast(e.message); }
        }),
        h('span', { class: 'item-title' }, st.title)))));
    }
    return entry;
  };

  const heading = h('h1', {}, '🐧 Everything');
  mount(main,
    h('a', { href: '#/', class: 'back' }, '‹ Lists'),
    heading,
    h('p', { class: 'muted' }, 'Everything still to get, from all your lists. To leave a list out, open it and use Options.'),
    items.length ? h('ul', { class: 'items' }, items.map(row)) : h('div', { class: 'card center muted' }, 'All caught up! Your colony can rest. 🐧'));
  return redrawCheck(heading);
}

// ---------- similar items: look-alikes on one list, merged only when you choose ----------

const SIMILAR_WHY = { plural: 'plural', same: 'same apart from spaces', spelling: 'maybe a typo', inside: 'maybe' };

export async function similarView(main, listId) {
  mount(main, h('p', { class: 'muted center' }, 'Looking for look-alikes…'));
  let data, list;
  try {
    [data, { list }] = await Promise.all([api('GET', `/api/lists/${listId}/similar`), api('GET', `/api/lists/${listId}`)]);
  } catch (e) {
    return mount(main, h('div', { class: 'card stack center' }, h('p', {}, e.message), h('a', { class: 'btn', href: `#/list/${listId}` }, 'Back')));
  }
  const reload = () => similarView(main, listId);
  const differentBox = h('div', {});

  const renderDifferent = (pairs) => mount(differentBox, pairs.length ? h('details', { class: 'card' },
    h('summary', {}, `Marked as different (${pairs.length})`),
    h('p', { class: 'muted' }, 'These pairs are not suggested any more. Changed your mind? Undo, and they show up above again.'),
    h('ul', { class: 'list' }, pairs.map((p) => {
      const undo = h('button', { class: 'secondary' }, 'Undo');
      undo.addEventListener('click', busy(undo, async () => {
        await api('POST', `/api/lists/${listId}/similar/undo`, { key: p.key });
        reload();
      }));
      return h('li', {}, h('span', {}, `${p.a} ≠ ${p.b}`), undo);
    }))) : null);
  const refreshDifferent = async () => {
    try { renderDifferent((await api('GET', `/api/lists/${listId}/similar`)).different); } catch { /* shown next time */ }
  };

  const groupCard = (g) => {
    const card = h('section', { class: 'card stack similar-group' });
    let keep = g.keep;
    const rows = g.items.map((it) => {
      const box = h('input', { type: 'checkbox', class: 'pick', id: `sim-${it.id}`, checked: it.likely || it.id === keep });
      const radio = h('input', { type: 'radio', name: `keep-${g.keep}`, id: `keep-${it.id}`, checked: it.id === keep });
      const meta = [it.completedAt ? `done ${localDay(it.completedAt)}` : 'open'];
      if (it.steps) meta.push(`${it.steps} step${it.steps === 1 ? '' : 's'}`);
      if (it.hasNotes) meta.push('📝');
      if (it.photos) meta.push(`📷 ${it.photos}`);
      const why = it.why ? h('span', { class: 'tag' }, SIMILAR_WHY[it.why] || 'maybe') : null;
      return { it, box, radio, el: h('li', { class: 'similar-row' },
        h('div', { class: 'row nowrap grow' }, box,
          h('label', { for: `sim-${it.id}`, class: 'plain grow' }, h('strong', {}, it.title), ' ', why,
            h('div', { class: 'muted' }, meta.join(' · ')))),
        h('label', { class: 'plain keep-name', for: `keep-${it.id}` }, radio, ' Keep this name')) };
    });
    const merge = h('button', {}, '');
    const different = h('button', { class: 'secondary' }, 'These are all different');
    const update = () => {
      for (const r of rows) {
        if (r.it.id === keep) r.box.checked = true;
        r.box.disabled = r.it.id === keep;
      }
      const n = rows.filter((r) => r.box.checked).length;
      merge.textContent = n > 1 ? `Merge ${n} into one` : 'Tick at least one more';
      merge.disabled = n < 2;
    };
    for (const r of rows) {
      r.box.addEventListener('change', update);
      r.radio.addEventListener('change', () => { if (r.radio.checked) { keep = r.it.id; update(); } });
    }
    const done = (text) => mount(card, h('p', {}, text));
    merge.addEventListener('click', busy(merge, async () => {
      const chosen = rows.filter((r) => r.box.checked && r.it.id !== keep).map((r) => r.it.id);
      const left = rows.filter((r) => !r.box.checked).map((r) => r.it.id);
      const kept = rows.find((r) => r.it.id === keep).it.title;
      try {
        await api('POST', `/api/lists/${listId}/similar/merge`, { keep, merge: chosen, different: left });
      } catch (e) {
        if (e.code === 'similar_changed') { toast(e.message, 4000); return reload(); }
        throw e;
      }
      done(`✓ Merged into "${kept}". The other${chosen.length === 1 ? ' is' : 's are'} in the trash for ${data.trashDays} days, just in case.`);
      if (left.length) refreshDifferent();
    }));
    different.addEventListener('click', busy(different, async () => {
      await api('POST', `/api/lists/${listId}/similar/different`, { ids: rows.map((r) => r.it.id) });
      done('OK, these won\'t be suggested again. (You can undo that under "Marked as different".)');
      refreshDifferent();
    }));
    update();
    mount(card, h('ul', { class: 'list' }, rows.map((r) => r.el)),
      h('p', { class: 'muted' }, 'Unticked ones stay as they are, and are remembered as different.'),
      h('div', { class: 'row' }, merge, different));
    return card;
  };

  renderDifferent(data.different);
  mount(main,
    h('a', { href: `#/list/${listId}`, class: 'back' }, `‹ ${nameOf(list)}`),
    h('h1', {}, '🔍 Similar items'),
    data.groups.length
      ? [h('p', { class: 'muted' }, 'Items that might be the same thing. Tick the ones that are, choose which name to keep, and '
          + `merge: open if any of them is open, with notes, steps and photos together. The merged ones go to the trash for ${data.trashDays} days. `
          + 'Nothing changes until you press Merge.'),
         data.groups.map(groupCard)]
      : h('div', { class: 'card center stack' }, h('p', {}, 'No look-alikes on this list. 🐧 Nice and tidy.')),
    differentBox,
    h('a', { class: 'trash-link', href: `#/list/${listId}/trash` }, '🗑 Trash'));
}

// ---------- joining a shared list (#/join-list/TOKEN) ----------

export async function joinListView(main, token) {
  mount(main, h('p', { class: 'muted center' }, 'Loading…'));
  let info;
  try { info = await api('POST', '/api/list-shares/check', { token }); } catch (e) {
    return mount(main, h('div', { class: 'card stack center' }, h('p', {}, e.message), h('a', { class: 'btn', href: '#/' }, 'Go to my lists')));
  }
  if (info.alreadyOn) {
    return mount(main, h('div', { class: 'card stack center' },
      h('p', {}, `You are already on ${info.listName}.`), h('a', { class: 'btn', href: `#/list/${info.listId}` }, 'Open it')));
  }
  const accept = async (mergeFrom) => {
    const r = await api('POST', '/api/list-shares/accept', mergeFrom ? { token, mergeFrom } : { token });
    listCache = null; // names may clash now: reload them
    location.hash = `#/list/${r.listId}`;
    const n = r.merged ? r.merged.moved + r.merged.combined : 0;
    toast(r.merged ? `Welcome to ${r.listName}! Moved ${n} item${n === 1 ? '' : 's'} in. 🐧` : `Welcome to ${r.listName}! 🐧`, 4000);
  };
  const owner = info.ownerName;
  const mine = info.mergeCandidate;
  const invite = h('p', {}, h('strong', {}, owner), ` invited you to the ${info.kind === 'staples' ? '📌 staples list' : 'list'} `, h('strong', {}, info.listName), '.');
  const rules = h('p', { class: 'muted' }, `It stays ${owner}'s list: everyone on it can add, change and check off items, and only ${owner} can rename or delete it. You can leave it any time.`);

  if (!mine) {
    const join = h('button', { class: 'big' }, 'Join this list');
    join.addEventListener('click', busy(join, () => accept(null)));
    return mount(main,
      h('div', { class: 'hero' }, h('img', { src: '/assets/img/art-rising.svg', alt: '', class: 'art' }), h('h1', {}, 'A shared list')),
      h('div', { class: 'card stack center' }, invite, rules, join, h('a', { href: '#/' }, 'Not now')));
  }

  // You already have your own list with this name: offer to move your items into it.
  const count = (n, one) => `${n} ${one}${n === 1 ? '' : 's'}`;
  const merge = h('button', { class: 'big' }, `Join and move my ${count(mine.itemCount, 'item')} in`);
  const both = h('button', { class: 'secondary big' }, 'Join and keep both lists');
  merge.addEventListener('click', busy(merge, () => accept(mine.id)));
  both.addEventListener('click', busy(both, () => accept(null)));
  mount(main,
    h('div', { class: 'hero' }, h('img', { src: '/assets/img/art-rising.svg', alt: '', class: 'art' }), h('h1', {}, 'A shared list')),
    h('div', { class: 'card stack' }, invite, rules),
    h('div', { class: 'card notice warn stack' },
      h('p', {}, h('strong', {}, `You already have a list called "${mine.name}"`), ` (${count(mine.itemCount, 'item')}, ${mine.openCount} still to do).`),
      h('p', {}, 'If you move your items in:'),
      h('ul', {},
        h('li', {}, 'They become part of ', h('strong', {}, `${owner}'s`), ` list. Everyone on it can see and change them, and only ${owner} can rename or delete the list.`),
        h('li', {}, `If you leave it later, those items stay on ${owner}'s list.`),
        h('li', {}, 'Things already on both lists are combined into one (kept open if either was still to do; notes, steps and photos come along).'),
        h('li', {}, `Your own "${mine.name}" list is then empty and goes to your recently deleted lists.`)),
      merge,
      h('p', { class: 'muted' }, `Or keep both: ${owner}'s list will show as "${info.listName} · ${owner}'s" next to yours.`),
      both),
    h('p', { class: 'center' }, h('a', { href: '#/' }, 'Not now')));
}

// ---------- search ----------

/** Lower-case, accents removed: "Jalapeño" -> "jalapeno" (matches the database's comparison). */
function fold(s) { return s.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase(); }

/**
 * Text with every search word wrapped in <mark>, matched case- and accent-insensitively.
 * Folds one character at a time so positions in the folded text map back to the original.
 */
function highlight(text, words) {
  const chars = [...text];
  let folded = '';
  const at = [];
  chars.forEach((c, i) => { const f = fold(c); folded += f; for (let k = 0; k < f.length; k++) at.push(i); });
  const marked = new Array(chars.length).fill(false);
  for (const w of words) {
    const fw = fold(w);
    if (!fw) continue;
    for (let p = folded.indexOf(fw); p !== -1; p = folded.indexOf(fw, p + fw.length)) {
      for (let k = p; k < p + fw.length; k++) marked[at[k]] = true;
    }
  }
  const out = [];
  let run = '';
  let on = false;
  chars.forEach((c, i) => {
    if (marked[i] !== on) { if (run) out.push(on ? h('mark', {}, run) : run); run = ''; on = marked[i]; }
    run += c;
  });
  if (run) out.push(on ? h('mark', {}, run) : run);
  return out;
}

/** A short piece of the notes around the first match, or null when the notes don't match. */
function noteSnippet(notes, words) {
  if (!notes) return null;
  const folded = fold(notes);
  const hits = words.map((w) => folded.indexOf(fold(w))).filter((p) => p >= 0);
  if (!hits.length) return null;
  // fold() keeps length for nearly all text, so the position is close enough for a snippet.
  const p = Math.min(...hits);
  const from = Math.max(0, p - 40);
  const flat = notes.replace(/\s+/g, ' ');
  return (from ? '…' : '') + flat.slice(from, from + 120) + (from + 120 < flat.length ? '…' : '');
}

/** "2026-11-24 03:10:00" (UTC from the server) -> short local date. */
function localDay(utc) {
  const d = new Date(utc.replace(' ', 'T') + 'Z');
  return shortDate(`${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`);
}

export function searchView(main, initial = '') {
  const input = h('input', { id: 'find', type: 'search', maxlength: 200, value: initial, placeholder: 'Search all lists', autocomplete: 'off', 'aria-label': 'Search all lists' });
  const results = h('div', { 'aria-live': 'polite' });
  let timer = null;
  let seq = 0;

  const run = async () => {
    const q = input.value.trim();
    // Keep the words in the address so Back from an item returns to these results.
    history.replaceState(null, '', q ? `#/search/${encodeURIComponent(q)}` : '#/search');
    if (q.length < 2) return mount(results, q ? h('p', { class: 'muted center' }, 'Keep typing…') : null);
    const mine = ++seq;
    let data;
    try { [data] = await Promise.all([api('POST', '/api/search', { q }), ensureLists()]); } catch (e) { return mount(results, h('p', { class: 'error center' }, e.message)); }
    if (mine !== seq) return; // a newer search already started
    const words = q.split(/\s+/).filter(Boolean);
    if (!data.results.length) return mount(results, h('p', { class: 'muted center' }, `Nothing found for "${q}". 🐧`));

    // Group by list, in the order lists first appear (open items come first from the server).
    const groups = new Map();
    for (const r of data.results) {
      if (!groups.has(r.list.id)) groups.set(r.list.id, { list: r.list, items: [] });
      groups.get(r.list.id).items.push(r);
    }
    mount(results,
      [...groups.values()].map(({ list, items }) => h('section', { class: 'card search-group' },
        h('h2', {}, h('a', { href: `#/list/${list.id}` }, list.kind === 'staples' ? `📌 ${nameOf(list)}` : nameOf(list))),
        h('ul', { class: 'list' }, items.map((r) => {
          const snippet = noteSnippet(r.notes, words);
          const meta = [];
          if (r.completedAt) meta.push(`✓ Done ${localDay(r.completedAt)}`);
          const due = !r.completedAt && dueLabel(r.dueDate);
          if (due) meta.push(due.text);
          return h('li', {}, h('a', { href: `#/list/${list.id}/item/${r.id}`, class: `search-hit${r.completedAt ? ' is-done' : ''}` },
            h('span', { class: 'item-title' }, r.important ? '⭐ ' : '', highlight(r.title, words)),
            snippet ? h('span', { class: 'muted' }, '📝 ', highlight(snippet, words)) : null,
            r.steps.map((s) => h('span', { class: 'muted' }, '↳ ', highlight(s, words))),
            meta.length ? h('span', { class: 'muted small' }, meta.join(' · ')) : null));
        })))),
      data.more ? h('p', { class: 'muted center' }, `Showing the first ${data.results.length}. Add another word to narrow it down.`) : null);
  };

  input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(run, 250); });
  const form = h('form', { class: 'row nowrap search-row', role: 'search' }, input);
  form.addEventListener('submit', (e) => { e.preventDefault(); clearTimeout(timer); run(); input.blur(); });

  mount(main, h('a', { class: 'back', href: '#/' }, '‹ Lists'), h('h1', {}, '🔍 Search'), form, results);
  if (initial) run(); else input.focus();
}

// ---------- Share to RookeryList (v0.6.13, Android) ----------

const URL_RE = /https?:\/\/[^\s<>"]+/i;

/**
 * What another app shared (manifest share_target: title, text, url), as { title, link }.
 * The shared words are the title and the link goes in notes; many apps put the link inside the text.
 * Files are never accepted (decided: to add a photo, open the app and add it where you want it).
 */
export function readShare(params) {
  const clean = (s) => String(s || '').replace(/\s+/g, ' ').trim();
  let link = clean(params.get('url'));
  let text = clean(params.get('text'));
  const inText = text.match(URL_RE);
  if (!link && inText) link = inText[0];
  if (link) text = clean(text.split(link).join(' '));
  if (!/^https?:\/\//i.test(link)) link = '';
  const title = (clean(params.get('title')) || text || link).slice(0, 500);
  return title ? { title, link: link && link !== title ? link : '' } : null;
}

/** "Add to a list": the list last shared to is on top and already chosen, so most shares are one tap. */
export async function shareView(main, shared, done) {
  if (!shared) { done(null); return; }
  mount(main, h('p', { class: 'muted center' }, 'Loading…'));
  let lists;
  try {
    const copy = await saved('/api/lists').catch(() => null);
    lists = remember((copy || await api('GET', '/api/lists')).lists);
  } catch (e) { mount(main, h('p', { class: 'error center' }, e.message)); return; }
  const last = store.get('rookery.shareLast', null);
  const shown = lists.filter((l) => !l.hidden);
  shown.sort((a, b) => (b.id === last) - (a.id === last));
  if (!shown.length) {
    mount(main, h('h1', {}, 'Add to a list'), h('div', { class: 'card center muted' }, 'Make a list first, then share to it.'),
      h('div', { class: 'row' }, h('a', { class: 'btn', href: '#/' }, 'Your lists')));
    return;
  }
  let chosen = shown[0];
  const addBtn = h('button', { class: 'big', type: 'button' });
  const label = () => { addBtn.textContent = `Add to ${nameOf(chosen)}`; };
  const rows = shown.map((l, i) => {
    const radio = h('input', { type: 'radio', class: 'pick round', name: 'sharelist', value: String(l.id), checked: i === 0 });
    radio.addEventListener('change', () => { chosen = l; label(); });
    return h('li', {}, h('label', { class: 'switch-row' },
      radio,
      h('span', { class: 'text' }, `${l.kind === 'staples' ? '📌 ' : ''}${nameOf(l)}`,
        l.id === last ? h('span', { class: 'switch-help muted' }, 'Last used') : null)));
  });
  label();
  const cancel = h('a', { class: 'btn secondary', href: '#/' }, 'Cancel');
  mount(main,
    h('h1', {}, 'Add to a list'),
    h('section', { class: 'card stack' },
      h('div', { class: 'share-incoming' },
        h('strong', {}, shared.title),
        shared.link ? h('div', { class: 'muted' }, '📝 ', shared.link) : null),
      h('ul', { class: 'menu-list' }, rows),
      addBtn,
      h('div', { class: 'row' }, cancel)));
  addBtn.addEventListener('click', busy(addBtn, async () => {
    const { item, existing } = await api('POST', `/api/lists/${chosen.id}/items`, { title: shared.title });
    if (shared.link && !String(item.notes || '').includes(shared.link)) {
      const notes = item.notes ? `${item.notes}\n${shared.link}` : shared.link;
      await api('PATCH', `/api/items/${item.id}`, { notes });
    }
    store.set('rookery.shareLast', chosen.id);
    done(chosen.id);
    toast(existing ? `${item.title} was already on ${nameOf(chosen)}: moved it to the top.` : `Added to ${nameOf(chosen)} ✓`, 3500);
  }));
}
