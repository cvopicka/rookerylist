// Download your lists (v0.5.1). Everything happens here in the browser, from the same list data the
// app already loads (so the text formats also work from the saved offline copy):
//   * JSON     – complete; RookeryList can bring it back in (Settings → Bring in your lists)
//   * Markdown – easy to read or print
//   * CSV      – for a spreadsheet
//   * Full backup (.zip) – all three, one Markdown file per list, and every photo (needs a connection)
// Nobody's name is in the file except whose list it is (decided 2026-11-26).
import { api } from './api.js';
import { h, mount, toast } from './dom.js';

export const EXPORT_FORMAT = 'rookerylist-export';
const count = (n, word) => `${n.toLocaleString()} ${word}${n === 1 ? '' : 's'}`;
const today = () => new Date().toISOString().slice(0, 10);

/** Server time "2025-06-07 12:00:00(.123)" (UTC) → "2025-06-07T12:00:00Z" (ISO 8601). */
function iso(t) {
  if (!t) return null;
  return `${String(t).replace(' ', 'T').replace(/\.\d+$/, '')}Z`;
}

// ---------- gathering ----------

async function gather(lists, withPhotos) {
  const out = [];
  for (const l of lists) {
    const data = await api('GET', `/api/lists/${l.id}`);
    out.push({
      name: l.name,
      kind: l.kind,
      ...(l.isOwner ? {} : { ownedBy: l.ownerName || 'someone else' }),
      shared: l.memberCount > 1,
      items: data.items.map((i) => ({
        title: i.title,
        notes: i.notes || '',
        dueDate: i.dueDate || null,
        important: !!i.important,
        completedAt: iso(i.completedAt),
        addedAt: iso(i.addedAt),
        steps: (i.steps || []).map((s) => ({ title: s.title, completedAt: iso(s.completedAt) })),
        photoCount: (i.photos || []).length,
        ...(withPhotos ? { photos: (i.photos || []).map((p) => ({ file: `photos/${p.id}.jpg`, url: p.url })) } : {}),
      })),
    });
  }
  // Open items first (newest first, as the server sends them), then completed ones, newest first.
  for (const l of out) {
    l.items.sort((a, b) => (!!a.completedAt - !!b.completedAt) || (a.completedAt ? b.completedAt.localeCompare(a.completedAt) : 0));
  }
  return { format: EXPORT_FORMAT, version: 1, exportedAt: new Date().toISOString(), photosIncluded: withPhotos, lists: out };
}

// ---------- the three formats ----------

function toJson(model) {
  // Photo addresses only work on this server: the file names inside the .zip are what matter.
  const clean = structuredClone(model);
  for (const l of clean.lists) for (const i of l.items) if (i.photos) i.photos = i.photos.map((p) => p.file);
  return JSON.stringify(clean, null, 2);
}

/**
 * Markdown-safe text, escaping only what would otherwise change how it looks: paired * _ ` (emphasis,
 * code), [..] (links), HTML-like <tags, a backslash before punctuation, and a # starting a note line.
 * "2*3", "Ben's" and "A & B" stay exactly as typed.
 */
