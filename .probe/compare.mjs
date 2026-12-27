import { createServer } from 'node:http';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { gzipSync } from 'node:zlib';
import postcss from 'postcss';
import { chromium } from 'playwright';

// The log is public and the content is not: an error's message can quote a page, so print its name only
process.on('uncaughtException', (e) => { console.log(`stopped: ${e.name}`); process.exit(1); });

const BUILDS = { before: '.probe/before', after: '.probe/after' };
const manifest = Object.fromEntries(Object.entries(BUILDS).map(([k, d]) => [k, JSON.parse(fs.readFileSync(`${d}/manifest.json`, 'utf8'))]));
const APP = 'resources/scss/bootstrap/uams_2020/app.scss';
let failed = false;
const check = (ok, text) => { console.log(`${ok ? 'PASS' : 'FAIL'}  ${text}`); if (!ok) failed = true; };
const size = (b, f) => { const c = fs.readFileSync(`${BUILDS[b]}/${f}`); return [c.length, gzipSync(c, { level: 9 }).length]; };

// ---- 1. Sizes
function graph(b, key, seen = new Set()) {
  if (seen.has(key)) return seen;
  seen.add(key);
  (manifest[b][key].imports ?? []).forEach((k) => graph(b, k, seen));
  return seen;
}
console.log('\n== Sizes (raw / gzip)');
for (const b of Object.keys(BUILDS)) {
  const files = [...graph(b, 'resources/js/site.js')].map((k) => manifest[b][k].file);
  const sum = files.map((f) => size(b, f)).reduce((a, s) => [a[0] + s[0], a[1] + s[1]], [0, 0]);
  console.log(`${b}: app.css ${size(b, manifest[b][APP].file).join(' / ')}; site.js with static imports ${sum.join(' / ')} in ${files.length} files`);
  files.forEach((f) => console.log(`    ${path.basename(f)} ${size(b, f).join(' / ')}`));
  check(files.some((f) => /mathjs/.test(f)) === (b === 'before'), `${b}: mathjs ${b === 'before' ? 'is' : 'is not'} a static import of site.js`);
  const total = fs.readdirSync(`${BUILDS[b]}/assets`).map((f) => fs.statSync(`${BUILDS[b]}/assets/${f}`).size).reduce((x, y) => x + y, 0);
  console.log(`    whole build ${total}`);
}

// ---- 2. Rules: every selector and declaration of the one stylesheet against the other
const css = Object.fromEntries(Object.keys(BUILDS).map((b) => [b, fs.readFileSync(`${BUILDS[b]}/${manifest[b][APP].file}`, 'utf8')]));
function rows(text) {
  const out = new Map();
  let longest = 0;
  postcss.parse(text).walkRules((rule) => {
    let at = '';
    for (let p = rule.parent; p && p.type === 'atrule'; p = p.parent) at = `@${p.name} ${p.params} ${at}`;
    longest = Math.max(longest, rule.selectors.length);
    const decls = rule.nodes.filter((n) => n.type === 'decl').map((d) => `${d.prop}:${d.value}${d.important ? '!' : ''}`);
    for (const s of rule.selectors) {
      const key = `${at}|${s.replace(/\[class~="?btn"?\]/g, '.btn')}`;
      out.set(key, [...(out.get(key) ?? []), ...decls]);
    }
  });
  return { out, longest };
}
const A = rows(css.before), B = rows(css.after);
const haystack = [];
const walk = (d) => { if (!fs.existsSync(d)) return; for (const e of fs.readdirSync(d, { withFileTypes: true })) {
  if (e.name === 'node_modules' || e.name === '.git') continue;
  const p = path.join(d, e.name);
  if (e.isDirectory()) walk(p); else if (/\.(html|php|js|vue|md|yaml|yml|json)$/.test(e.name)) haystack.push(fs.readFileSync(p, 'utf8')); } };
