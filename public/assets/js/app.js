// RookeryList single-page app. Hash routes: #/  #/share  #/settings[/PAGE]  #/help  #/admin  #/search/WORDS  #/join/TOKEN  #/recover/TOKEN  #/join-list/TOKEN
import { api, ApiError, refreshSession, setReauthHandler, setAdminLockedHandler } from './api.js';
import { h, mount, toast, busy, when, deviceName, linkBox, switchRow } from './dom.js';
import { createPasskey, getPasskey, passkeysSupported } from './webauthn.js';
import { listsHome, listView, itemView, trashView, similarView, everythingView, joinListView, searchView, readShare, shareView } from './lists.js';
import { importView } from './import.js';
import { exportView } from './export.js';
import { guideView } from './guide.js';
import { initOffline, setOfflineUser, forgetDevice, flush, pendingCount, isOnline } from './offline.js';

const main = document.getElementById('main');
const nav = document.getElementById('nav');
// version: the release this page was loaded with (signed in only), to notice when a newer one is waiting.
const app = { user: null, secondFactorPending: false, adminUntil: null, version: null };

// ---------- the person's own top bar (v0.6.11) ----------

const TOPBAR_COLORS = { navy: 'Navy (original)', teal: 'Teal', green: 'Green', purple: 'Purple',
  berry: 'Berry', red: 'Red', brown: 'Brown', slate: 'Slate' };

/** Color + optional name under "RookeryList". No user (signed out) = the original look. */
function drawTopbar(color, name) {
  window.rookeryTopbar?.color(color);
  const brand = document.getElementById('brand-text');
  if (!brand) return;
  mount(brand, name ? h('span', { class: 'two' }, h('span', {}, 'RookeryList'), h('span', { class: 'sub' }, name)) : 'RookeryList');
}

/** Draw it and remember it on this device, so the next start shows it before the first paint (theme.js). */
function applyTopbar(user) {
  const color = user?.topbarColor || 'navy';
  const name = user?.topbarName || '';
  drawTopbar(color, name);
  try {
    if (user && (color !== 'navy' || name)) localStorage.setItem('rookery.topbar', JSON.stringify({ color, name }));
    else localStorage.removeItem('rookery.topbar');
  } catch { /* storage blocked: it still shows once signed in */ }
}

// The name from this device's copy right away (the color is already on, from theme.js).
try {
  const saved = JSON.parse(localStorage.getItem('rookery.topbar') || 'null');
  if (saved && typeof saved.name === 'string' && saved.name) drawTopbar(saved.color, saved.name);
} catch { /* nothing saved */ }

// ---------- boot & routing ----------

async function boot() {
  setReauthHandler(confirmIdentity);
  setAdminLockedHandler(() => { app.adminUntil = null; return unlockAdminDialog(); });
  initOffline();
  try {
    const s = await refreshSession();
    app.user = s.user;
    applyTopbar(app.user);
    app.secondFactorPending = s.secondFactorPending;
    app.adminUntil = s.adminUnlockedUntil;
    app.version = s.version || null;
  } catch (e) {
    mount(main, h('p', { class: 'error center' }, e.message));
    return;
  }
  await setOfflineUser(app.secondFactorPending ? null : app.user);
  // Back/forward into an address the page rewrote itself (search keeps its words in the address
  // with history.replaceState) fires popstate but no hashchange, so listen to both, once per address.
  const onNav = () => { if (location.hash !== lastRouted) route(); };
  window.addEventListener('hashchange', onNav);
  window.addEventListener('popstate', onNav);
  // Shared from another app (Android share sheet -> /share?title=&text=&url=): keep it, tidy the address.
  if (location.pathname === '/share') {
    pendingShare = readShare(new URLSearchParams(location.search));
    history.replaceState(null, '', '/#/share');
  }
  route();
}

let lastRouted = null;
let pendingShare = null;

