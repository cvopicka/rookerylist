// Import from a file (v0.5). RookeryList never connects to another service: this screen reads a file
// you choose, here in the browser, shows what it would bring in, and sends plain items to the server
// in small batches. The server combines repeats with the same rule again, so batches, re-importing
// and adding to an existing list never create duplicates.
//
// Readers turn a file into [{ name, note, suggest, tasks: [task] }] where a task is
// { title, notes, completedAt, addedAt, dueDate, important, steps: [{ title, completedAt }], repeating }.
// Today: RookeryList's own export (JSON, or a full-backup .zip, photos included), CSV (ours, Outlook's
// tasks export, or any spreadsheet with a Title column) and the export.json made by
// tools/ms-todo-export.php (Microsoft Graph format). Microsoft's own export gets a reader once Microsoft
// publishes it. Markdown is deliberately NOT read (decided 2026-11-26): it is written for people, and
// reading it back would mean guessing, which could bring in wrong data.
import { api, apiUpload } from './api.js';
import { h, mount, toast } from './dom.js';
import { EXPORT_FORMAT, unzip } from './export.js';

const fold = (s) => String(s).replace(/[\p{Cc}\s]+/gu, ' ').trim().normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
const count = (n, word) => `${n.toLocaleString()} ${word}${n === 1 ? '' : 's'}`;
const MAX_BATCH_BYTES = 200 * 1024; // the server takes up to 256 KB per request
const MAX_BATCH_ITEMS = 500;

// ---------- reading a Microsoft To Do export (Graph format) ----------

/** "2024-09-11T06:00:00.0000000" in UTC (or with a zone) → Date, or null. */
function graphTime(v) {
  if (!v) return null;
  const s = typeof v === 'string' ? v : v.dateTime;
  if (typeof s !== 'string') return null;
  const zoned = /[zZ]|[+-]\d\d:?\d\d$/.test(s) || (typeof v === 'object' && v.timeZone && v.timeZone !== 'UTC');
  const d = new Date(zoned ? s.replace(/(\.\d{3})\d+/, '$1') : `${s.replace(/(\.\d{3})\d+/, '$1')}Z`);
  return Number.isNaN(d.getTime()) ? null : d;
}

/** To Do keeps a due date as midnight in your time zone, written in UTC: noon-shifting gives the day. */
function dueDay(v) {
  const d = graphTime(v);
  return d ? new Date(d.getTime() + 12 * 3600e3).toISOString().slice(0, 10) : null;
}

function noteText(body) {
  if (!body || typeof body.content !== 'string') return '';
  if (body.contentType !== 'html') return body.content.trim();
  // Parsed into an inert document (nothing runs, nothing is shown); only the text is kept.
  return (new DOMParser().parseFromString(body.content, 'text/html').body.textContent || '').trim();
}

function readMicrosoft(data) {
  if (!data || !Array.isArray(data.lists) || !data.lists.every((l) => l && Array.isArray(l.tasks))) return null;
  return data.lists.map((l) => {
    const tasks = l.tasks.filter((t) => t && typeof t.title === 'string').map((t) => {
      const added = graphTime(t.createdDateTime);
      const done = t.status === 'completed';
      // Completion is stored as a date only: noon UTC keeps it on the same day in the Americas and Europe.
      const doneDay = done ? (graphTime(t.completedDateTime) || graphTime(t.lastModifiedDateTime) || added) : null;
      return {
        title: t.title,
        notes: noteText(t.body),
        completedAt: doneDay ? `${doneDay.toISOString().slice(0, 10)}T12:00:00Z` : null,
        addedAt: added ? added.toISOString() : null,
        dueDate: dueDay(t.dueDateTime),
        important: t.importance === 'high',
        steps: (Array.isArray(t.checklistItems) ? t.checklistItems : []).filter((c) => c && typeof c.displayName === 'string').map((c) => ({
          title: c.displayName,
          completedAt: c.isChecked ? (graphTime(c.checkedDateTime) || doneDay || added || new Date()).toISOString() : null,
        })),
        repeating: !!t.recurrence,
      };
    });
    const repeating = tasks.length ? tasks.filter((t) => t.repeating).length / tasks.length : 0;
    let note = null;
    let suggest = tasks.length > 0;
    if (l.wellknownListName === 'flaggedEmails') { note = 'Flagged emails from Outlook.'; suggest = false; }
    else if (repeating >= 0.5) { note = 'Mostly repeating reminders. RookeryList has no reminders yet.'; suggest = false; }
    return { name: String(l.displayName || 'Imported list').slice(0, 100), note, suggest, tasks };
  });
}