function mdText(s, lineStart = false) {
  let t = String(s).replace(/\\(?=[!-/:-@[-`{-~])/g, '\\\\');
  for (const ch of ['*', '`']) {
    if (t.split(ch).length > 2) t = t.split(ch).join(`\\${ch}`);
  }
  // Underscores inside a word (my_list_name) never mean emphasis; only ones at a word's edge might.
  const word = (c) => c !== undefined && /[\p{L}\p{N}]/u.test(c);
  const edge = [...t].map((c, k, a) => c === '_' && !(word(a[k - 1]) && word(a[k + 1])));
  if (edge.filter(Boolean).length > 1) t = [...t].map((c, k) => (edge[k] ? '\\_' : c)).join('');
  t = t.replace(/\[(?=[^\]]*\])/g, '\\[').replace(/<(?=[A-Za-z/!?])/g, '\\<');
  if (lineStart) t = t.replace(/^(#|>|[-+*] )/, '\\$1').replace(/^(\d+)([.)] )/, '$1\\$2');
  return t;
}

function itemLines(i, photoBase) {
  const extra = [
    i.important ? '⭐' : null,
    i.dueDate ? `due ${i.dueDate}` : null,
    i.completedAt ? `done ${i.completedAt.slice(0, 10)}` : null,
    i.photoCount && !i.photos ? `📷 ${count(i.photoCount, 'photo')}` : null,
  ].filter(Boolean);
  const out = [`- [${i.completedAt ? 'x' : ' '}] ${mdText(i.title)}${extra.length ? ` · ${extra.join(' · ')}` : ''}`];
  for (const s of i.steps) out.push(`  - [${s.completedAt ? 'x' : ' '}] ${mdText(s.title)}`);
  if (i.notes) for (const line of i.notes.split('\n')) out.push(`  > ${mdText(line, true)}`);
  for (const p of i.photos || []) out.push(`  ![photo](${photoBase}${p.file})`);
  return out;
}

/** One list: things still to do first, then a "Completed" section (as the app shows it). */
function listMarkdown(l, level, photoBase = '') {
  const hashes = '#'.repeat(level);
  const out = [`${hashes} ${mdText(l.name)}${l.ownedBy ? ` (${mdText(l.ownedBy)}'s list)` : ''}${l.kind === 'staples' ? ' 📌' : ''}`, ''];
  const open = l.items.filter((i) => !i.completedAt);
  const done = l.items.filter((i) => i.completedAt);
  if (!l.items.length) out.push('_Empty_', '');
  if (open.length) out.push(...open.flatMap((i) => itemLines(i, photoBase)), '');
  if (done.length) out.push(`${hashes}# Completed`, '', ...done.flatMap((i) => itemLines(i, photoBase)), '');
  return out;
}

/** files: in a full backup, the lists/ file of each list, for a contents line linking to them. */
function toMarkdown(model, files = null) {
  const out = [`# RookeryList · ${model.exportedAt.slice(0, 10)}`, ''];
  if (files) {
    const link = (l, k) => `[${mdText(l.name)}${l.ownedBy ? ` (${mdText(l.ownedBy)}'s)` : ''}](lists/${encodeURIComponent(files[k]).replace(/[()']/g, (c) => `%${c.charCodeAt(0).toString(16).toUpperCase()}`)})`;
    out.push(`Lists: ${model.lists.map(link).join(' · ')}`, '');
  }
  return [...out, ...model.lists.flatMap((l) => listMarkdown(l, 2))].join('\n');
}

/** A file name that works on Windows, macOS and Linux (emoji are fine); same names get told apart. */
function fileNames(lists) {
  const used = new Set();
  return lists.map((l) => {
    let base = `${l.name}${l.ownedBy ? ` (${l.ownedBy}'s)` : ''}`
      .replace(/[\\/:*?"<>|\p{Cc}]/gu, '-').replace(/\s+/g, ' ').trim().replace(/^[.\s]+|[.\s]+$/g, '').slice(0, 80) || 'List';
    if (/^(con|prn|aux|nul|com\d|lpt\d)$/i.test(base)) base = `${base}-list`;
    let name = base;
    for (let n = 2; used.has(name.toLowerCase()); n++) name = `${base} (${n})`;
    used.add(name.toLowerCase());
    return `${name}.md`;
  });
}

/** One CSV cell. Cells a spreadsheet would run as a formula (= + - @) get a leading ' so they stay text. */
function cell(v) {
  let s = v === null || v === undefined ? '' : String(v);
  if (/^[=+\-@\t\r]/.test(s)) s = `'${s}`;
  return `"${s.replace(/"/g, '""')}"`;
}

function toCsv(model) {
  const rows = [['List', 'Whose list', 'Title', 'Done', 'Completed', 'Due', 'Important', 'Notes', 'Steps', 'Added', 'Photos']];
  for (const l of model.lists) {
    for (const i of l.items) {
      rows.push([l.name, l.ownedBy || 'mine', i.title, i.completedAt ? 'yes' : 'no', i.completedAt?.slice(0, 10), i.dueDate,
        i.important ? 'yes' : '', i.notes, i.steps.map((s) => `${s.completedAt ? '[x]' : '[ ]'} ${s.title}`).join('\n'),
        // In a full backup: which photo files (inside the .zip) belong to it. On its own: how many it has.
        i.addedAt?.slice(0, 10), i.photos ? i.photos.map((p) => p.file).join('\n') : (i.photoCount || '')]);
    }
  }
  // Byte order mark + CRLF: what spreadsheet programs expect, so accents and emoji open correctly.
  return `\uFEFF${rows.map((r) => r.map(cell).join(',')).join('\r\n')}\r\n`;
}

// ---------- a .zip (stored: photos are already compressed JPEGs) ----------

const CRC = (() => {
  const t = new Uint32Array(256);
  for (let n = 0; n < 256; n++) {
    let c = n;
    for (let k = 0; k < 8; k++) c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1;
    t[n] = c >>> 0;
  }
  return t;
})();

function crc32(bytes) {
  let c = 0xFFFFFFFF;
  for (let i = 0; i < bytes.length; i++) c = CRC[(c ^ bytes[i]) & 0xFF] ^ (c >>> 8);
  return (c ^ 0xFFFFFFFF) >>> 0;
}

/** files: [{ name, bytes: Uint8Array }] → Blob. */
export function zip(files) {
  const enc = new TextEncoder();
  const d = new Date();
  const time = (d.getHours() << 11) | (d.getMinutes() << 5) | (d.getSeconds() >> 1);
  const date = ((d.getFullYear() - 1980) << 9) | ((d.getMonth() + 1) << 5) | d.getDate();
  const parts = [];
  const central = [];
  let offset = 0;
  for (const f of files) {
    const name = enc.encode(f.name);
    const crc = crc32(f.bytes);
    const head = new DataView(new ArrayBuffer(30));
    head.setUint32(0, 0x04034b50, true); head.setUint16(4, 20, true); head.setUint16(6, 0x0800, true); // UTF-8 names
    head.setUint16(10, time, true); head.setUint16(12, date, true); head.setUint32(14, crc, true);
    head.setUint32(18, f.bytes.length, true); head.setUint32(22, f.bytes.length, true); head.setUint16(26, name.length, true);
    parts.push(head, name, f.bytes);
    const dir = new DataView(new ArrayBuffer(46));
    dir.setUint32(0, 0x02014b50, true); dir.setUint16(4, 20, true); dir.setUint16(6, 20, true); dir.setUint16(8, 0x0800, true);
    dir.setUint16(12, time, true); dir.setUint16(14, date, true); dir.setUint32(16, crc, true);
    dir.setUint32(20, f.bytes.length, true); dir.setUint32(24, f.bytes.length, true); dir.setUint16(28, name.length, true);
    dir.setUint32(42, offset, true);
    central.push(dir, name);
    offset += 30 + name.length + f.bytes.length;
  }
  const size = central.reduce((n, p) => n + p.byteLength, 0);
  const end = new DataView(new ArrayBuffer(22));
  end.setUint32(0, 0x06054b50, true); end.setUint16(8, files.length, true); end.setUint16(10, files.length, true);
  end.setUint32(12, size, true); end.setUint32(16, offset, true);
  return new Blob([...parts, ...central, end], { type: 'application/zip' });
}

/**
 * Opens a .zip (ours, or one re-zipped by the computer): Map of file name → async () => Uint8Array.
 * Null if it isn't a zip. Files are only unpacked when asked for.
 */
export async function unzip(blob) {
  const buf = new Uint8Array(await blob.arrayBuffer());
  const v = new DataView(buf.buffer);
  let e = buf.length - 22;
  while (e >= 0 && v.getUint32(e, true) !== 0x06054b50) e--;
  if (e < 0) return null;
  let p = v.getUint32(e + 16, true);
  const dec = new TextDecoder();
  const files = new Map();
  for (let n = v.getUint16(e + 10, true); n > 0; n--) {
    if (p + 46 > buf.length || v.getUint32(p, true) !== 0x02014b50) return null;
    const method = v.getUint16(p + 10, true);
    const csize = v.getUint32(p + 20, true);
    const nlen = v.getUint16(p + 28, true);
    const name = dec.decode(buf.subarray(p + 46, p + 46 + nlen));
    const at = v.getUint32(p + 42, true);
    files.set(name, async () => {
      const start = at + 30 + v.getUint16(at + 26, true) + v.getUint16(at + 28, true);
      const data = buf.subarray(start, start + csize);
      if (method === 0) return data;
      if (method === 8 && typeof DecompressionStream === 'function') {
        return new Uint8Array(await new Response(new Blob([data]).stream().pipeThrough(new DecompressionStream('deflate-raw'))).arrayBuffer());
      }
      throw new Error('That .zip uses a kind of compression RookeryList can\'t read.');
    });
    p += 46 + nlen + v.getUint16(p + 30, true) + v.getUint16(p + 32, true);
  }
  return files;
}

// ---------- the screen ----------

function save(blob, name) {
  const url = URL.createObjectURL(blob);
  const a = h('a', { href: url, download: name, hidden: true });
  document.body.append(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 60_000);
}

async function photoBytes(url) {
  for (let attempt = 0; attempt < 2; attempt++) {
    try {
      const res = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
      if (res.ok) return new Uint8Array(await res.arrayBuffer());
    } catch { /* try once more */ }
  }
  throw new Error('Some photos couldn\'t be downloaded. Check your connection and try again.');
}

export async function exportView(main) {
  mount(main, h('p', { class: 'muted center' }, 'Loading…'));
  let lists;
  try { lists = (await api('GET', '/api/lists')).lists; } catch (e) { return mount(main, h('p', { class: 'error' }, e.message)); }

  const rows = lists.map((l, i) => {
    const box = h('input', { type: 'checkbox', class: 'pick', id: `el${i}`, checked: true });
    const n = l.openCount + l.doneCount;
    return { l, box, row: h('li', { class: 'row nowrap' }, box,
      h('label', { for: `el${i}`, class: 'plain' }, h('strong', {}, l.name),
        h('span', { class: 'muted' }, ` · ${l.isOwner ? '' : `${l.ownerName}'s list · `}${l.kind === 'staples' ? '📌 ' : ''}${n ? count(n, 'item') : 'empty'}`))) };
  });

  const formats = [
    ['json', 'JSON', 'Everything, and RookeryList can bring it back in.'],
    ['md', 'Markdown', 'Easy to read or print.'],
    ['csv', 'CSV', 'Opens in a spreadsheet.'],
    ['zip', 'Full backup (.zip)', 'All three, plus every photo. Needs a connection, and can be large.'],
  ].map(([value, label, help], i) => {
    const radio = h('input', { type: 'radio', name: 'efmt', id: `ef${value}`, value, checked: i === 0 });
    return { radio, row: h('div', { class: 'row nowrap' }, radio, h('label', { for: `ef${value}`, class: 'plain' }, h('strong', {}, label), h('span', { class: 'muted' }, ` · ${help}`))) };
  });

  const go = h('button', { class: 'big' }, 'Download');
  // A phone's share sheet (Gmail, Messages, Drive…): the person picks who gets it and presses Send.
  // RookeryList itself never sends anything. Shown only where the browser can share files.
  const canShareFiles = !!navigator.canShare && navigator.canShare({ files: [new File(['x'], 'x.txt', { type: 'text/plain' })] });
  const send = canShareFiles ? h('button', { class: 'big secondary' }, 'Send…') : null;
  const status = h('p', { class: 'muted', role: 'status', 'aria-live': 'polite' });

  /** Builds the chosen file: { blob, name, items, lists }. */
  async function build(fmt) {
    const chosen = rows.filter((r) => r.box.checked).map((r) => r.l);
    if (!chosen.length) { toast('Tick at least one list.'); return null; }
    status.textContent = 'Gathering your lists…';
    const model = await gather(chosen, fmt === 'zip');
    const name = `rookerylist-${today()}`;
    const done = { items: model.lists.reduce((n, l) => n + l.items.length, 0), lists: model.lists.length };
    if (fmt === 'json') return { ...done, blob: new Blob([toJson(model)], { type: 'application/json' }), name: `${name}.json` };
    if (fmt === 'md') return { ...done, blob: new Blob([toMarkdown(model)], { type: 'text/markdown' }), name: `${name}.md` };
    if (fmt === 'csv') return { ...done, blob: new Blob([toCsv(model)], { type: 'text/csv' }), name: `${name}.csv` };
    const enc = new TextEncoder();
    const photos = model.lists.flatMap((l) => l.items.flatMap((i) => i.photos || []));
    const files = [];
    const seen = new Set();
    for (const [k, p] of photos.entries()) {
      if (seen.has(p.file)) continue; // a linked item is on several lists: its photos once
      seen.add(p.file);
      status.textContent = `Downloading photos… ${k + 1} of ${photos.length}`;
      files.push({ name: `${name}/${p.file}`, bytes: await photoBytes(p.url) });
    }
    const perList = fileNames(model.lists);
    files.unshift(
      { name: `${name}/rookerylist.json`, bytes: enc.encode(toJson(model)) },
      { name: `${name}/rookerylist.md`, bytes: enc.encode(toMarkdown(model, perList)) },
      { name: `${name}/rookerylist.csv`, bytes: enc.encode(toCsv(model)) },
      // One file per list too: notes apps (Obsidian, Joplin…) make one note per file.
      ...perList.map((f, k) => ({ name: `${name}/lists/${f}`, bytes: enc.encode(listMarkdown(model.lists[k], 1, '../').join('\n')) })));
    return { ...done, blob: zip(files), name: `${name}.zip` };
  }

  /**
   * Phones only share certain file types. Chrome on Android takes text, CSV, PDF and images, and it says
   * "yes" when asked whether it can share a .json, then refuses with "Permission denied" (found on a real
   * phone, 2026-11-27). So never trust canShare for the type: JSON and Markdown always go as plain .txt
   * (the import reads a backup by its contents), CSV as .csv, and a .zip is never sent from here.
   */
  function shareable(blob, name) {
    const as = (n, type) => new File([blob], n, { type });
    if (name.endsWith('.json')) return as(name.replace(/\.json$/, '-backup.txt'), 'text/plain');
    if (name.endsWith('.md')) return as(name.replace(/\.md$/, '-lists.txt'), 'text/plain');
    if (name.endsWith('.csv')) return as(name, 'text/csv');
    return null;
  }

  const run = (sharing) => async () => {
    const fmt = formats.find((f) => f.radio.checked).radio.value;
    go.disabled = true;
    if (send) send.disabled = true;
    try {
      const out = await build(fmt);
      if (!out) return;
      const summary = `${count(out.lists, 'list')}, ${count(out.items, 'item')}`;
      if (!sharing) {
        save(out.blob, out.name);
        status.textContent = `✓ ${summary}. Look in your Downloads.`;
        return;
      }
      const file = shareable(out.blob, out.name);
      if (!file) {
        status.textContent = fmt === 'zip'
          ? 'This phone can\'t send a .zip from here. Use Download, then send it from your files.'
          : 'This phone can\'t send that kind of file. Use Download instead.';
        return;
      }
      const asTxt = out.name.endsWith('.json') ? ` as ${file.name} (RookeryList can bring it back in)` : '';
      const shareNow = async () => {
        await navigator.share({ files: [file], title: 'RookeryList' });
        status.textContent = `✓ ${summary}, handed to your phone to send${asTxt}.`;
      };
      try {
        await shareNow();
      } catch (e) {
        if (e?.name === 'AbortError') { status.textContent = ''; return; }
        if (e?.name !== 'NotAllowedError') { status.textContent = `✗ ${e.message || 'Sending didn\'t work.'}`; return; }
        // Phones only open Share right after a tap. Gathering a big set of lists takes longer than
        // that, so the file waits here for one more tap.
        const now = h('button', { class: 'big' }, '📤 Send it now');
        now.addEventListener('click', () => {
          shareNow().catch((err) => { status.textContent = err?.name === 'AbortError' ? '' : `✗ ${err.message || 'Sending didn\'t work.'}`; });
        });
        mount(status, `Ready: ${summary}. `, now);
      }
    } catch (e) {
      status.textContent = `✗ ${e.message}`;
    } finally {
      go.disabled = false;
      if (send) send.disabled = false;
    }
  };
  go.addEventListener('click', run(false));
  send?.addEventListener('click', run(true));

  mount(main,
    h('a', { href: '#/settings/file', class: 'back' }, '‹ Your lists in a file'),
    h('h1', {}, 'Download your lists'),
    h('section', { class: 'card stack' },
      h('h2', {}, 'Which lists'),
      h('ul', { class: 'list export-list' }, rows.map((r) => r.row)),
      h('p', { class: 'muted' }, 'Completed items are included. Lists shared with you are marked with whose they are; nobody else\'s name is in the file.')),
    h('section', { class: 'card stack' },
      h('h2', {}, 'What kind of file'),
      h('div', { class: 'stack export-formats' }, formats.map((f) => f.row)),
      h('div', { class: 'row' }, go, send), status,
      send ? h('p', { class: 'muted' }, 'Send… opens your phone\'s Share: pick your email or messages app, choose who gets it, and press Send there. To keep a backup, send yourself the JSON.') : null));
}
