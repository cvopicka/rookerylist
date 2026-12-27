// "How to use RookeryList" (v0.6.7): docs/USER_GUIDE.md shown inside the app, so there is one guide to
// keep up to date. The server leaves out the parts for administrators unless you are one. Only the bits
// of Markdown the guide uses are understood (headings, paragraphs, lists, quotes, a table, **bold**,
// *italic*, `code`); everything becomes text nodes through h(), never HTML, so nothing in the file can run.
import { api } from './api.js';
import { h, mount } from './dom.js';

/** **bold**, *italic* and `code` inside one line of text. */
function inline(text) {
  const out = [];
  const re = /\*\*(.+?)\*\*|\*(\S(?:.*?\S)?)\*|`([^`]+)`/g;
  let last = 0;
  for (const m of text.matchAll(re)) {
    if (m.index > last) out.push(text.slice(last, m.index));
    if (m[1] !== undefined) out.push(h('strong', {}, inline(m[1])));
    else if (m[2] !== undefined) out.push(h('em', {}, inline(m[2])));
    else out.push(h('code', {}, m[3]));
    last = m.index + m[0].length;
  }
  if (last < text.length) out.push(text.slice(last));
  return out;
}

const cells = (line) => line.trim().replace(/^\||\|$/g, '').split('|').map((c) => c.trim());

/**
 * The guide as page nodes, plus its sections (## headings) for the contents list.
 * @returns {{ nodes: Node[], sections: { title: string, el: HTMLElement }[] }}
 */
export function renderGuide(text) {
  const lines = text.replace(/\r\n?/g, '\n').split('\n');
  const nodes = [];
  const sections = [];
  let i = 0;
  const isBlockStart = (l) => /^(#{1,3} |> |- |\d+\. |\||---\s*$|<!--)/.test(l);
  while (i < lines.length) {
    const line = lines[i];
    if (line.trim() === '' || /^<!--.*-->\s*$/.test(line.trim())) { i++; continue; }
    let m;
    if ((m = /^(#{1,3}) (.*)$/.exec(line))) {
      const el = h(`h${m[1].length + 1}`, {}, inline(m[2]));   // # is the page title: shown as h2
      if (m[1] === '##') sections.push({ title: m[2].replace(/\*/g, ''), el });
      if (m[1] !== '#') nodes.push(el);
      i++;
    } else if (/^---\s*$/.test(line)) {
      nodes.push(h('hr'));
      i++;
    } else if (line.startsWith('> ')) {
      const quote = [];
      while (i < lines.length && lines[i].startsWith('>')) quote.push(lines[i++].replace(/^>\s?/, ''));
      nodes.push(h('blockquote', {}, h('p', {}, inline(quote.join(' ')))));
    } else if (/^(- |\d+\. )/.test(line)) {
      const ordered = /^\d+\. /.test(line);
      const items = [];
      while (i < lines.length && (/^(- |\d+\. )/.test(lines[i]) || (/^ {2,}\S/.test(lines[i]) && items.length))) {
        if (/^ {2,}\S/.test(lines[i])) items[items.length - 1] += ` ${lines[i].trim()}`;
        else items.push(lines[i].replace(/^(- |\d+\. )/, ''));
        i++;
      }
      nodes.push(h(ordered ? 'ol' : 'ul', {}, items.map((t) => h('li', {}, inline(t)))));
    } else if (line.startsWith('|')) {
      const rows = [];
      while (i < lines.length && lines[i].startsWith('|')) rows.push(lines[i++]);
      const [head, , ...body] = rows;
      nodes.push(h('div', { class: 'guide-table' }, h('table', {},
        h('thead', {}, h('tr', {}, cells(head).map((c) => h('th', {}, inline(c))))),
        h('tbody', {}, body.map((r) => h('tr', {}, cells(r).map((c) => h('td', {}, inline(c)))))))));
    } else {
      const para = [];
      while (i < lines.length && lines[i].trim() !== '' && (para.length === 0 || !isBlockStart(lines[i]))) para.push(lines[i++].trim());
      nodes.push(h('p', {}, inline(para.join(' '))));
    }
  }
  return { nodes, sections };
}

/** #/help, or #/help/N to open at section N. Works offline once it has been opened online. */
export async function guideView(main, section) {
  mount(main, h('p', { class: 'muted center' }, 'Loading…'));
  let text;
  try {
    ({ text } = await api('GET', '/api/guide'));
  } catch (e) {
    mount(main, h('a', { href: '#/settings/about', class: 'back' }, '‹ About & help'),
      h('p', { class: 'error' }, e.status ? e.message : 'The guide needs a connection the first time you open it.'));
    return;
  }
  const { nodes, sections } = renderGuide(text || '');
  const contents = h('nav', { class: 'card guide-contents', 'aria-label': 'Contents' },
    h('h2', {}, 'Contents'),
    h('ul', {}, sections.map((s, n) => h('li', {}, h('a', { href: `#/help/${n + 1}` }, s.title)))));
  mount(main,
    h('a', { href: '#/settings/about', class: 'back' }, '‹ About & help'),
    h('h1', {}, '📖 How to use RookeryList'),
    sections.length > 2 ? contents : null,
    h('article', { class: 'card guide' }, nodes));
  const target = sections[Number(section) - 1];
  if (target) target.el.scrollIntoView({ block: 'start' });
}
