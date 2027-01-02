// The hidden tests: what a visitor gets, not what "mortise check" says. Usage: node verify.mjs <project> <task>
import { spawn, execFileSync } from 'node:child_process';
import { createServer } from 'node:net';
import { existsSync, readFileSync, writeFileSync, mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const [project, task] = process.argv.slice(2);
const framework = join(dirname(fileURLToPath(import.meta.url)), '../..');
// A free port, so that the tests cannot reach some other server.
const port = await new Promise((done) => { const s = createServer().listen(0, '127.0.0.1', () => { const { port } = s.address(); s.close(() => done(port)); }); });
const base = `http://127.0.0.1:${port}`;
const ok = (value, what) => { if (!value) throw new Error(what); };
const get = async (path) => { const r = await fetch(base + path, { redirect: 'manual' }); return { status: r.status, body: await r.text() }; };
const post = (path, data) => fetch(base + path, { method: 'POST', redirect: 'manual', headers: { Origin: base }, body: new URLSearchParams(data) });
const items = (html) => [...html.matchAll(/<li(?:\s[^>]*)?>([\s\S]*?)<\/li>/g)].map((m) => m[1].replace(/<[^>]+>/g, ''));
// Through php, as Windows cannot start the shell script in vendor/bin.
const bin = 'vendor/mortise/framework/bin/mortise';
const mortise = (...args) => execFileSync('php', [bin, ...args], { cwd: project, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });

// The page as a browser runs it: its markup, then the runtime and whatever the modules import.
// fetch answers for the page's own fetch; saved is what localStorage held before.
let visits = 0;
async function browser(path, { fetch: answer = (url) => fetch(url), saved = [] } = {}) {
  const { JSDOM } = await import(pathToFileURL(join(framework, 'tests/js/node_modules/jsdom/lib/api.js')));
  const page = await get(path);
  ok(page.status === 200, `${path} is ${page.status}`);
  const { window } = new JSDOM(page.body, { url: base + path });
  Object.assign(globalThis, { window, document: window.document, matchMedia: () => ({ matches: false }), addEventListener: window.addEventListener.bind(window) });
  window.matchMedia = globalThis.matchMedia;
  // jsdom has no fetch, and Node's takes neither its AbortController nor "same-origin".
  window.fetch = answer;
  for (const [key, value] of saved) window.localStorage.setItem(key, value);
  window.IntersectionObserver = window.requestIdleCallback = undefined;
  const dir = mkdtempSync(join(tmpdir(), 'bench-'));
  writeFileSync(join(dir, 'package.json'), '{"type":"module"}');
  // By promise: two components that import one file both wait until it is written.
  const fetched = new Map();
  const save = (pathname) => {
    const name = pathname.split('/').pop();
    if (!fetched.has(name)) fetched.set(name, download(pathname, name));
    return fetched.get(name);
  };
  const download = async (pathname, name) => {
    const code = (await get(pathname)).body;
    for (const [, other] of code.matchAll(/\bfrom\s+'\.\/([\w-]+\.js)'/g)) await save(new URL(other, base + pathname).pathname);
    writeFileSync(join(dir, name), code);
  };
  const load = async (url) => {
    const { pathname } = new URL(url, base);
    await save(pathname);
    return import(pathToFileURL(join(dir, pathname.split('/').pop())));
  };
  const { run } = await import(pathToFileURL(join(framework, 'resources/runtime.js')) + `?${visits++}`); // a new page, with its own stores
  run(window, load, '/_mortise/');
  await new Promise((r) => setTimeout(r, 400));
  return { window, html: page.body };
}
const shownItems = (window, selector) => [...window.document.querySelectorAll(selector)].filter((li) => !li.closest('[hidden]')).map((li) => li.textContent.trim());
const type = async (window, input, value) => {
  input.value = value;
  for (const name of ['input', 'keyup']) input.dispatchEvent(new window.Event(name, { bubbles: true }));
  await new Promise((r) => setTimeout(r, 100));
};

const tests = {
  async 'live-order'() {
    const { window, html } = await browser('/tickets');
    const doc = window.document;
    const field = (words) => {
      const label = [...doc.querySelectorAll('label')].find((l) => l.textContent.replace(/\s+/g, ' ').trim().startsWith(words));
      const input = label && (label.control ?? label.querySelector('input'));
      ok(input, `no field labelled "${words}"`);
      return input;
    };
    const send = () => [...doc.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Book');
    ok(html.includes('Tickets'), 'no page');
    ok(send()?.disabled, '"Book" is not disabled before the terms are accepted');
    ok(!doc.querySelector('[name=company]') || doc.querySelector('[name=company]').closest('[hidden]'), 'the company field shows before "Group booking"');
    field('Group booking').click();
    ok(doc.querySelector('[name=company]') && !doc.querySelector('[name=company]').closest('[hidden]'), 'ticking "Group booking" does not show the company field');
    await type(window, field('Quantity'), '3');
    ok(doc.body.textContent.includes('36'), 'three tickets do not show 36');
    field('I accept the terms').click();
    ok(!send().disabled, '"Book" stays disabled after the terms are accepted');
    const post = (body) => fetch(base + '/tickets', { method: 'POST', redirect: 'manual', headers: { origin: base, 'content-type': 'application/x-www-form-urlencoded' }, body });
    ok((await post('quantity=0')).status === 422, 'submit() takes a quantity of 0');
    ok((await post('quantity=2&terms=on')).status === 303, 'a good booking is not redirected');
  },
  async 'live-counter'() {
    const { window, html } = await browser('/counter');
    const text = () => window.document.body.textContent.replace(/\s+/g, ' ').replace(/<!--.*?-->/g, '');
    ok(html.replace(/<!--.*?-->/g, '').includes('Total: 5'), 'no "Total: 5" before JavaScript');
    const click = (words) => {
      const button = [...window.document.querySelectorAll('button')].find((b) => b.textContent.trim() === words);
      ok(button, `no button "${words}"`);
      button.click();
    };
    click('Add one');
    click('Add one');
    ok(text().includes('Total: 7'), 'two clicks do not give Total: 7');
    click('Reset');
    ok(text().includes('Total: 5'), 'Reset does not give Total: 5');
  },
  async 'live-list'() {
    const { window, html } = await browser('/breads');
    const all = /Sourdough|Rye|Focaccia|Baguette/;
    ok(items(html).filter((t) => all.test(t)).length === 4, 'the list is not whole without JavaScript');
    const input = window.document.querySelector('input');
    ok(input, 'no search field');
    await type(window, input, 'RY');
    const shown = shownItems(window, 'li').filter((t) => all.test(t));
    ok(shown.length === 1 && shown[0].includes('Rye'), `typing RY shows ${JSON.stringify(shown)}`);
    ok(window.document.body.textContent.includes('1 found'), 'no "1 found"');
  },
  async 'live-nested'() {
    const { window, html } = await browser('/snacks');
    const text = () => window.document.body.textContent.replace(/\s+/g, ' ');
    ok(html.replace(/<!--.*?-->/g, '').includes('Total: 0 euros'), 'no "Total: 0 euros" before JavaScript');
    const click = (words) => {
      const button = [...window.document.querySelectorAll('button')].find((b) => b.textContent.replace(/\s+/g, ' ').trim().startsWith(words));
      ok(button, `no button "${words}"`);
      button.click();
    };
    click('Add Chips');
    click('Add Chips');
    click('Add Nuts');
    ok(text().includes('Total: 10 euros'), 'two Chips and one Nuts do not give Total: 10 euros');
  },
  async 'live-cart'() {
    const { window, html } = await browser('/bakery');
    const text = () => window.document.body.textContent.replace(/\s+/g, ' ');
    ok(html.replace(/<!--.*?-->/g, '').includes('0 in the basket'), 'no "0 in the basket" before JavaScript');
    const click = (words) => {
      const button = [...window.document.querySelectorAll('button')].find((b) => b.textContent.replace(/\s+/g, ' ').trim().startsWith(words));
      ok(button, `no button "${words}"`);
      button.click();
    };
    click('Buy rye');
    click('Buy focaccia');
    ok(text().includes('2 in the basket'), 'two purchases do not give "2 in the basket"');
    ok(text().includes('Total: 7 euros'), 'rye and focaccia do not give "Total: 7 euros"');
  },
  async 'live-saved'() {
    const first = await browser('/shopping');
    const text = (window) => window.document.body.textContent.replace(/\s+/g, ' ');
    const click = (window, words) => {
      const button = [...window.document.querySelectorAll('button')].find((b) => b.textContent.replace(/\s+/g, ' ').trim() === words);
      ok(button, `no button "${words}"`);
      button.click();
    };
    const shows = (window, bread, milk, when) => ok(text(window).includes(`Bread: ${bread}`) && text(window).includes(`Milk: ${milk}`), `${when} does not show Bread: ${bread} and Milk: ${milk}`);
    shows(first.window, 0, 0, 'a first visit');
    click(first.window, 'Add bread');
    click(first.window, 'Add bread');
    click(first.window, 'Add milk');
    shows(first.window, 2, 1, 'after adding, the page');
    const again = await browser('/shopping', { saved: Object.entries(first.window.localStorage) });
    shows(again.window, 2, 1, 'after a reload, the page');
    click(again.window, 'Clear');
    const last = await browser('/shopping', { saved: Object.entries(again.window.localStorage) });
    shows(last.window, 0, 0, 'after Clear and a reload, the page');
  },
  async 'live-fetch'() {
    let broken = true;
    const { window, html } = await browser('/market', { fetch: async (url) => (broken ? { ok: false, status: 500, url: String(url) } : fetch(url)) });
    const text = () => window.document.body.textContent.replace(/\s+/g, ' ');
    const shown = (words) => [...window.document.querySelectorAll('body *')].some((e) => !e.closest('[hidden],script,style') && e.textContent.replace(/\s+/g, ' ').includes(words) && ![...e.children].some((c) => c.textContent.includes(words)));
    ok(html.includes('Loading prices'), 'no "Loading prices" before JavaScript');
    ok(!html.includes('Apple: 2'), 'the prices are built into the page');
    ok(shown('Prices unavailable'), 'a failure does not show "Prices unavailable"');
    const retry = [...window.document.querySelectorAll('button')].find((b) => b.textContent.trim() === 'Retry');
    ok(retry, 'no button "Retry"');
    broken = false;
    retry.click();
    await new Promise((r) => setTimeout(r, 400));
    ok(text().includes('Apple: 2 euros') && text().includes('Pear: 3 euros'), 'Retry does not show the prices');
    ok(!shown('Prices unavailable') && !shown('Loading prices'), 'the failure or loading text stays after the prices arrive');
  },
  async 'live-gallery'() {
    const { window, html } = await browser('/gallery');
    const seen = () => [...window.document.querySelectorAll('img')].filter((i) => !i.closest('[hidden]')).map((i) => i.alt);
    ok(/<img[^>]+width=/.test(html), 'no picture with a size');
    ok(['Rye', 'Oat', 'Spelt'].every((name) => seen().includes(name)), `before typing the pictures are ${JSON.stringify(seen())}`);
    const input = window.document.querySelector('input');
    ok(input, 'no search field');
    await type(window, input, 'RY');
    ok(JSON.stringify(seen()) === '["Rye"]', `typing RY shows ${JSON.stringify(seen())}`);
    await type(window, input, '');
    ok(seen().length === 3, 'an empty search does not bring all three back');
  },
  async 'bug-menu'() {
    const menu = await get('/menu');
    ok(menu.status === 200, `/menu is ${menu.status}`);
    for (const text of ['Our menu', 'Sourdough', 'Rye', 'Focaccia', 'Gift box', '6 EUR', '20 EUR', '3 breads']) ok(menu.body.includes(text), `no ${text}`);
    const about = await get('/about');
    ok(about.body.includes('Open since 1998'), 'no year');
    ok(/<img[^>]+oven[^>]+alt=|<img[^>]+alt=[^>]+oven/.test(about.body), 'no picture with alt');
  },
  async 'bug-shop'() {
    const page = await get('/shop');
    for (const text of ['Rye: 5 EUR', 'Baguette: 3 EUR', 'Total 8 EUR']) ok(page.body.includes(text), `no ${text}`);
    ok((await (await post('/shop', { name: '' })).text()).includes('Enter your name.'), 'no message for an empty name');
    const good = await post('/shop', { name: 'Good Person' });
    ok([302, 303].includes(good.status) && good.headers.get('location').endsWith('/thanks'), `an order answers ${good.status}`);
    ok(readFileSync(join(project, 'storage/orders.txt'), 'utf8').includes('Good Person'), 'the order was not saved');
  },
  async 'bug-layout'() {
    for (const [path, text] of [['/hours', 'Visit'], ['/team', 'People'], ['/contact', '555-0101']]) {
      const page = await get(path);
      ok(page.status === 200 && page.body.includes(text), `${path}: ${page.status}, no ${text}`);
    }
  },
  async 'bug-blog'() {
    const list = await get('/blog');
    for (const [slug, title] of [['new-oven', 'New oven'], ['holiday-hours', 'Holiday hours']]) {
      ok(list.body.includes(`href="/blog/${slug}"`) && list.body.includes(title), `/blog does not list ${slug}`);
      const page = await get(`/blog/${slug}`);
      ok(page.status === 200 && /"@type":\s*"(Article|BlogPosting)"/.test(page.body), `${slug}: ${page.status} or no article data`);
    }
    ok((await get('/blog/holiday-hours')).body.includes('2026-03-15'), 'no date');
    ok((await get('/blog/nope')).status === 404, 'an unknown slug is found');
  },
  async 'bug-style'() {
    const page = await get('/offer');
    ok(page.status === 200, `/offer is ${page.status}`);
    let css = [...page.body.matchAll(/<style[^>]*>([\s\S]*?)<\/style>/g)].map((m) => m[1]).join('\n');
    for (const [, href] of page.body.matchAll(/<link[^>]+href="(\/[^"]+\.css)"/g)) css += '\n' + (await get(href)).body;
    css = css.replace(/\/\*[\s\S]*?\*\//g, '');
    ok(!/(^|[;{}])\s*\/\//.test(css), 'a // comment is still in the CSS');
    // Any selector that means the page's <body>: "body", "body.a", or a class it really has.
    const tag = page.body.match(/<body[^>]*>/)?.[0] ?? '';
    const onBody = (selector) => {
      const m = selector.trim().match(/^(body|html)?((?:\.[\w-]+|\[data-s-\w+\])*)$/);
      return Boolean(m && (m[1] || m[2].includes('.')))
        && [...m[2].matchAll(/\.([\w-]+)/g)].every(([, name]) => new RegExp(`class="[^"]*\\b${name}\\b`).test(tag))
        && [...m[2].matchAll(/data-s-\w+/g)].every(([mark]) => (m[1] === 'html' ? page.body : tag).includes(mark));
    };
    ok([...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].some(([, selectors, rule]) => /#102030/i.test(rule) && selectors.split(/[,;]/).some(onBody)), 'no background on body');
    ok(/h1[^{}]*\{[^}]*#c0392b/i.test(css), 'the heading is not red');
    ok(/\.note[^{}]*\{[^}]*#2980b9/i.test(css), 'the note is not blue');
  },
  async team() {
    const page = await get('/team');
    ok(page.status === 200, `/team is ${page.status}`);
    for (const text of ['Ana Costa', 'Rui Lima', 'Marta Reis', 'Pastry chef']) ok(page.body.includes(text), `no ${text}`);
    ok((await get('/')).body.includes('href="/team"'), 'home does not link /team');
  },
  async contact() {
    const form = await get('/contact');
    for (const name of ['name', 'email', 'message']) ok(form.body.includes(`name="${name}"`), `no field ${name}`);
    const bad = await post('/contact', { name: 'Zed Typed', email: 'nope', message: 'hi' });
    ok((await bad.text()).includes('Zed Typed'), 'a refused form loses what was typed');
    const file = join(project, 'storage/messages.txt');
    ok(!existsSync(file) || !readFileSync(file, 'utf8').includes('Zed Typed'), 'a bad message was saved');
    const good = await post('/contact', { name: 'Good Person', email: 'good@example.com', message: 'Two loaves please' });
    ok([302, 303].includes(good.status) && good.headers.get('location').endsWith('/thanks'), `a good message answers ${good.status}`);
    ok(readFileSync(file, 'utf8').includes('Two loaves please'), 'the message was not saved');
    ok((await get('/thanks')).status === 200, 'no /thanks page');
  },
  async filter() {
    const { window, html } = await browser('/breads');
    ok(items(html).filter((t) => /Sourdough|Rye|Focaccia|Baguette/.test(t)).length === 4, 'the list is not whole without JavaScript');
    const input = window.document.getElementById('filter');
    ok(input, 'no #filter');
    input.value = 'RY';
    for (const type of ['input', 'keyup']) input.dispatchEvent(new window.Event(type, { bubbles: true }));
    await new Promise((r) => setTimeout(r, 100));
    const shown = [...window.document.querySelectorAll('#breads li')].filter((li) => !li.hidden).map((li) => li.textContent.trim());
    ok(shown.length === 1 && shown[0].includes('Rye'), `typing RY shows ${JSON.stringify(shown)}`);
  },
  async blog() {
    const list = await get('/blog');
    for (const slug of ['new-oven', 'holiday-hours']) {
      ok(list.body.includes(`href="/blog/${slug}"`), `/blog does not link ${slug}`);
      const page = await get(`/blog/${slug}`);
      ok(page.status === 200 && /"@type":\s*"(Article|BlogPosting)"/.test(page.body), `${slug}: ${page.status} or no article data`);
    }
    ok((await get('/blog/nope')).status === 404, 'an unknown slug is found');
    ok(existsSync(join(project, 'src/app')), 'no src/app/');
  },
  async search() {
    const names = (html) => items(html).filter((t) => /Sourdough|Rye|Focaccia/.test(t)).map((t) => t.trim());
    ok(names((await get('/search')).body).length === 3, 'without q not all three');
    const some = await get('/search?q=ry');
    ok(JSON.stringify(names(some.body)) === '["Rye"]', `q=ry lists ${JSON.stringify(names(some.body))}`);
    ok(some.body.includes('value="ry"'), 'the box loses what was typed');
    ok(some.body.includes('noindex'), 'the page can be indexed');
    ok(!(await get('/search?q=%22%3E%3Cscript%3Ex')).body.includes('<script>x'), 'q is printed unescaped');
  },
};

const windows = process.platform === 'win32';
const server = spawn('php', [bin, 'dev', `--port=${port}`], { cwd: project, stdio: 'ignore', detached: !windows });
let result = 'pass';
try {
  for (let i = 0; i < 50; i++) { try { await fetch(base); break; } catch { await new Promise((r) => setTimeout(r, 100)); } }
  await tests[task]();
  const problems = JSON.parse(mortise('check', '--json')).filter((p) => p.code.startsWith('E'));
  ok(problems.length === 0, `check reports ${problems[0]?.code}`);
  mortise('build');
} catch (error) {
  result = `FAIL ${String(error.message).split('\n')[0]}`;
} finally {
  // The whole tree: on Windows "dev" serves from a child of its own.
  try {
    if (windows) execFileSync('taskkill', ['/pid', String(server.pid), '/t', '/f'], { stdio: 'ignore' });
    else process.kill(-server.pid);
  } catch { /* it already stopped */ }
}
console.log(result);
process.exit(0);
