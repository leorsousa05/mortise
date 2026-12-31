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
const mortise = (...args) => execFileSync('vendor/bin/mortise', args, { cwd: project, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] });

const tests = {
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
    const { JSDOM } = await import(join(framework, 'tests/js/node_modules/jsdom/lib/api.js'));
    const page = await get('/breads');
    ok(items(page.body).filter((t) => /Sourdough|Rye|Focaccia|Baguette/.test(t)).length === 4, 'the list is not whole without JavaScript');
    const { window } = new JSDOM(page.body, { url: base + '/breads' });
    Object.assign(globalThis, { window, document: window.document, matchMedia: () => ({ matches: false }), addEventListener: window.addEventListener.bind(window) });
    window.matchMedia = globalThis.matchMedia;
    window.IntersectionObserver = window.requestIdleCallback = undefined;
    const dir = mkdtempSync(join(tmpdir(), 'bench-'));
    const load = async (url) => {
      const { pathname } = new URL(url, base);
      const file = join(dir, pathname.split('/').pop().replace(/\.js$/, '.mjs'));
      writeFileSync(file, (await get(pathname)).body);
      return import(pathToFileURL(file));
    };
    const { run } = await import(join(framework, 'resources/runtime.js'));
    run(window, load, '/_mortise/');
    await new Promise((r) => setTimeout(r, 400));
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
    ok(existsSync(join(project, 'app')), 'no app/');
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

const server = spawn('vendor/bin/mortise', ['dev', `--port=${port}`], { cwd: project, stdio: 'ignore', detached: true });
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
  try { process.kill(-server.pid); } catch { /* it already stopped */ }
}
console.log(result);
process.exit(0);