// ---------- reading RookeryList's own export ----------

function readRookery(data) {
  if (!data || data.format !== EXPORT_FORMAT || !Array.isArray(data.lists)) return null;
  return data.lists.filter((l) => l && Array.isArray(l.items)).map((l) => ({
    name: String(l.name || 'Imported list').slice(0, 100),
    kind: l.kind === 'staples' ? 'staples' : 'normal',
    // Someone else's list: bringing it in makes a separate copy of your own, so you choose.
    note: l.ownedBy ? `${String(l.ownedBy).slice(0, 100)}'s list. Bringing it in makes a copy that's yours.` : null,
    suggest: !l.ownedBy && l.items.length > 0,
    tasks: l.items.filter((i) => i && typeof i.title === 'string').map((i) => ({
      title: i.title,
      notes: typeof i.notes === 'string' ? i.notes : '',
      completedAt: typeof i.completedAt === 'string' ? i.completedAt : null,
      addedAt: typeof i.addedAt === 'string' ? i.addedAt : null,
      dueDate: typeof i.dueDate === 'string' ? i.dueDate : null,
      important: i.important === true,
      steps: (Array.isArray(i.steps) ? i.steps : []).filter((s) => s && typeof s.title === 'string')
        .map((s) => ({ title: s.title, completedAt: typeof s.completedAt === 'string' ? s.completedAt : null })),
      repeating: false,
      photos: (Array.isArray(i.photos) ? i.photos : []).filter((f) => typeof f === 'string' && /^photos\/[\w.-]+\.jpg$/.test(f)),
    })),
  }));
}

// ---------- reading a CSV (ours, Outlook's tasks export, or any sheet with a Title column) ----------