['resources/views', 'resources/js', 'resources/forms', 'app', 'content', 'config'].forEach(walk);
fs.readdirSync('vendor/uams-web').forEach((p) => ['resources', 'src'].forEach((d) => walk(`vendor/uams-web/${p}/${d}`)));
const words = new Set(haystack.join('\n').match(/[A-Za-z_][\w-]*/g));
const used = (key) => [...key.split('|')[1].replace(/:not\([^)]*\)/g, '').matchAll(/[.#]((?:\\.|[\w-])+)/g)].every(([, n]) => words.has(n.replace(/\\/g, '')));
const gone = [...A.out.keys()].filter((k) => !B.out.has(k));
const added = [...B.out.keys()].filter((k) => !A.out.has(k));
const changed = [...A.out.keys()].filter((k) => B.out.has(k) && JSON.stringify([...new Set(A.out.get(k))].sort()) !== JSON.stringify([...new Set(B.out.get(k))].sort()));
console.log(`\n== Rules: ${A.out.size} selectors before, ${B.out.size} after; ${gone.length} gone, ${added.length} new, ${changed.length} with other declarations; longest list ${A.longest} -> ${B.longest}`);
const family = (l) => { const m = new Map(); l.forEach((k) => { const f = k.split('|')[1].replace(/\.bg-[a-z]+/g, '.bg-X').replace(/:(hover|focus|active|disabled)|:not\(:disabled\)|:not\(\.disabled\)|\.(focus|disabled|active)\b/g, ''); m.set(f, (m.get(f) ?? 0) + 1); }); return [...m].sort((a, b) => b[1] - a[1]); };
const goneUsed = gone.filter(used);
console.log(`words in templates, scripts and content: ${words.size}; gone selectors whose every class and id is in use: ${goneUsed.length}`);
family(goneUsed).slice(0, 45).forEach(([f, n]) => console.log(`   gone x${n}  ${f}`));
family(added).slice(0, 12).forEach(([f, n]) => console.log(`   new x${n}  ${f}`));
changed.slice(0, 12).forEach((k) => console.log(`   changed ${k}\n      - ${A.out.get(k).join('; ').slice(0, 300)}\n      + ${B.out.get(k).join('; ').slice(0, 300)}`));
check(gone.every((k) => /\.more /.test(k.split('|')[1])), 'every selector that is gone stands inside a "more" area');

// ---- A server: /build/* answers from the build named in the cookie-less query of the page
let current = 'before';
let extraCss = '';
const pages = new Map();
const types = { '.js': 'text/javascript', '.css': 'text/css', '.html': 'text/html', '.svg': 'image/svg+xml', '.woff2': 'font/woff2' };
const server = createServer((req, res) => {
  const url = decodeURIComponent(new URL(req.url, 'http://x').pathname);
  if (pages.has(url)) { res.writeHead(200, { 'content-type': 'text/html; charset=utf-8' }); return res.end(pages.get(url)()); }
  const file = url.startsWith('/build/') ? path.join(BUILDS[current], url.slice(7)) : path.join('public', url);
  if (!fs.existsSync(file) || !fs.statSync(file).isFile()) { res.writeHead(404); return res.end(); }
  res.writeHead(200, { 'content-type': types[path.extname(file)] ?? 'application/octet-stream', 'cache-control': 'no-store' });
  res.end(fs.readFileSync(file));
}).listen(8765);
const tag = (key) => { const f = `/build/${manifest[current][key].file}`; return f.endsWith('.css') ? `<link rel="stylesheet" href="${f}">` : `<script type="module" src="${f}"></script>`; };
const head = (js) => [APP, 'resources/scss/bootstrap/uams_2020/wp-blocks.scss'].map(tag).join('') + extraCss
  + (js ? '<script defer src="/vendor/statamic/frontend/js/helpers.js"></script><script defer src="/vendor/aether-alpine-csp-forms/frontend/alpine-csp.js"></script>' + tag('resources/js/site.js') : '');
const doc = (body, js = false, cls = 'page-template-default') => `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">${head(js)}</head><body class="${cls}">${body}</body></html>`;
const STILL = '<style>*,*::before,*::after{transition:none!important;animation:none!important}</style>';

const browser = await chromium.launch();
async function open(url, opts = {}) {
  const page = await browser.newPage({ viewport: { width: opts.width ?? 1280, height: 900 }, colorScheme: opts.scheme ?? 'light', reducedMotion: 'reduce' });
  page.requests = []; page.errors = [];
  page.on('request', (r) => page.requests.push(r.url()));
  page.on('pageerror', (e) => page.errors.push(e.message));
  await page.route((u) => u.hostname !== '127.0.0.1' && u.protocol !== 'data:', (r) => r.abort());
  await page.goto(`http://127.0.0.1:8765${url}`, { waitUntil: 'load' });
  await page.waitForLoadState('networkidle');
  return page;
}
const both = async (fn) => { const r = {}; for (const b of ['before', 'after']) { current = b; r[b] = await fn(b); } return r; };
const hash = (b) => createHash('sha256').update(b).digest('hex');
fs.mkdirSync('probe-shots', { recursive: true });

// ---- 3. Every button, in every kind of section, in every state
const BG = ['auto', 'white', 'gray', 'black', 'red', 'blue', 'green', 'teal', 'eggplant', 'orange'];
const BUTTONS = ['<a class="btn" href="#">a</a>', '<button type="button" class="btn">b</button>', '<a class="btn active" href="#">c</a>', '<a class="btn focus" href="#">d</a>', '<a class="btn disabled" href="#">e</a>', '<button type="button" class="btn" disabled>f</button>', '<input type="submit" class="btn" value="g">',
  ...['primary', 'white', 'outline-primary', 'outline-white', 'link'].map((c) => `<a class="btn btn-${c}" href="#">${c}</a>`), '<a class="btn btn-lg" href="#">lg</a>', '<a href="#">link</a>'].join(' ');
const inner = `<div class="col-12 more"><p class="lead">More</p><div class="cta-container">${BUTTONS}</div></div><div class="btn-container"><div class="inner-container">${BUTTONS}</div></div><div class="card"><div class="card-body">${BUTTONS}</div></div>`;
const sections = BG.flatMap((c) => ['', ' bg-image'].flatMap((i) => [
  `<section class="uams-module bg-${c}${i}"><div class="container-fluid"><h2 class="module-title"><span class="title">${c}</span></h2>${inner}</div></section>`,
  `<section class="uams-module bg-gray"><div class="item bg-${c}${i}">${inner}</div></section>`,
  `<section class="uams-module bg-blue"><div class="item bg-${c}${i}">${inner}</div></section>`,
  `<aside class="sidebar"><div class="widget bg-${c}${i}">${inner}</div></aside>`])).join('\n');
pages.set('/buttons', () => doc(`<main id="main-content"><div class="entry-content">${sections}</div></main>${STILL}`));
const STATES = [[], ['hover'], ['focus', 'focus-visible'], ['active'], ['hover', 'focus'], ['hover', 'active', 'focus'], ['visited']];
async function styles() {
  const page = await open('/buttons');
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('DOM.enable'); await cdp.send('CSS.enable');
  const { root } = await cdp.send('DOM.getDocument');
  const { nodeIds } = await cdp.send('DOM.querySelectorAll', { nodeId: root.nodeId, selector: 'a,button,input' });
  const out = [];
  for (const state of STATES) {
    for (const nodeId of nodeIds) await cdp.send('CSS.forcePseudoState', { nodeId, forcedPseudoClasses: state });
    out.push(...await page.evaluate((s) => [...document.querySelectorAll('a,button,input')].map((el) => {
      const c = getComputedStyle(el), v = {};
      let h1 = 0xdeadbeef, h2 = 0x41c6ce57;
      for (const p of c) for (const ch of `${p}:${c.getPropertyValue(p)};`) { const n = ch.codePointAt(0); h1 = Math.imul(h1 ^ n, 2654435761); h2 = Math.imul(h2 ^ n, 1597334677); }
      v.everything = `${c.length} ${h1 >>> 0} ${h2 >>> 0}`;
      for (const p of ['color', 'background-color', 'background-image', 'border-top-color', 'border-top-width', 'box-shadow', 'outline', 'opacity', 'padding', 'margin', 'font-size', 'font-weight', 'text-decoration-line', 'display', 'cursor']) v[p] = c.getPropertyValue(p);
      const box = el.closest('section,aside');
      return { id: `${s} ${box.className} ${el.closest('.item')?.className ?? ''} ${el.closest('.widget')?.className ?? ''} ${el.closest('.more') ? 'more' : ''} <${el.outerHTML}>`, v };
    }), state.join('+') || 'rest'));
  }
  await page.close();
  return out;
}
const differences = (x, y) => x.map((a, i) => [a.id, Object.keys(a.v).filter((p) => a.v[p] !== y[i].v[p]).map((p) => `${p}: ${a.v[p]} -> ${y[i].v[p]}`)]).filter(([, d]) => d.length);
const S = await both(styles);
const diff = differences(S.before, S.after);
console.log(`\n== Buttons: ${S.before.length} button states compared, every computed property`);
diff.slice(0, 15).forEach(([id, d]) => console.log(`   ${id}\n      ${d.slice(0, 5).join('; ')}`));
check(S.before.length > 5000 && diff.length === 0, `no button looks different (${diff.length} differ)`);
const distinct = new Set(S.after.map((s) => `${s.v.color}|${s.v['background-color']}|${s.v['border-top-color']}|${s.v['box-shadow']}`));
console.log(`   ${distinct.size} distinct looks among them, so the states and sections were really applied`);
extraCss = '<style>.uams-module.bg-red .more .btn:not([class*="btn-"]):hover{color:#010203!important}</style>';
current = 'after';
const control = differences(S.before, await styles());
extraCss = '';
check(control.length > 0, `control: one changed hover color is noticed (${control.length} differ)`);

// ---- 4. Calculators: the site's own entries, and a form with a condition
const own = fs.readdirSync('.probe/pages');
own.filter((f) => f.startsWith('calculators-')).forEach((f) => pages.set(`/${f}`, () => doc(`<main id="main-content"><div class="entry-content">${fs.readFileSync(`.probe/pages/${f}`, 'utf8')}</div></main>`, true)));
pages.set('/sum', () => doc(`<main id="main-content"><div class="entry-content"><div x-data="calculator(['a','b','out'])" data-calculator-context><div class="calculator">
  <label>A <input class="form-control" name="a" x-model="a"></label><label>B <input class="form-control" name="b" x-model="b"></label>
  <template x-if="true"><label>Sum <input class="form-control" name="out" x-model="out" readonly data-calculation-type="math" data-calculation-syntax="bare" data-calculation-formula="a + b" data-calculation-decimals="1" data-calculation-primary></label></template>
  <button type="button" class="btn btn-primary" data-calculator-reset="local">Reset</button></div></div></div></main>`, true));
pages.set('/plain', () => doc('<main id="main-content"><form x-data="{}"><input name="a"></form></main>', true));
async function drive(url) {
  const page = await open(url);
  const read = () => page.evaluate(() => [...document.querySelectorAll('input')].map((i) => `${i.name}=${i.value}`).join('&'));
  const trace = [await read()];
  const inputs = page.locator('input:visible:not([readonly]):not([type=radio]):not([type=checkbox]):not([type=range]):not([type=date]):not([type=hidden])');
  for (let i = 0; i < await inputs.count(); i++) { await inputs.nth(i).fill(String(3 + (i * 7) % 11)); await page.waitForTimeout(40); trace.push(await read()); }
  const reset = page.locator('[data-calculator-reset="local"]');
  if (await reset.count()) { await reset.first().click(); await page.waitForTimeout(60); trace.push(await read()); }
  const reach = { math: page.requests.some((u) => /mathjs/.test(u)), errors: page.errors, js: page.requests.filter((u) => /\/build\/.*\.js$/.test(u)).length };
  await page.close();
  return { trace, ...reach };
}
console.log('\n== Calculators');
for (const url of [...pages.keys()].filter((u) => u.startsWith('/calculators-')).concat('/sum')) {
  const r = await both(() => drive(url));
  const filled = new Set(r.before.trace).size;
  check(JSON.stringify(r.before.trace) === JSON.stringify(r.after.trace) && filled > 2 && r.after.math && !r.after.errors.length, `${url}: ${r.before.trace.length} steps give the same values, ${filled} distinct; errors before ${r.before.errors.length}, after ${r.after.errors.length}`);
  if (JSON.stringify(r.before.trace) !== JSON.stringify(r.after.trace)) r.before.trace.forEach((t, i) => { if (t !== r.after.trace[i]) console.log(`   step ${i} differs`); });
  if (url === '/sum') console.log(`   ${r.after.trace.join('  |  ')}`);
}
const plain = await both(() => drive('/plain'));
check(plain.before.math && !plain.after.math && !plain.after.errors.length, `a page without a calculator requests mathjs before: ${plain.before.math}, after: ${plain.after.math}; scripts ${plain.before.js} -> ${plain.after.js}`);

// ---- 5. Pictures, compared as files; the made-up pages are kept
pages.set('/hero', () => doc(`<main id="main-content">${fs.readFileSync('.probe/pages/hero.html', 'utf8')}</main>${STILL}`));
pages.set('/looks', () => doc(`<main id="main-content"><div class="entry-content">${BG.map((c) => `<section class="uams-module bg-${c}"><div class="container-fluid">${inner}</div></section>`).join('')}</div></main>${STILL}`));
own.filter((f) => f.startsWith('page-')).forEach((f) => pages.set(`/${f}`, () => fs.readFileSync(`.probe/pages/${f}`, 'utf8').replace('</head>', `${head(true)}${STILL}</head>`)));
console.log('\n== Pictures');
for (const url of ['/looks', '/hero', '/sum', ...[...pages.keys()].filter((u) => u.startsWith('/page-'))]) for (const scheme of ['light', 'dark']) for (const width of [1280, 390]) {
  const r = await both(async (b) => {
    const page = await open(url, { scheme, width });
    const shot = await page.screenshot({ fullPage: true, animations: 'disabled' });
    if (!url.startsWith('/page-')) fs.writeFileSync(`probe-shots/${url.slice(1)}-${scheme}-${width}-${b}.png`, shot);
    const h = page.locator('header').first();
    const header = await h.count() ? hash(await h.screenshot({ animations: 'disabled' }).catch(() => Buffer.from('hidden'))) : '-';
    await page.close();
    return { shot: hash(shot), bytes: shot.length, header };
  });
  check(r.before.shot === r.after.shot && r.before.header === r.after.header, `${url} ${scheme} ${width}px: same picture (${r.after.bytes} bytes)`);
}
await browser.close(); server.close();
console.log(failed ? '\nSOMETHING FAILED' : '\nALL PASSED');
process.exit(failed ? 1 : 0);