function route() {
  lastRouted = location.hash;
  const hash = location.hash.replace(/^#\/?/, '');
  const [page, arg, sub, subArg] = hash.split('/');
  renderNav(page);
  window.scrollTo(0, 0);
  if (page === 'join' && arg) return joinView(arg);
  if (page === 'recover' && arg) return joinView(arg);
  if (page === 'device' && arg) return joinView(arg);
  if (page === 'join-list' && arg) {
    // A shared-list link: sign in first if needed, then come back to this same link.
    if (!app.user) return signInView({ onDone: route, title: 'Sign in to join a shared list' });
    return joinListView(main, arg);
  }
  if (page === 'share') {
    if (!app.user) return signInView({ onDone: route, title: 'Sign in to add to a list' });
    return shareView(main, pendingShare, (listId) => {
      pendingShare = null;
      // Replace the share screen, so Back does not offer to add it again.
      history.replaceState(null, '', listId ? `#/list/${listId}` : '#/');
      route();
    });
  }
  if (!app.user) return signInView();
  if (page === 'settings') return settingsView(arg);
  if (page === 'admin' && app.user.isAdmin) return adminView(arg);
  if (page === 'everything') return everythingView(main);
  if (page === 'import') return importView(main);
  if (page === 'export') return exportView(main);
  if (page === 'help') return guideView(main, arg);
  if (page === 'search') return searchView(main, safeDecode(arg || ''));
  if (page === 'list' && /^\d+$/.test(arg || '')) {
    if (sub === 'trash') return trashView(main, arg, app.user);
    if (sub === 'similar') return similarView(main, arg);
    // Items added offline have a temporary negative id until the server has them.
    return sub === 'item' && /^-?\d+$/.test(subArg || '') ? itemView(main, arg, subArg) : listView(main, arg, app.user);
  }
  return listsHome(main, app.user);
}

/** decodeURIComponent that never throws on a hand-edited address. */
function safeDecode(s) { try { return decodeURIComponent(s); } catch { return ''; } }

function go(path) {
  if (location.hash === '#' + path) route();
  else location.hash = path;
}

function renderNav(page) {
  if (!app.user) return mount(nav);
  const link = (href, label, name) => h('a', { href, 'aria-current': page === name ? 'page' : null }, label);
  mount(nav,
    link('#/', 'Lists', page === 'list' ? 'list' : ''),
    link('#/settings', 'Settings', 'settings'),
    app.user.isAdmin ? link('#/admin', adminUnlocked() ? 'Admin' : '🔒 Admin', 'admin') : null,
  );
}

const adminUnlocked = () => !!app.adminUntil && app.adminUntil * 1000 > Date.now();

function signedIn(result) {
  app.user = result.user;
  applyTopbar(app.user);
  setOfflineUser(app.user);
  app.adminUntil = null;
  app.secondFactorPending = false;
  if (result.recoveryCodesLeft !== null && result.recoveryCodesLeft !== undefined && result.recoveryCodesLeft < 4) {
    toast(`Heads up: only ${result.recoveryCodesLeft} recovery codes left. Make new ones in Settings.`, 7000);
  }
}

// ---------- sign in ----------

async function passkeySignIn() {
  const { publicKey } = await api('POST', '/api/auth/passkey/options', {});
  const credential = await getPasskey(publicKey);
  signedIn(await api('POST', '/api/auth/passkey/verify', { credential }));
}

function signInView({ onDone = () => go('/'), title = 'Welcome back to the colony', inDialog = false } = {}) {
  const err = h('p', { class: 'error', role: 'alert' });
  const pkBtn = h('button', { class: 'big' }, 'Sign in with passkey');
  pkBtn.addEventListener('click', busy(pkBtn, async () => {
    err.textContent = '';
    try { await passkeySignIn(); onDone(); } catch (e) { err.textContent = e.message; }
  }));

  const pwArea = h('div', { class: 'stack' });
  const showPw = h('button', { class: 'link' }, 'Use email and password instead');
  showPw.addEventListener('click', () => { showPw.hidden = true; mount(pwArea, passwordForm(err, onDone)); });

  const view = h('div', {},
    h('div', { class: 'hero' }, h('img', { src: '/assets/img/art-rising.svg', alt: '', class: 'art' }), h('h1', {}, title)),
    h('div', { class: 'card stack' },
      passkeysSupported() ? pkBtn : h('p', { class: 'muted' }, 'This browser does not support passkeys. Use email and password.'),
      h('p', { class: 'muted center' }, 'Uses your fingerprint, face or screen lock. No password to remember.'),
      err,
      h('div', { class: 'center' }, showPw),
      pwArea,
    ),
  );
  if (app.secondFactorPending && !inDialog) {
    showPw.hidden = true;
    mount(pwArea, codeForm(err, onDone));
  } else if (!passkeysSupported()) {
    showPw.click();
  }
  if (!inDialog) mount(main, view);
  return view;
}

function passwordForm(err, onDone) {
  const email = h('input', { type: 'email', autocomplete: 'username', required: true, id: 'email' });
  const pw = h('input', { type: 'password', autocomplete: 'current-password', required: true, id: 'pw' });
  const btn = h('button', { type: 'submit' }, 'Continue');
  const form = h('form', { class: 'stack' },
    h('div', {}, h('label', { for: 'email' }, 'Email'), email),
    h('div', {}, h('label', { for: 'pw' }, 'Password'), pw),
    btn);
  form.addEventListener('submit', busy(btn, async () => {
    err.textContent = '';
    try {
      await api('POST', '/api/auth/password', { email: email.value, password: pw.value });
      form.replaceWith(codeForm(err, onDone));
    } catch (e) { err.textContent = e.message; }
  }));
  return form;
}

function codeForm(err, onDone) {
  const code = h('input', { inputmode: 'numeric', autocomplete: 'one-time-code', id: 'code', required: true, maxlength: 20 });
  const btn = h('button', { type: 'submit' }, 'Sign in');
  const form = h('form', { class: 'stack' },
    h('div', {}, h('label', { for: 'code' }, 'Code from your authenticator app'), code,
      h('p', { class: 'muted' }, 'Lost your phone? Enter one of your recovery codes instead.')),
    btn);
  form.addEventListener('submit', busy(btn, async () => {
    err.textContent = '';
    try {
      signedIn(await api('POST', '/api/auth/second-factor', { code: code.value }));
      onDone();
    } catch (e) {
      err.textContent = e.message;
      if (e.code === 'second_factor_expired') form.replaceWith(passwordForm(err, onDone));
    }
  }));
  setTimeout(() => code.focus(), 0);
  return form;
}

/** Called by the API client when a sensitive action needs a fresh sign-in. */
function confirmIdentity() {
  return new Promise((resolve, reject) => {
    const dlg = h('dialog', {});
    const content = signInView({ title: 'Confirm it is you', inDialog: true, onDone: () => { dlg.close(); dlg.remove(); resolve(); } });
    const cancel = h('button', { class: 'secondary', onclick: () => { dlg.close(); dlg.remove(); reject(new Error('Canceled.')); } }, 'Cancel');
    mount(dlg, content, h('div', { class: 'center' }, cancel));
    document.body.append(dlg);
    dlg.showModal();
  });
}

// ---------- join / recover ----------

async function joinView(token) {
  mount(main, h('p', { class: 'muted center' }, 'Checking your link…'));
  let info;
  try {
    info = await api('POST', '/api/invites/check', { token });
  } catch (e) {
    return mount(main, h('div', { class: 'card stack center' }, h('h1', {}, 'Link not valid'), h('p', {}, e.message),
      h('a', { class: 'btn', href: '#/' }, 'Go to sign in')));
  }
  if (!passkeysSupported()) {
    return mount(main, h('div', { class: 'card' }, h('p', { class: 'error' },
      'This browser cannot create passkeys. Please open this link in Chrome on your phone, or an up-to-date desktop browser.')));
  }
  const recovery = info.purpose === 'recovery';
  const device = info.purpose === 'device';
  const reuse = recovery || device; // existing account: only a new passkey is created
  const err = h('p', { class: 'error', role: 'alert' });
  const name = h('input', { id: 'name', autocomplete: 'name', required: true, maxlength: 100 });
  const email = h('input', { id: 'email', type: 'email', autocomplete: 'email', required: true, value: info.email || null, readonly: !!info.email });
  const pkName = h('input', { id: 'pkname', maxlength: 100, value: guessDeviceLabel() });
  const btn = h('button', { type: 'submit', class: 'big' }, device ? 'Add this device' : recovery ? 'Create new passkey' : 'Create my account');

  const form = h('form', { class: 'card stack' },
    device
      ? h('p', {}, `Hi ${info.displayName}! This adds a passkey on this device so you can sign in here with your fingerprint or screen lock. Your other devices stay signed in.`)
      : recovery
      ? h('p', {}, `Hi ${info.displayName}! Create a new passkey on this device to get back into your account. Your other devices will be signed out.`)
      : [h('div', {}, h('label', { for: 'name' }, 'Your name'), name),
         h('div', {}, h('label', { for: 'email' }, 'Email'), email,
           info.email ? h('p', { class: 'muted' }, 'This invitation is for this address. You can change it later in Settings.') : null)],
    h('div', {}, h('label', { for: 'pkname' }, 'Name for this device'), pkName,
      h('p', { class: 'muted' }, 'Helps you tell your passkeys apart later, e.g. "My phone".')),
    btn, err);

  form.addEventListener('submit', busy(btn, async () => {
    err.textContent = '';
    try {
      const body = reuse ? { token } : { token, email: email.value, displayName: name.value };
      const { publicKey } = await api('POST', '/api/invites/options', body);
      const credential = await createPasskey(publicKey);
      signedIn(await api('POST', '/api/invites/complete', { token, credential, passkeyName: pkName.value }));
      history.replaceState(null, '', '#/');
      toast(device ? 'This device is ready. Welcome! 🐧' : recovery ? 'You are back in. Welcome home!' : 'Welcome to the colony! 🐧', 5000);
      go('/');
    } catch (e) { err.textContent = e.message; }
  }));

  mount(main,
    h('div', { class: 'hero' }, h('img', { src: '/assets/img/art-rising.svg', alt: '', class: 'art' }),
      h('h1', {}, device ? 'Add this device' : recovery ? 'Recover your account' : 'Join the colony')),
    !reuse && info.note ? h('p', { class: 'center muted' }, `Invitation: ${info.note}`) : null,
    form,
    h('p', { class: 'muted center' }, 'A passkey lets you sign in with your fingerprint, face or screen lock. Nothing to remember.'));
}

function guessDeviceLabel() {
  const ua = navigator.userAgent;
  return /Android|iPhone/.test(ua) ? 'My phone' : 'My computer';
}

// ---------- settings ----------

/** Scroll to one card (e.g. #/settings/recovery) and briefly highlight it. */
function spotlight(section) {
  const el = section && document.getElementById(`sec-${section}`);
  if (!el) return;
  el.scrollIntoView({ block: 'start', behavior: 'smooth' });
  el.classList.add('spotlight');
  setTimeout(() => el.classList.remove('spotlight'), 2500);
}

// Settings is a short menu (v0.6.12), like a phone's Settings app: each row opens its own page with
// today's cards. Old links still work: #/settings/<card> opens the page that holds the card and
// highlights it (the Lists page warnings use passkeys / totp / recovery; the guide uses about).
const SETTINGS_PAGES = {
  you: { title: 'You & appearance' },
  security: { title: 'Sign-in & security' },
  invite: { title: 'Invite someone' },
  file: { title: 'Your lists in a file' },
  about: { title: 'About & help' },
  // One way to sign in per page, opened from "Ways to sign in" (back goes to Sign-in & security).
  passkeys: { title: 'Passkeys', parent: 'security' },
  totp: { title: 'Authenticator app', parent: 'security' },
  password: { title: 'Password', parent: 'security' },
  recovery: { title: 'Recovery codes', parent: 'security' },
};
// Cards that live on a bigger page: #/settings/<card> -> that page, card highlighted.
const SETTINGS_CARD_PAGE = { appearance: 'you', sessions: 'security', activity: 'security', import: 'file' };

async function settingsView(section) {
  const page = SETTINGS_CARD_PAGE[section] || (SETTINGS_PAGES[section] ? section : null);
  mount(main, h('p', { class: 'muted center' }, 'Loading…'));
  let acct;
  let safety = null;
  try {
    [acct, safety] = await Promise.all([api('GET', '/api/account'),
      page ? null : api('GET', '/api/account/safety').catch(() => null)]);
  } catch (e) { return handleAuthError(e); }
  if (!page) return mount(main, settingsMenu(acct, safety));

  const reload = () => settingsView(section);
  const canInvite = app.user.canInvite && !app.user.isAdmin;
  const cards = {
    you: () => [profileCard(acct, reload), appearanceCard()],
    security: () => [waysToSignInCard(acct), sessionsCard(acct, reload), activityCard(acct)],
    invite: () => [canInvite ? memberInviteCard() : h('section', { class: 'card' }, h('p', { class: 'muted' }, 'Ask an administrator if you would like to invite someone.'))],
    file: () => [importCard()],
    about: () => [aboutAppCard()],
    passkeys: () => [passkeysCard(acct, reload)],
    totp: () => [totpCard(acct, reload)],
    password: () => [passwordCard(acct, reload)],
    recovery: () => [recoveryCard(acct)],
  }[page]();
  const { title, parent } = SETTINGS_PAGES[page];
  // A card heading that only repeats the page title ("Passkeys" under "Passkeys") is left out.
  for (const card of cards) {
    const head = card.firstElementChild;
    if (head?.tagName === 'H2' && head.textContent === title) head.remove();
  }
  mount(main,
    h('a', { class: 'back', href: parent ? `#/settings/${parent}` : '#/settings' }, parent ? `‹ ${SETTINGS_PAGES[parent].title}` : '‹ Settings'),
    h('h1', {}, title),
    cards);
  if (section !== page) spotlight(section);
}

const THEME_NAMES = { light: 'light', dark: 'dark' };

/** The menu: one screen, a short summary under each row, Sign out right there. */
function settingsMenu(acct, safety) {
  let theme = 'matches this device';
  try { theme = THEME_NAMES[localStorage.getItem('rookery.theme')] || theme; } catch { /* blocked */ }
  const color = (TOPBAR_COLORS[app.user.topbarColor] || TOPBAR_COLORS.navy).replace(' (original)', '').toLowerCase();
  const warn = { one_device: 'Only one way to sign in: add another', recovery_codes: 'Recovery codes running low',
    only_admin: 'You are the only administrator' };
  const first = safety?.warnings?.[0];
  const n = acct.passkeys.length;
  const security = first
    ? h('span', {}, h('span', { class: 'warn-dot', 'aria-hidden': 'true' }, '● '), warn[first.code] || 'Something needs a look')
    : `${n} passkey${n === 1 ? '' : 's'} · authenticator ${acct.totpEnabled ? 'on' : 'off'}`;
  const row = (href, icon, title, summary) => h('li', {},
    h('a', { class: 'menu-item', href },
      h('span', { class: 'ico', 'aria-hidden': 'true' }, icon),
      h('span', { class: 'txt' }, h('span', { class: 'ttl' }, title), h('span', { class: 'sum' }, summary)),
      h('span', { class: 'chev', 'aria-hidden': 'true' }, '›')));
  return [
    h('h1', {}, 'Settings'),
    h('section', { class: 'card menu-card' }, h('ul', { class: 'menu-list' },
      row('#/settings/you', '👤', 'You & appearance', `${app.user.displayName} · ${theme} · ${color} top bar`),
      row('#/settings/security', '🔐', 'Sign-in & security', security),
      app.user.canInvite && !app.user.isAdmin ? row('#/settings/invite', '✉️', 'Invite someone', 'Send someone a link to join') : null,
      row('#/settings/file', '📁', 'Your lists in a file', 'Download a copy, or bring lists in'),
      row('#/settings/about', 'ℹ️', 'About & help', 'How to use RookeryList · version · credits'))),
    signOutCard(),
  ];
}

/** Sign-in & security: one short line per way to sign in, each opening its own page. */
function waysToSignInCard(acct) {
  const n = acct.passkeys.length;
  const codes = acct.recoveryCodesLeft;
  const line = (href, icon, title, status) => h('li', {},
    h('a', { class: 'menu-item small', href },
      h('span', { class: 'ico', 'aria-hidden': 'true' }, icon),
      h('span', { class: 'txt' }, h('span', { class: 'ttl' }, title), h('span', { class: 'sum' }, status)),
      h('span', { class: 'chev', 'aria-hidden': 'true' }, '›')));
  return h('section', { class: 'card' }, h('h2', {}, 'Ways to sign in'),
    h('ul', { class: 'menu-list' },
      line('#/settings/passkeys', '🔑', 'Passkeys', n ? `${n} · your main way to sign in` : 'None yet'),
      line('#/settings/totp', '📲', 'Authenticator app', acct.totpEnabled ? 'On' : 'Not set up · optional'),
      line('#/settings/password', '🔒', 'Password', !acct.totpEnabled ? 'Needs the authenticator app first' : acct.hasPassword ? 'Set' : 'Not set · optional'),
      line('#/settings/recovery', '🧾', 'Recovery codes', !acct.totpEnabled ? 'Come with the authenticator app' : `${codes} unused`)));
}

/** Your lists as a file, and back (RookeryList never connects to other services). */
function importCard() {
  return h('section', { class: 'card stack', id: 'sec-import' },
    h('h2', {}, 'Your lists in a file'),
    h('p', { class: 'muted' }, 'Download your lists to keep a copy of your own, or bring lists in from a RookeryList download or a Microsoft To Do export.'),
    h('div', { class: 'row' },
      h('a', { class: 'btn secondary', href: '#/export' }, 'Download your lists'),
      h('a', { class: 'btn secondary', href: '#/import' }, 'Bring in lists from a file')));
}

/** Per-device appearance: Match system / Light / Dark (saved in this browser only). */
function appearanceCard() {
  let current = 'system';
  try { current = localStorage.getItem('rookery.theme') || 'system'; } catch { /* blocked */ }
  const sel = h('select', { id: 'theme' },
    [['system', 'Match this device'], ['light', 'Light'], ['dark', 'Dark']].map(([v, t]) => h('option', { value: v, selected: v === current }, t)));
  sel.addEventListener('change', () => {
    const v = sel.value;
    try { if (v === 'system') localStorage.removeItem('rookery.theme'); else localStorage.setItem('rookery.theme', v); } catch { /* blocked */ }
    if (v === 'system') document.documentElement.removeAttribute('data-theme');
    else document.documentElement.setAttribute('data-theme', v);
  });
  // Account-wide (all your devices): names under items on shared lists.
  const who = h('input', { id: 'showwho', type: 'checkbox', checked: app.user?.showAddedBy !== false });
  who.addEventListener('change', async () => {
    who.disabled = true;
    try {
      const r = await api('PATCH', '/api/account', { showAddedBy: who.checked });
      app.user = r.user;
      toast(who.checked ? 'Names shown.' : 'Names hidden. Only for you.', 2000);
    } catch (e) { who.checked = !who.checked; toast(e.message); } finally { who.disabled = false; }
  });
  return h('section', { class: 'card stack', id: 'sec-appearance' }, h('h2', {}, 'Appearance'),
    h('div', {}, h('label', { for: 'theme' }, 'Theme on this device'), sel),
    switchRow(who, 'Show who added items on shared lists', 'Only changes what you see, on all your devices. Others still see the names.'),
    topbarColorRow(),
    topbarNameRow());
}

/** Top bar color: tap a circle, it changes and saves right away (all your devices, only you see it). */
function topbarColorRow() {
  const current = app.user?.topbarColor || 'navy';
  const named = h('span', { class: 'swatch-name muted' }, TOPBAR_COLORS[current]);
  const inputs = [];
  const swatches = h('div', { class: 'swatches', role: 'radiogroup', 'aria-labelledby': 'tbc' },
    Object.entries(TOPBAR_COLORS).map(([key, label]) => {
      const input = h('input', { type: 'radio', name: 'topbar-color', value: key, checked: key === current, 'aria-label': label });
      inputs.push(input);
      input.addEventListener('change', async () => {
        if (!input.checked) return;
        const before = app.user?.topbarColor || 'navy';
        named.textContent = label;
        drawTopbar(key, app.user?.topbarName || '');
        try {
          const r = await api('PATCH', '/api/account', { topbarColor: key });
          app.user = r.user;
          applyTopbar(app.user);
          toast('Color saved.', 1500);
        } catch (e) {
          inputs.forEach((i) => { i.checked = i.value === before; });
          named.textContent = TOPBAR_COLORS[before];
          applyTopbar(app.user);
          toast(e.message);
        }
      });
      return h('label', { class: `swatch swatch-${key}`, title: label }, input, h('span', { 'aria-hidden': 'true' }));
    }));
  return h('div', {},
    h('label', { id: 'tbc' }, 'Top bar color'),
    h('span', { class: 'muted switch-help' }, 'Handy if you use more than one RookeryList. Only you see it.'),
    swatches, named);
}

/** Name shown in small letters under "RookeryList". Empty = just RookeryList, like before. */
function topbarNameRow() {
  const input = h('input', { id: 'tbn', maxlength: 30, value: app.user?.topbarName || '', placeholder: 'RookeryList', autocomplete: 'off' });
  const btn = h('button', { type: 'submit' }, 'Save');
  const form = h('form', { class: 'namerow' }, input, btn);
  form.addEventListener('submit', busy(btn, async () => {
    const r = await api('PATCH', '/api/account', { topbarName: input.value });
    app.user = r.user;
    applyTopbar(app.user);
    input.value = app.user.topbarName || '';
    toast(app.user.topbarName ? 'Name saved.' : 'Back to just RookeryList.', 2000);
  }));
  return h('div', {},
    h('label', { for: 'tbn' }, 'Name shown in the top bar'),
    h('span', { class: 'muted switch-help' }, 'For example "Smith family". Leave it empty to show just RookeryList.'),
    form);
}

function profileCard(acct, reload) {
  const name = h('input', { id: 'dn', value: acct.user.displayName, maxlength: 100 });
  const btn = h('button', { type: 'submit' }, 'Save');
  const email = h('input', { id: 'em', type: 'email', value: acct.user.email, maxlength: 254, autocomplete: 'email' });
  const form = h('form', { class: 'card stack' }, h('h2', {}, 'You'),
    h('div', {}, h('label', { for: 'dn' }, 'Name'), name),
    h('div', {}, h('label', { for: 'em' }, 'Email'), email),
    btn);
  form.addEventListener('submit', busy(btn, async () => {
    let r = await api('PATCH', '/api/account', { displayName: name.value });
    if (email.value.trim().toLowerCase() !== acct.user.email) {
      r = await api('PUT', '/api/account/email', { email: email.value });
    }
    app.user = r.user; toast('Saved.'); reload();
  }));
  return form;
}

function passkeysCard(acct, reload) {
  const label = h('input', { id: 'pklabel', maxlength: 100, value: guessDeviceLabel() });
  const add = h('button', {}, 'Add a passkey');
  add.addEventListener('click', busy(add, async () => {
    const { publicKey } = await api('POST', '/api/account/passkeys/options', {});
    const credential = await createPasskey(publicKey);
    await api('POST', '/api/account/passkeys', { credential, name: label.value || guessDeviceLabel() });
    toast('Passkey added.'); reload();
  }));
  const addRow = h('div', { class: 'stack' }, h('label', { for: 'pklabel' }, 'Name for a new passkey on this device'), label, add);

  // Add a passkey on ANOTHER device (phone/computer) by scanning a QR code.
  const devArea = h('div', { class: 'stack' });
  const devBtn = h('button', { class: 'secondary' }, '📱 Add a phone or computer');
  let devTimer;
  devBtn.addEventListener('click', busy(devBtn, async () => {
    const r = await api('POST', '/api/account/device-link', {});
    const ends = Date.now() + r.expiresInSeconds * 1000;
    const left = h('span', {});
    const tick = () => {
      const s = Math.max(0, Math.round((ends - Date.now()) / 1000));
      left.textContent = s ? `Expires in ${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}` : 'Expired. Make a new one.';
      if (!s) { clearInterval(devTimer); qr.classList.add('expired'); }
    };
    const qr = h('img', { class: 'qr', src: r.qr, alt: 'QR code to add a device' });
    clearInterval(devTimer);
    devTimer = setInterval(tick, 1000);
    tick();
    mount(devArea,
      h('p', {}, 'On your phone, open the camera and point it at this code. Then follow the steps on the phone.'),
      qr,
      h('p', { class: 'muted' }, left, ' · works once · only scan it with your own device'),
      linkBox(r.link, 'Or open this link on the other device:'),
      h('p', { class: 'muted' }, 'When you are done, reload this page to see the new passkey in the list.'));
  }));
  return h('section', { class: 'card', id: 'sec-passkeys' },
    h('h2', {}, 'Passkeys'),
    h('p', { class: 'muted' }, 'Your main way to sign in. Add one on each phone or computer you use.'),
    h('ul', { class: 'list' }, acct.passkeys.map((pk) => {
      const del = h('button', { class: 'danger' }, 'Remove');
      del.addEventListener('click', busy(del, async () => {
        await api('DELETE', `/api/account/passkeys/${pk.id}`); toast('Passkey removed.'); reload();
      }));
      return h('li', {},
        h('div', {}, h('strong', {}, pk.name), ' ', pk.synced ? h('span', { class: 'tag' }, 'synced') : null,
          h('div', { class: 'muted' }, `Added ${when(pk.createdAt)} · last used ${when(pk.lastUsedAt)}`)),
        del);
    })),
    passkeysSupported() ? addRow : null,
    h('div', { class: 'stack' }, h('hr', {}), h('p', { class: 'muted' }, 'Want to sign in on your phone too?'), devBtn, devArea));
}

function totpCard(acct, reload) {
  const card = h('section', { class: 'card stack', id: 'sec-totp' }, h('h2', {}, 'Authenticator app'));
  if (acct.totpEnabled) {
    const off = h('button', { class: 'danger' }, 'Turn off');
    off.addEventListener('click', busy(off, async () => {
      await api('DELETE', '/api/account/totp'); toast('Authenticator turned off.'); reload();
    }));
    card.append(h('p', {}, '✅ On. Codes from your app are needed when signing in with a password.'), off);
    return card;
  }
  const start = h('button', {}, 'Set up authenticator app');
  card.append(h('p', { class: 'muted' }, 'Optional backup sign-in method. Needed before you can set a password.'), start);
  start.addEventListener('click', busy(start, async () => {
    const s = await api('POST', '/api/account/totp/setup', {});
    const code = h('input', { id: 'totp', inputmode: 'numeric', autocomplete: 'one-time-code', maxlength: 7 });
    const ok = h('button', { type: 'submit' }, 'Turn on');
    const form = h('form', { class: 'stack' },
      h('p', {}, 'Scan this with your authenticator app (for example Google Authenticator or Aegis):'),
      h('img', { class: 'qr', src: s.qr, alt: 'QR code for authenticator app' }),
      h('p', { class: 'muted' }, 'Or type this key: ', h('span', { class: 'mono' }, s.secret)),
      h('div', {}, h('label', { for: 'totp' }, 'Then enter the 6-digit code it shows'), code), ok);
    form.addEventListener('submit', busy(ok, async () => {
      const r = await api('POST', '/api/account/totp/enable', { code: code.value });
      toast('Authenticator is on.');
      if (r.recoveryCodes) showCodes(r.recoveryCodes, reload); else reload();
    }));
    start.replaceWith(form);
  }));
  return card;
}

function passwordCard(acct, reload) {
  const card = h('section', { class: 'card stack' }, h('h2', {}, 'Password'));
  if (!acct.totpEnabled) {
    card.append(h('p', { class: 'muted' }, 'Set up an authenticator app first. A password always needs a code from it too.'));
    return card;
  }
  const pw = h('input', { id: 'npw', type: 'password', autocomplete: 'new-password', minlength: 12 });
  const save = h('button', { type: 'submit' }, acct.hasPassword ? 'Change password' : 'Set password');
  const form = h('form', { class: 'stack' },
    h('div', {}, h('label', { for: 'npw' }, 'New password (12+ characters)'), pw), save);
  form.addEventListener('submit', busy(save, async () => {
    await api('PUT', '/api/account/password', { password: pw.value });
    toast('Password saved. Other devices were signed out.'); reload();
  }));
  card.append(h('p', { class: 'muted' }, acct.hasPassword ? 'A password is set.' : 'No password set. That is fine if you use passkeys.'), form);
  if (acct.hasPassword) {
    const rm = h('button', { class: 'danger' }, 'Remove password');
    rm.addEventListener('click', busy(rm, async () => { await api('DELETE', '/api/account/password'); toast('Password removed.'); reload(); }));
    card.append(rm);
  }
  return card;
}

function recoveryCard(acct) {
  const btn = h('button', { class: 'secondary' }, acct.recoveryCodesLeft ? 'Make new recovery codes' : 'Create recovery codes');
  btn.addEventListener('click', busy(btn, async () => {
    const r = await api('POST', '/api/account/recovery-codes', {});
    showCodes(r.recoveryCodes, () => settingsView('recovery'));
  }));
  return h('section', { class: 'card stack', id: 'sec-recovery' }, h('h2', {}, 'Recovery codes'),
    h('p', { class: 'muted' }, `One-time codes for when you lose your phone. ${acct.recoveryCodesLeft} unused.`),
    acct.totpEnabled ? btn : h('p', { class: 'muted' }, 'Available once the authenticator app is set up.'));
}

function showCodes(codes, after) {
  const done = h('button', {}, 'I saved them');
  const copy = h('button', { class: 'secondary' }, 'Copy');
  copy.addEventListener('click', async () => {
    try { await navigator.clipboard.writeText(codes.join('\n')); toast('Copied.'); } catch { toast('Copy failed; write them down instead.'); }
  });
  done.addEventListener('click', after);
  mount(main, h('section', { class: 'card stack' },
    h('h1', {}, 'Your recovery codes'),
    h('p', {}, 'Save these somewhere safe (a password manager or on paper). Each works once. They will not be shown again.'),
    h('div', { class: 'codes' }, codes.map((c) => h('span', {}, c))),
    h('div', { class: 'row' }, copy, done)));
}

function memberInviteCard() {
  const card = h('section', { class: 'card stack' }, h('h2', {}, 'Invite someone'));
  const open = h('div', {});
  const refresh = async () => {
    const r = await api('GET', '/api/invites/mine');
    mount(open,
      h('p', { class: 'muted' }, `You can have up to ${r.cap} open invitations. ${r.invites.length} open now.`),
      r.invites.length ? h('ul', { class: 'list' }, r.invites.map((i) => {
        const rm = h('button', { class: 'danger' }, 'Cancel');
        rm.addEventListener('click', busy(rm, async () => { await api('DELETE', `/api/invites/mine/${i.id}`); refresh(); }));
        return h('li', {}, h('div', {}, h('strong', {}, i.note || 'Invite'), h('div', { class: 'muted' }, `${i.email ? `For ${i.email} · ` : ''}Expires ${when(i.expiresAt)}`)), rm);
      })) : null);
  };
  card.append(inviteForm({ allowAdmin: false, onCreated: refresh }), open);
  refresh().catch((e) => mount(open, h('p', { class: 'error' }, e.message)));
  return card;
}

function sessionsCard(acct, reload) {
  const others = h('button', { class: 'secondary' }, 'Sign out all other devices');
  others.addEventListener('click', busy(others, async () => {
    const r = await api('POST', '/api/account/sessions/revoke-others', {}); toast(`Signed out ${r.revoked} device(s).`); reload();
  }));
  return h('section', { class: 'card stack', id: 'sec-sessions' }, h('h2', {}, 'Signed-in devices'),
    h('ul', { class: 'list' }, acct.sessions.map((s) => {
      const out = h('button', { class: 'secondary' }, 'Sign out');
      out.addEventListener('click', busy(out, async () => { await api('DELETE', `/api/account/sessions/${s.id}`); reload(); }));
      return h('li', {},
        h('div', {}, h('strong', {}, deviceName(s.userAgent)), s.current ? h('span', { class: 'tag' }, 'this device') : null,
          h('div', { class: 'muted' }, `Last active ${when(s.lastSeenAt)}`)),
        s.current ? null : out);
    })),
    acct.sessions.length > 1 ? others : null);
}

const EVENT_LABELS = {
  'login.passkey': 'Signed in with passkey', 'login.passkey_failed': 'Failed passkey sign-in',
  'login.password_totp': 'Signed in with password + code', 'login.password_recovery_code': 'Signed in with a recovery code',
  'login.password_failed': 'Wrong password attempt', 'login.second_factor_failed': 'Wrong code attempt',
  logout: 'Signed out', 'account.created': 'Account created', 'account.recovered': 'Got back in with a recovery link',
  'passkey.added': 'Passkey added', 'passkey.removed': 'Passkey removed', 'totp.enabled': 'Authenticator turned on',
  'totp.disabled': 'Authenticator turned off', 'password.set': 'Password set', 'password.removed': 'Password removed',
  'recovery_codes.regenerated': 'New recovery codes', 'sessions.revoked_others': 'Signed out other devices',
  'device.added': 'Added a device', 'device.link_created': 'Made a link to add a device', 'email.changed': 'Email changed',
  'admin.unlocked': 'Admin mode unlocked', 'admin.unlock_failed': 'Failed attempt to unlock admin mode',
  'invite.created': 'Made an invite link', 'recovery_link.created': 'A recovery link was made for you',
  'recovery_link.canceled': 'You canceled a recovery link', 'recovery.confirmed': 'You said a recovery was you',
  'recovery.undone': 'Removed a passkey added by a recovery link',
  'user.disabled': 'Your account was turned off', 'user.enabled': 'Your account was turned back on',
  'user.permissions_changed': 'Your permissions were changed',
  'list.imported': 'Brought in lists from a file', 'list.joined': 'Joined a shared list', 'list.left': 'Left a shared list',
  'list.member_removed': 'Took someone off a list', 'list.merged': 'Merged two lists',
  'list.share_created': 'Made a link to share a list', 'list.share_revoked': 'Canceled a share link',
  'list.transferred': 'Gave a list to someone else', 'list.succession': 'A shared list was passed to you',
};

function activityCard(acct) {
  return h('section', { class: 'card', id: 'sec-activity' }, h('h2', {}, 'Recent security activity'),
    h('ul', { class: 'list' }, acct.activity.map((a) => h('li', {},
      h('span', {}, (EVENT_LABELS[a.event] || 'Account change') + (a.by ? ` by ${a.by}` : '')),   // never a raw code like list.merged
      h('span', { class: 'muted' }, `${when(a.created_at)} · ${a.user_agent === null ? 'on the server' : deviceName(a.user_agent)}`)))));
}

/** About RookeryList, for everyone signed in: what it promises, the version, the guide and the credits. */
function aboutAppCard() {
  const status = h('span', { class: 'muted' });
  const label = (v) => (v === 'development' ? 'development version' : v);
  const version = h('span', {}, app.version ? label(app.version) : '…');
  const credits = h('ul', { class: 'credits' }, h('li', { class: 'muted' }, 'Loading…'));
  const update = h('div', { class: 'row', hidden: true });
  const card = h('section', { class: 'card stack', id: 'sec-about' },
    h('div', { class: 'row nowrap about-head' },
      h('img', { src: '/assets/img/icon.svg', alt: '', width: 48, height: 48 }),
      h('div', {}, h('h2', {}, 'About RookeryList'),
        h('p', { class: 'muted' }, 'Your lists, kept on a server your family controls.'))),
    h('p', {}, 'Nothing leaves this server. No ads, no tracking, no connections to other companies.'),
    h('p', {}, 'Questions? Ask the person who invited you.'),
    h('p', {}, 'Version ', version, ' ', status),
    update,
    h('div', { class: 'row' }, h('a', { class: 'btn secondary', href: '#/help' }, '📖 How to use RookeryList')),
    h('details', {},
      h('summary', {}, 'Free software (BSD license) · Credits'),
      h('p', { class: 'muted' }, 'RookeryList is built with these free libraries, thank you to their authors:'),
      credits,
      h('p', { class: 'muted' }, 'Penguin artwork: original, made for RookeryList.')));
  api('GET', '/api/about').then((a) => {
    mount(credits, (a.credits || []).map((c) => h('li', {}, h('strong', {}, c.name), ` · ${c.license}`)));
    // Signed in after this page loaded (the version comes with a signed-in session): learn it now.
    if (!app.version && a.version) { app.version = a.version; version.textContent = label(a.version); }
    if (!a.version || a.version === app.version) {
      status.textContent = isOnline() ? '· up to date ✓' : '';
      return;
    }
    // The server has a newer release than this page: reloading fetches it (the app is network-first).
    mount(update, h('strong', {}, `Update ready: ${label(a.version)}`),
      h('button', { class: 'secondary', onclick: () => location.reload() }, 'Reload now'));
    update.hidden = false;
  }).catch(() => { mount(credits, h('li', { class: 'muted' }, 'Credits need a connection.')); });
  return card;
}

function signOutCard() {
  const btn = h('button', { class: 'secondary big' }, 'Sign out');
  btn.addEventListener('click', busy(btn, async () => {
    // Changes made offline that haven't reached the server yet: try once more, then warn.
    if (await pendingCount()) await flush();
    const waiting = await pendingCount();
    if (waiting && !isOnline()) {
      toast(`You're offline: signing out needs a connection. Your ${waiting === 1 ? 'change is' : `${waiting} changes are`} still saved on this device.`, 6000);
      return;
    }
    if (waiting && !(await confirmLoseChanges(waiting))) return;
    await api('POST', '/api/auth/logout', {});
    app.user = null;
    applyTopbar(null);
    await forgetDevice(); // wipe this device's copy of your lists (and anything still waiting)
    await refreshSession();
    go('/');
  }));
  return h('section', { class: 'card' }, btn);
}

/** Resolves true only if the person really wants to sign out and lose waiting changes. */
function confirmLoseChanges(n) {
  return new Promise((resolve) => {
    const dlg = h('dialog', {});
    const close = (answer) => { dlg.close(); dlg.remove(); resolve(answer); };
    const stay = h('button', { class: 'big' }, 'Stay signed in');
    const lose = h('button', { class: 'danger' }, `Sign out and lose ${n === 1 ? 'it' : 'them'}`);
    stay.addEventListener('click', () => close(false));
    lose.addEventListener('click', () => close(true));
    dlg.addEventListener('cancel', (e) => { e.preventDefault(); close(false); });
    mount(dlg, h('div', { class: 'stack' },
      h('h2', {}, `${n === 1 ? '1 change hasn\'t' : `${n} changes haven't`} been sent yet`),
      h('p', {}, `${n === 1 ? 'It was' : 'They were'} made while offline and ${n === 1 ? 'is' : 'are'} saved only on this device. If you sign out now, ${n === 1 ? 'it' : 'they'} will be lost.`),
      stay, h('div', { class: 'center' }, lose)));
    document.body.append(dlg);
    dlg.showModal();
    stay.focus();
  });
}

// ---------- admin ----------

/** Confirm with the admin's own passkey (or authenticator code) to unlock admin mode. */
async function unlockAdmin(err, codeArea) {
  const { publicKey, totpAvailable } = await api('POST', '/api/admin/unlock/options', {});
  try {
    const credential = await getPasskey(publicKey);
    const r = await api('POST', '/api/admin/unlock', { credential });
    app.adminUntil = r.adminUnlockedUntil;
    return true;
  } catch (e) {
    err.textContent = e.message;
    if (totpAvailable && codeArea && !codeArea.hasChildNodes()) {
      const code = h('input', { id: 'ucode', inputmode: 'numeric', autocomplete: 'one-time-code', maxlength: 7 });
      const go2 = h('button', { type: 'submit' }, 'Unlock with code');
      const f = h('form', { class: 'stack' }, h('label', { for: 'ucode' }, 'Or use a code from your authenticator app'), code, go2);
      mount(codeArea, f);
    }
    return false;
  }
}

function unlockPanel(onDone) {
  const err = h('p', { class: 'error', role: 'alert' });
  const codeArea = h('div', {});
  const btn = h('button', { class: 'big' }, 'Unlock admin mode');
  btn.addEventListener('click', busy(btn, async () => {
    err.textContent = '';
    if (await unlockAdmin(err, codeArea)) onDone();
  }));
  codeArea.addEventListener('submit', async (ev) => {
    ev.preventDefault();
    const input = codeArea.querySelector('input');
    try {
      const r = await api('POST', '/api/admin/unlock', { code: input.value });
      app.adminUntil = r.adminUnlockedUntil;
      onDone();
    } catch (e) { err.textContent = e.message; }
  });
  return h('div', { class: 'stack' },
    h('p', {}, 'Admin tools are locked to keep your account safe. Confirm it is you to unlock them for 15 minutes.'),
    btn, err, codeArea);
}

function unlockAdminDialog() {
  return new Promise((resolve, reject) => {
    const dlg = h('dialog', {});
    const close = () => { dlg.close(); dlg.remove(); };
    const cancel = h('button', { class: 'secondary', onclick: () => { close(); reject(new Error('Admin mode is still locked.')); } }, 'Cancel');
    mount(dlg, h('h2', {}, '🔒 Unlock admin mode'), unlockPanel(() => { close(); renderNav('admin'); resolve(); }), h('div', { class: 'center' }, cancel));
    document.body.append(dlg);
    dlg.showModal();
  });
}

function adminBanner() {
  const t = new Date(app.adminUntil * 1000).toLocaleTimeString(undefined, { timeStyle: 'short' });
  const lock = h('button', { class: 'secondary' }, 'Lock now');
  lock.addEventListener('click', busy(lock, async () => {
    await api('POST', '/api/admin/lock', {});
    app.adminUntil = null;
    go('/');
  }));
  return h('div', { class: 'card row spread' }, h('span', {}, `🔓 Admin mode is on (locks around ${t} if idle).`), lock);
}

async function adminView(section) {
  try { app.adminUntil = (await refreshSession()).adminUnlockedUntil; } catch { /* keep last known */ }
  renderNav('admin');
  if (!adminUnlocked()) {
    return mount(main, h('h1', {}, 'Admin'), h('section', { class: 'card' }, unlockPanel(() => { renderNav('admin'); adminView(section); })));
  }
  mount(main, h('p', { class: 'muted center' }, 'Loading…'));
  let users, invites, about;
  try {
    [{ users }, { invites }, about] = await Promise.all([api('GET', '/api/admin/users'), api('GET', '/api/admin/invites'), api('GET', '/api/admin/about')]);
  } catch (e) { return handleAuthError(e); }
  const reload = () => adminView();

  // Open links refresh on their own (new invite, cancel, recovery link) without
  // re-rendering the page, so a freshly created link stays on screen to copy.
  const openLinks = h('div', {});
  const renderOpenLinks = (list) => {
    const items = list.map((i) => {
      const rm = h('button', { class: 'danger' }, 'Cancel');
      rm.addEventListener('click', busy(rm, async () => { await api('DELETE', `/api/admin/invites/${i.id}`); refreshOpenLinks(); }));
      return h('li', {}, h('div', {}, h('strong', {}, i.purpose === 'recovery' ? `Recovery for ${i.targetName}` : (i.note || 'Invite')),
        h('div', { class: 'muted' }, `${i.email ? `For ${i.email} · ` : ''}${i.createdBy ? `By ${i.createdBy} · ` : ''}${i.makeAdmin ? 'admin · ' : i.grantCanInvite ? 'can invite · ' : ''}Expires ${when(i.expiresAt)}`)), rm);
    });
    mount(openLinks, items.length ? h('ul', { class: 'list' }, items) : h('p', { class: 'muted' }, 'None.'));
  };
  const refreshOpenLinks = async () => {
    try { renderOpenLinks((await api('GET', '/api/admin/invites')).invites); } catch (e) { toast(e.message); }
  };
  renderOpenLinks(invites);

  const form = h('section', { class: 'card stack' }, h('h2', {}, 'Invite someone'), inviteForm({ allowAdmin: true, onCreated: refreshOpenLinks }));

  const userItems = users.map((u) => {
    const actions = h('div', { class: 'row' });
    if (u.id !== app.user.id) {
      const rec = h('button', { class: 'secondary' }, 'Recovery link');
      rec.addEventListener('click', busy(rec, async () => {
        const r = await api('POST', `/api/admin/users/${u.id}/recovery-link`, {});
        mount(actions, linkBox(r.link, `Give this to ${u.displayName}. Valid ${r.expiresInHours} hours, works once. `
          + `${u.displayName} will see on their own devices that you made it.`));
        refreshOpenLinks();
      }));
      const inv = h('button', { class: 'secondary' }, u.canInvite && !u.isAdmin ? 'Stop invites' : 'Allow invites');
      inv.hidden = u.isAdmin;
      inv.addEventListener('click', busy(inv, async () => {
        const r = await api('POST', `/api/admin/users/${u.id}/permissions`, { canInvite: !u.canInvite });
        if (r.invitesCancelled) toast(`Canceled ${r.invitesCancelled} open invite(s).`);
        reload();
      }));
      const adm = h('button', { class: 'secondary' }, u.isAdmin ? 'Remove admin' : 'Make admin');
      adm.addEventListener('click', busy(adm, async () => {
        await api('POST', `/api/admin/users/${u.id}/permissions`, { isAdmin: !u.isAdmin }); reload();
      }));
      const tog = h('button', { class: u.disabled ? 'secondary' : 'danger' }, u.disabled ? 'Enable' : 'Disable');
      tog.addEventListener('click', busy(tog, async () => {
        await api('POST', `/api/admin/users/${u.id}/${u.disabled ? 'enable' : 'disable'}`, {}); reload();
      }));
      actions.append(inv, adm, rec, tog);
    }
    return h('li', {},
      h('div', {}, h('strong', {}, u.displayName), ' ', u.isAdmin ? h('span', { class: 'tag' }, 'admin') : null,
        !u.isAdmin && u.canInvite ? h('span', { class: 'tag' }, 'can invite') : null,
        u.disabled ? h('span', { class: 'tag' }, 'disabled') : null,
        h('div', { class: 'muted' }, `${u.email} · ${u.passkeys} passkey(s)${u.totp ? ' · authenticator' : ''} · last seen ${when(u.lastSeenAt)}`),
        u.invitedBy ? h('div', { class: 'muted' }, `Invited by ${u.invitedBy}`) : null),
      actions);
  });

  mount(main, h('h1', {}, 'Admin'), adminBanner(), form,
    h('section', { class: 'card', id: 'sec-people' }, h('h2', {}, 'People'), h('ul', { class: 'list' }, userItems)),
    h('section', { class: 'card' }, h('h2', {}, 'Open links'), openLinks),
    aboutCard(about));
  spotlight(section);
}

/** Admin-only: what is running (kept off public pages, versions help attackers). */
function aboutCard(a) {
  const row = (k, v) => h('li', {}, h('span', { class: 'muted' }, k), h('strong', {}, v));
  return h('section', { class: 'card', id: 'sec-about' }, h('h2', {}, 'About'),
    h('ul', { class: 'list' },
      row('RookeryList', a.version),
      row('Database schema', a.schema || 'none'),
      row('PHP', a.php),
      row('MySQL', a.mysql)));
}

/** Invite form used by admins (Admin page) and by members allowed to invite (Settings). */
function inviteForm({ allowAdmin, onCreated }) {
  const note = h('input', { id: 'inote', maxlength: 100, placeholder: 'e.g. For Mom' });
  const email = h('input', { id: 'iemail', type: 'email', maxlength: 254, placeholder: 'their@email.com', autocomplete: 'off' });
  const days = h('input', { id: 'idays', type: 'number', min: 1, max: 30, value: 7 });
  const asAdmin = h('input', { id: 'iadmin', type: 'checkbox' });
  const canInv = h('input', { id: 'icaninv', type: 'checkbox' });
  const create = h('button', { type: 'submit' }, 'Create invite link');
  const result = h('div', { class: 'stack' });
  const form = h('form', { class: 'stack' },
    h('div', {}, h('label', { for: 'inote' }, 'Who is it for? (only you see this)'), note),
    h('div', {}, h('label', { for: 'iemail' }, 'Their email (optional)'), email,
      h('p', { class: 'muted' }, 'If you fill this in, the link only works for that email address.')),
    h('div', {}, h('label', { for: 'idays' }, 'Valid for (days)'), days),
    allowAdmin ? switchRow(canInv, 'Let them invite others') : null,
    allowAdmin ? switchRow(asAdmin, 'Make them an administrator') : null,
    create, result);
  form.addEventListener('submit', busy(create, async () => {
    const r = await api('POST', '/api/invites', {
      note: note.value, email: email.value, days: Number(days.value),
      makeAdmin: allowAdmin && asAdmin.checked, grantCanInvite: allowAdmin && canInv.checked,
    });
    note.value = '';
    email.value = '';
    mount(result, linkBox(r.link, `Send this link to them. It works once and expires in ${r.expiresInDays} days.`));
    onCreated?.();
  }));
  return form;
}

function handleAuthError(e) {
  if (e instanceof ApiError && e.status === 401) {
    app.user = null;
    applyTopbar(null);
    setOfflineUser(null);
    go('/');
    return;
  }
  mount(main, h('p', { class: 'error center' }, e.message));
}

boot();