/** RFC 4180: quoted cells may hold commas, quotes ("") and line breaks. Finds , ; or tab itself. */
function parseCsv(text) {
  text = text.replace(/^\uFEFF/, '');
  const head = text.slice(0, text.search(/\r?\n|$/));
  const sep = [',', ';', '\t'].map((c) => [c, head.replace(/"[^"]*"/g, '').split(c).length]).sort((a, b) => b[1] - a[1])[0][0];
  const rows = [];
  let row = [];
  let cell = '';
  let quoted = false;
  for (let i = 0; i < text.length; i++) {
    const c = text[i];
    if (quoted) {
      if (c === '"' && text[i + 1] === '"') { cell += '"'; i++; } else if (c === '"') quoted = false; else cell += c;
    } else if (c === '"') quoted = true;
    else if (c === sep) { row.push(cell); cell = ''; }
    else if (c === '\n' || c === '\r') {
      if (c === '\r' && text[i + 1] === '\n') i++;
      row.push(cell); rows.push(row); row = []; cell = '';
    } else cell += c;
  }
  if (cell !== '' || row.length) { row.push(cell); rows.push(row); }
  return rows.filter((r) => r.some((x) => x.trim() !== ''));
}

// Day/month order for dates like 3/4/2026, from this browser's settings (the file was most likely made
// on the same computer). Unambiguous ones (13/4/2026) are read either way.
const DAY_FIRST = new Intl.DateTimeFormat().formatToParts(new Date(2001, 10, 22)).findIndex((x) => x.type === 'day')
  < new Intl.DateTimeFormat().formatToParts(new Date(2001, 10, 22)).findIndex((x) => x.type === 'month');

/** "2026-03-04", "3/4/2026", "04.03.2026" (time after it ignored) → "2026-03-04", or null. */
function csvDate(v) {
  const s = String(v || '').trim();
  let m = /^(\d{4})-(\d{1,2})-(\d{1,2})/.exec(s);
  let y; let mo; let d;
  if (m) [, y, mo, d] = m.map(Number);
  else if ((m = /^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})\b/.exec(s))) {
    const [a, b] = [Number(m[1]), Number(m[2])];
    y = Number(m[3]);
    [d, mo] = a > 12 ? [a, b] : b > 12 ? [b, a] : DAY_FIRST ? [a, b] : [b, a];
  } else return null;
  const out = `${y}-${String(mo).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
  const t = new Date(`${out}T12:00:00Z`);
  return !Number.isNaN(t.getTime()) && t.toISOString().slice(0, 10) === out ? out : null;
}

const yes = (v) => /^(yes|y|true|1|x|✓|done|complete|completed|high)$/i.test(String(v || '').trim());
// Our CSV writes ' before cells starting with = + - @ so spreadsheets don't run them: take it off again.
const unguard = (v) => String(v ?? '').replace(/^'(?=[=+\-@\t\r])/, '');

function readCsv(text, fileName) {
  const rows = parseCsv(text);
  if (rows.length < 2) return null;
  const head = rows[0].map((x) => x.trim().toLowerCase());
  const col = (...names) => head.findIndex((x) => names.includes(x));
  const c = {
    title: col('title', 'subject', 'task', 'name', 'item'),
    list: col('list', 'list name', 'folder'),
    whose: col('whose list'),
    done: col('done', 'complete', 'completed?'),
    status: col('status'),
    completed: col('completed', 'date completed', 'completed date', 'completed on'),
    due: col('due', 'due date', 'due on'),
    important: col('important', 'starred'),
    priority: col('priority', 'importance'),
    notes: col('notes', 'note', 'body', 'description', 'details'),
    steps: col('steps', 'subtasks'),
    added: col('added', 'created', 'date created', 'created on'),
  };
  if (c.title < 0) return null;
  const today = new Date().toISOString().slice(0, 10);
  const fallback = String(fileName || 'Imported list').replace(/\.csv$/i, '').slice(0, 100) || 'Imported list';
  const lists = new Map();
  for (const r of rows.slice(1)) {
    const get = (k) => (c[k] >= 0 ? unguard(r[c[k]]).trim() : '');
    const title = get('title');
    if (!title) continue;
    const name = (get('list') || fallback).slice(0, 100);
    const whose = get('whose');
    const key = `${name}\u0000${whose}`;
    if (!lists.has(key)) lists.set(key, { name, whose: whose && whose.toLowerCase() !== 'mine' ? whose : null, tasks: [] });
    const completedDay = csvDate(get('completed'));
    const done = c.done >= 0 ? yes(get('done')) : c.status >= 0 ? /^complete/i.test(get('status')) : !!completedDay;
    const day = done ? (completedDay || today) : null;
    lists.get(key).tasks.push({
      title,
      notes: get('notes').replace(/\r\n/g, '\n'),
      completedAt: day ? `${day}T12:00:00Z` : null,
      addedAt: csvDate(get('added')) ? `${csvDate(get('added'))}T12:00:00Z` : null,
      dueDate: csvDate(get('due')),
      important: c.important >= 0 ? yes(get('important')) : c.priority >= 0 ? /^high$/i.test(get('priority')) : false,
      // Ours: one step per line, "[x] Done step" / "[ ] Open step".
      steps: get('steps').split(/\r?\n/).map((x) => /^\[( |x|X)\]\s*(.+)$/.exec(x.trim()))
        .filter(Boolean).map((m) => ({ title: m[2], completedAt: m[1] === ' ' ? null : (day ? `${day}T12:00:00Z` : null) })),
      repeating: false,
      photos: [],
    });
  }
  return [...lists.values()].map((l) => ({
    name: l.name,
    note: l.whose ? `${l.whose.slice(0, 100)}'s list. Bringing it in makes a copy that's yours.` : null,
    suggest: !l.whose,
    tasks: l.tasks,
  }));
}

/** → { lists, photoFile: (path) => Uint8Array getter | undefined, photosElsewhere } or null. */
async function readFile(f) {
  if (/\.zip$/i.test(f.name) || f.type.includes('zip')) {
    const files = await unzip(f);
    const json = files && [...files.keys()].find((n) => n.split('/').pop() === 'rookerylist.json');
    if (!json) return null;
    const base = json.slice(0, -'rookerylist.json'.length);
    const lists = readRookery(JSON.parse(new TextDecoder().decode(await files.get(json)())));
    return lists ? { lists, photoFile: (path) => files.get(base + path) } : null;
  }
  const text = await f.text();
  // A backup sent from a phone may arrive as .txt (some phones can't share .json): the contents decide.
  if (/\.csv$/i.test(f.name) || f.type === 'text/csv' || (/\.txt$/i.test(f.name) && !/^\s*[[{]/.test(text))) {
    const lists = readCsv(text, f.name.replace(/\.txt$/i, ''));
    return lists ? { lists, photoFile: () => undefined } : null;
  }
  const data = JSON.parse(text);
  const lists = readRookery(data) || readMicrosoft(data);
  return lists ? { lists, photoFile: () => undefined, photosElsewhere: data.photosIncluded === true } : null;
}

// ---------- combining repeats (the agreed rule; the server applies it again) ----------

function collapse(tasks) {
  const groups = new Map();
  for (const t of tasks) {
    const key = fold(t.title);
    if (!key) continue;
    if (!groups.has(key)) groups.set(key, []);
    groups.get(key).push(t);
  }
  return [...groups.values()].map((copies) => {
    copies.sort((a, b) => (a.addedAt || '').localeCompare(b.addedAt || ''));
    const open = copies.filter((c) => !c.completedAt);
    const base = open.length ? open[open.length - 1] : copies[copies.length - 1];
    const notes = [];
    for (const c of copies) if (c.notes && !notes.includes(c.notes)) notes.push(c.notes);
    const steps = new Map();
    for (const c of copies) for (const s of c.steps) steps.set(fold(s.title), s); // newest state wins
    const photos = [...new Set(copies.flatMap((c) => c.photos || []))];
    return {
      title: base.title,
      notes: notes.join('\n\n').slice(0, 10000),
      completedAt: open.length ? null : copies.map((c) => c.completedAt).sort().pop(),
      addedAt: base.addedAt,
      dueDate: base.dueDate,
      important: base.important,
      steps: [...steps.values()].slice(0, 100),
      photos,
    };
  });
}

function batches(items) {
  const out = [];
  let cur = [];
  let size = 0;
  for (const it of items) {
    const n = JSON.stringify(it).length + 1;
    if (cur.length && (size + n > MAX_BATCH_BYTES || cur.length >= MAX_BATCH_ITEMS)) { out.push(cur); cur = []; size = 0; }
    cur.push(it);
    size += n;
  }
  if (cur.length) out.push(cur);
  return out;
}

const photoCount = (items) => items.reduce((n, i) => n + (i.photos?.length || 0), 0);

// ---------- the screen ----------

export async function importView(main) {
  const file = h('input', { id: 'ifile', type: 'file', accept: '.json,.zip,.csv,.txt,application/json,application/zip,text/csv,text/plain' });
  const area = h('div', { class: 'stack' });
  mount(main,
    h('a', { href: '#/settings/file', class: 'back' }, '‹ Your lists in a file'),
    h('h1', {}, 'Bring in your lists'),
    h('section', { class: 'card stack' },
      h('p', {}, 'Bring lists in from a RookeryList download (JSON, CSV or full backup .zip), a spreadsheet saved as CSV with a Title column, or a Microsoft To Do export.'),
      h('p', { class: 'muted' }, '🔒 RookeryList never connects to your Microsoft account. It only reads the file you choose, and it can\'t change or delete anything at Microsoft.'),
      h('div', {}, h('label', { for: 'ifile' }, 'Choose the file'), file),
      h('p', { class: 'muted' }, 'Easiest on a computer. Don\'t have a file? Microsoft has promised a way to export your lists before To Do closes on 30 June 2027; RookeryList will read it once it exists.')),
    area);

  file.addEventListener('change', async () => {
    const f = file.files?.[0];
    if (!f) return;
    mount(area, h('p', { class: 'muted center' }, 'Reading the file…'));
    let read;
    try { read = await readFile(f); } catch { read = null; }
    if (!read) return mount(area, h('p', { class: 'error' }, 'That file isn\'t one RookeryList can read. Choose a RookeryList download (not the Markdown one), a CSV with a Title column, or the export.json from your To Do export.'));
    let mine;
    let staplesMine;
    try {
      const own = (await api('GET', '/api/lists')).lists.filter((l) => l.isOwner);
      mine = own.filter((l) => l.kind === 'normal');
      staplesMine = own.filter((l) => l.kind === 'staples');
    } catch (e) { return mount(area, h('p', { class: 'error' }, e.message)); }
    preview(area, read, mine, staplesMine);
  });
}

function preview(area, { lists, photoFile, photosElsewhere }, mine, staplesMine) {
  const rows = lists.map((l, i) => {
    const items = collapse(l.tasks);
    const open = items.filter((x) => !x.completedAt).length;
    // A 📌 staples list comes back as a new staples list: imports never go onto an existing one. If you
    // already have one with that name (e.g. bringing the same backup in twice), it starts unticked.
    const staples = l.kind === 'staples';
    const twin = staples && staplesMine.find((m) => fold(m.name) === fold(l.name));
    const note = twin ? `You already have a 📌 staples list called "${twin.name}", so this starts unticked. Ticking it makes a second one.` : l.note;
    const box = h('input', { type: 'checkbox', class: 'pick', id: `il${i}`, checked: l.suggest && !twin && items.length > 0, disabled: !items.length });
    const same = staples ? null : mine.find((m) => m.name === l.name) || mine.find((m) => fold(m.name) === fold(l.name));
    const target = h('select', { 'aria-label': `Where to put ${l.name}` },
      h('option', { value: 'new', selected: !same }, `New ${staples ? '📌 staples ' : ''}list "${l.name}"`),
      staples ? null : mine.map((m) => h('option', { value: m.id, selected: m === same }, `Add to my "${m.name}"`)));
    const warn = h('p', { class: 'muted' });
    const check = () => {
      const t = mine.find((m) => String(m.id) === target.value);
      const days = t?.autoClearDays;
      const old = days ? items.filter((x) => x.completedAt && Date.parse(x.completedAt) < Date.now() - days * 864e5).length : 0;
      warn.textContent = old ? `⚠ "${t.name}" deletes completed items after ${days} days, so ${count(old, 'completed item')} from this file would go to its trash tonight. Choose a new list to keep them.` : '';
      warn.hidden = !old;
    };
    target.addEventListener('change', check);
    check();
    const row = h('li', { class: 'stack import-row' },
      h('div', { class: 'row nowrap' }, box, h('label', { for: `il${i}`, class: 'plain' }, h('strong', {}, l.name))),
      h('div', { class: 'muted' }, items.length
        ? `${count(l.tasks.length, 'task')} → ${count(items.length, 'item')} (${open.toLocaleString()} still to do)${photoCount(items) ? ` · 📷 ${count(photoCount(items), 'photo')}` : ''}`
        : 'Empty'),
      note ? h('div', { class: 'muted' }, note) : null,
      items.length ? target : null, warn);
    return { l, items, box, target, row };
  });

  const go = h('button', { class: 'big' }, 'Bring in the ticked lists');
  const status = h('div', { class: 'stack', role: 'status', 'aria-live': 'polite' });
  go.addEventListener('click', async () => {
    const chosen = rows.filter((r) => r.box.checked);
    if (!chosen.length) return toast('Tick at least one list.');
    go.disabled = true;
    rows.forEach((r) => { r.box.disabled = true; r.target.disabled = true; });
    mount(status);
    for (const [n, r] of chosen.entries()) {
      const line = h('p', {}, `${n + 1} of ${chosen.length}: ${r.l.name}…`);
      status.append(line);
      try {
        let listId = Number(r.target.value);
        if (r.target.value === 'new') listId = (await api('POST', '/api/lists', { name: r.l.name })).list.id;
        const makeStaples = r.l.kind === 'staples' && r.target.value === 'new';
        let added = 0;
        let combined = 0;
        const uploads = []; // [item id, photo path in the .zip]
        const parts = batches(r.items.map(({ photos, ...it }) => it));
        let at = 0;
        for (const [k, part] of parts.entries()) {
          if (parts.length > 1) line.textContent = `${n + 1} of ${chosen.length}: ${r.l.name}… ${Math.round((k / parts.length) * 100)}%`;
          const res = await api('POST', `/api/lists/${listId}/import`, { items: part });
          added += res.added;
          combined += res.combined;
          res.ids.forEach((id, j) => { if (id) for (const p of r.items[at + j].photos || []) uploads.push([id, p]); });
          at += part.length;
        }
        // Photos from a full backup, one at a time. A photo the item already has is skipped by the server.
        const ph = { added: 0, had: 0, full: 0, missed: 0 };
        for (const [k, [id, path]] of uploads.entries()) {
          line.textContent = `${n + 1} of ${chosen.length}: ${r.l.name}… photo ${k + 1} of ${uploads.length}`;
          try {
            const get = photoFile(path);
            if (!get) throw new Error('missing');
            const res = await apiUpload(`/api/lists/${listId}/items/${id}/import-photo`, new Blob([await get()], { type: 'image/jpeg' }));
            ph[res.duplicate ? 'had' : 'added']++;
          } catch (e) {
            if (e.code === 'offline' || e.status === 429) throw e;
            ph[e.code === 'too_many_photos' ? 'full' : 'missed']++;
          }
        }
        if (makeStaples) await api('PATCH', `/api/lists/${listId}`, { kind: 'staples' });
        const photoText = [
          ph.added ? `${count(ph.added, 'photo')} added` : null,
          ph.had ? `${ph.had.toLocaleString()} already there` : null,
          ph.full ? `${ph.full.toLocaleString()} left out (an item holds 4 at most)` : null,
          ph.missed ? `${ph.missed.toLocaleString()} couldn't be read from the file` : null,
        ].filter(Boolean).join(', ');
        mount(line, '✓ ', h('a', { href: `#/list/${listId}` }, r.l.name), `: ${count(added, 'new item')}${combined ? `, ${combined.toLocaleString()} combined with what was already there` : ''}${photoText ? `; 📷 ${photoText}` : ''}.`);
      } catch (e) {
        line.className = 'error';
        line.textContent = `✗ ${r.l.name}: ${e.message}`;
      }
    }
    status.append(h('p', { class: 'muted' }, 'Done. Bringing the same file in again is safe: nothing is doubled.'),
      h('a', { class: 'btn', href: '#/' }, 'See your lists'));
  });

  mount(area,
    h('section', { class: 'card stack' },
      h('h2', {}, 'What would come in'),
      h('p', { class: 'muted' }, 'Repeats are combined into one item per name, the way To Do never did. Checked-off things come in as completed, so search can still tell you when you last bought something.'),
      photosElsewhere ? h('p', { class: 'muted' }, '📷 This file has no photos. To bring photos back too, choose the full backup .zip instead.') : null,
      h('ul', { class: 'list import-list' }, rows.map((r) => r.row)),
      go, status));
}
