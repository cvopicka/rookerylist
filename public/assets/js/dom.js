// Tiny DOM helpers. Text is always set via textContent, never innerHTML,
// so user-supplied data can never inject markup (XSS-safe by construction).

/**
 * h('button', {class: 'big', onclick: fn}, 'Label', childNode, ...)
 */
export function h(tag, attrs = {}, ...children) {
  const el = document.createElement(tag);
  // Buttons default to type="button": a bare <button> inside a <form> would submit it
  // (that bug once made "Copy link" create a fresh invite on every click).
  if (tag === 'button' && !(attrs && 'type' in attrs)) el.type = 'button';
  for (const [k, v] of Object.entries(attrs || {})) {
    if (v === null || v === undefined || v === false) continue;
    if (k.startsWith('on') && typeof v === 'function') el.addEventListener(k.slice(2), v);
    else if (k === 'class') el.className = v;
    else if (v === true) el.setAttribute(k, '');
    else el.setAttribute(k, String(v));
  }
  for (const c of children.flat(Infinity)) {
    if (c === null || c === undefined || c === false) continue;
    el.append(c instanceof Node ? c : document.createTextNode(String(c)));
  }
  return el;
}

export function mount(el, ...children) {
  el.replaceChildren(...children.flat(Infinity).filter(Boolean));
}

let toastTimer;
/** Brief message at the bottom. Optional action, e.g. { label: 'Undo', onClick }. */
// The phone's on-screen keyboard covers the bottom of the page without resizing it (Android Chrome), so
// a message at the bottom would hide behind it. Keep the toast just above whatever the keyboard covers.
function placeToast() {
  const t = document.getElementById('toast');
  const vv = window.visualViewport;
  if (!t || !vv) return;
  const covered = Math.max(0, Math.round(window.innerHeight - vv.height - vv.offsetTop));
  t.style.setProperty('--keyboard', `${covered}px`);
}
window.visualViewport?.addEventListener('resize', placeToast);
window.visualViewport?.addEventListener('scroll', placeToast);

/** action: one {label, onClick} or a list of them (e.g. "Use Kibble" / "Keep both"). */
export function toast(message, ms = 3500, action = null) {
  const t = document.getElementById('toast');
  placeToast();
  t.replaceChildren(document.createTextNode(message));
  for (const a of [action].flat().filter(Boolean)) {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = 'toast-action';
    b.textContent = a.label;
    b.addEventListener('click', () => { t.hidden = true; a.onClick(); });
    t.append(' ', b);
  }
  t.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { t.hidden = true; }, action ? Math.max(ms, 6000) : ms);
}

/** Disable a button while an async action runs; shows errors as a toast. */
/**
 * An on/off setting as a switch (v0.6.10): text on the left, a big switch on the right, the whole row
 * tappable, like a phone's own settings. `help` is an optional gray line under the title.
 */
export function switchRow(input, title, help = null) {
  input.classList.add('switch');
  input.setAttribute('role', 'switch');
  return h('label', { class: 'switch-row' }, h('span', { class: 'text' }, title, help ? h('span', { class: 'muted switch-help' }, help) : null), input);
}

export function busy(button, fn) {
  return async (ev) => {
    ev?.preventDefault?.();
    if (button.disabled) return;
    button.disabled = true;
    try { await fn(ev); } catch (e) { toast(e.message || 'Something went wrong.'); } finally { button.disabled = false; }
  };
}

export function when(dateStr) {
  if (!dateStr) return 'never';
  const d = new Date(dateStr.replace(' ', 'T') + 'Z');
  return d.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

/** Rough, friendly device description from a User-Agent string. */
export function deviceName(ua = '') {
  const os = /Android/.test(ua) ? 'Android' : /iPhone|iPad/.test(ua) ? 'iPhone/iPad' : /Windows/.test(ua) ? 'Windows'
    : /Mac OS/.test(ua) ? 'Mac' : /Linux/.test(ua) ? 'Linux' : 'Unknown device';
  const br = /Edg\//.test(ua) ? 'Edge' : /Firefox\//.test(ua) ? 'Firefox' : /Chrome\//.test(ua) ? 'Chrome' : /Safari\//.test(ua) ? 'Safari' : 'browser';
  return `${br} on ${os}`;
}

/** A link with Copy (and the phone's Share sheet where available). */
export function linkBox(link, help) {
  const copy = h('button', { class: 'secondary' }, 'Copy link');
  copy.addEventListener('click', async () => {
    try { await navigator.clipboard.writeText(link); toast('Link copied.'); } catch { toast('Copy failed; select and copy it manually.'); }
  });
  const share = navigator.share ? h('button', { class: 'secondary', onclick: () => navigator.share({ url: link }).catch(() => {}) }, 'Share…') : null;
  return h('div', { class: 'stack' }, h('p', {}, help), h('p', { class: 'mono' }, link), h('div', { class: 'row' }, copy, share));
}

/**
 * Hand text to the device's share sheet (Messages, Gmail…); the person picks who gets it and presses Send.
 * Without a share sheet (most desktop browsers) the text is copied instead. RookeryList never sends anything.
 */
export async function shareText(title, text) {
  if (navigator.share) {
    try { await navigator.share({ title, text }); return; } catch (e) { if (e?.name === 'AbortError') return; }
  }
  try {
    await navigator.clipboard.writeText(text);
    toast('Copied. Paste it into a message or email.');
  } catch {
    toast('This browser can\'t share or copy here. Use Settings → Download your lists instead.', 5000);
  }
}
