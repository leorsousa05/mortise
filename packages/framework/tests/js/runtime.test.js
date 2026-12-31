import { test } from 'node:test';
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';
import { run } from '../../resources/runtime.js';

const tick = () => new Promise((resolve) => setTimeout(resolve, 10));

function page(body) {
  const { window } = new JSDOM(body, { url: 'https://site.test/' });
  const observed = [];
  const idle = [];
  window.IntersectionObserver = class {
    constructor(callback) { this.callback = callback; }
    observe(el) { observed.push({ el, show: () => this.callback([{ isIntersecting: true, target: el }]) }); }
    unobserve() {}
  };
  window.requestIdleCallback = (callback) => idle.push(callback);
  const log = [];
  const errors = [];
  window.console = { error: (...args) => errors.push(args.join(' ')) };
  return { window, doc: window.document, observed, idle, log, errors };
}

const island = (name, when, extra = '') =>
  `<div id="${name}" data-island="/_mortise/${name}.js" data-when="${when}" data-props='{"n":"${name}"}'>${extra}<button>x</button></div>`;

function modules(log, overrides = {}) {
  return async (url) => overrides[url] ?? {
    mount: (el, { data }) => log.push(`mount ${data.n}`),
    destroy: (el) => log.push(`destroy ${el.id}`),
  };
}

test('load, idle and visible islands start at their time', async () => {
  const { window, observed, idle, log } = page(island('a', 'load') + island('b', 'idle') + island('c', 'visible'));
  run(window, modules(log));
  await tick();
  assert.deepEqual(log, ['mount a']);
  idle.forEach((callback) => callback());
  await tick();
  observed[0].show();
  await tick();
  assert.deepEqual(log, ['mount a', 'mount b', 'mount c']);
});

test('moving keeps an island, removing destroys it', async () => {
  const { window, doc, log } = page(`<section></section>${island('a', 'load')}`);
  run(window, modules(log));
  await tick();
  doc.querySelector('section').append(doc.getElementById('a'));
  await tick();
  assert.deepEqual(log, ['mount a']);
  doc.querySelector('section').remove();
  await tick();
  assert.deepEqual(log, ['mount a', 'destroy a']);
});

test('one failing island does not stop the others', async () => {
  const { window, log, errors } = page(island('a', 'load') + island('b', 'load'));
  run(window, modules(log, { 'https://site.test/_mortise/a.js': { mount: () => { throw new Error('boom'); } } }));
  await tick();
  assert.deepEqual(log, ['mount b']);
  assert.match(errors.join(), /boom/);
});

test('state reports writes, on() delegates and is removed, nested islands are separate', async () => {
  const { window, doc } = page(island('a', 'load', island('b', 'load')));
  const seen = [];
  run(window, async (url) => ({
    mount(el, { state, on }) {
      const menu = state({ open: 0 }, (s) => seen.push(`${el.id}:${s.open}`));
      on('click', 'button', () => menu.open++);
    },
  }));
  await tick();
  doc.querySelector('#b button').click();
  assert.deepEqual(seen, ['b:1']);
  const a = doc.getElementById('a');
  a.lastElementChild.click();
  assert.deepEqual(seen, ['b:1', 'a:1']);
  a.remove();
  await tick();
  a.lastElementChild.click();
  assert.deepEqual(seen, ['b:1', 'a:1']);
});

test('only modules that the build wrote are imported', async () => {
  const urls = [];
  const bad = ['https://evil.test/_mortise/x.js', '//evil.test/_mortise/x.js', 'data:text/javascript,1', '/x.js', '/_mortise/../x.js',
    '/_mortise/..%2fuploads/evil.js', '/_mortise/a.js?1', '/_mortise/a.js#1', '/_mortise/sub/a.js'];
  const { window } = page(bad.map((src) => `<p data-island="${src}" data-when="load" data-props="{}"></p>`).join(''));
  run(window, async (url) => { urls.push(url); return { mount() {} }; });
  await tick();
  assert.deepEqual(urls, []);
});

test('removed while mount is still running: destroy runs once, after it, and nothing stays attached', async () => {
  const { window, doc, log } = page(island('a', 'load'));
  let clicks = 0;
  run(window, async () => ({
    async mount(el, { on }) {
      await new Promise((resolve) => setTimeout(resolve, 30));
      on('click', 'button', () => clicks++);
      log.push('mounted');
    },
    destroy: () => log.push('destroyed'),
  }));
  await tick();
  const el = doc.getElementById('a');
  el.remove();
  await new Promise((resolve) => setTimeout(resolve, 60));
  assert.deepEqual(log, ['mounted', 'destroyed']);
  el.querySelector('button').click();
  assert.equal(clicks, 0);
});

test('a visible island with no box starts at once, since it can never come into view', async () => {
  const { window, observed, log } = page(island('a', 'visible'));
  window.document.getElementById('a').checkVisibility = () => false;
  run(window, modules(log));
  await tick();
  assert.deepEqual([observed.length, log], [0, ['mount a']]);
});

test('elements named like document members cannot stop islands', async () => {
  const { window, log, idle } = page(`<img name="querySelectorAll"><img name="documentElement">${island('a', 'idle')}`);
  window.requestIdleCallback = undefined;
  run(window, modules(log));
  await new Promise((resolve) => setTimeout(resolve, 30));
  assert.deepEqual(log, ['mount a']);
});

// Islands that hand their store() to the test.
function sharing(log, mounts) {
  const overrides = {};
  for (const [name, mount] of Object.entries(mounts)) {
    overrides[`https://site.test/_mortise/${name}.js`] = { mount };
  }
  return modules(log, overrides);
}
const show = (log, name) => (values) => log.push(`${name} ${JSON.stringify(values)}`);

test('a store is shared, calls back at once and after set and delete', async () => {
  const { window, log } = page(island('a', 'load') + island('b', 'load'));
  let first;
  run(window, sharing(log, {
    a: (el, { store }) => { first = store('basket', { rye: 1 }, show(log, 'a')); },
    b: (el, { store }) => { store('basket', { rye: 9 }, show(log, 'b')); },
  }));
  await tick();
  first.spelt = 2;
  delete first.rye;
  assert.deepEqual(log, [
    'a {"rye":1}', 'b {"rye":1}',
    'a {"rye":1,"spelt":2}', 'b {"rye":1,"spelt":2}',
    'a {"spelt":2}', 'b {"spelt":2}',
  ]);
});

test('a destroyed island is not told, and one failing callback does not stop the others', async () => {
  const { window, doc, log, errors } = page(island('a', 'load') + island('b', 'load') + island('c', 'load'));
  let basket;
  run(window, sharing(log, {
    a: (el, { store }) => { store('basket', {}, () => { throw new Error('boom'); }); },
    b: (el, { store }) => { basket = store('basket', {}, show(log, 'b')); },
    c: (el, { store }) => { store('basket', {}, show(log, 'c')); },
  }));
  await tick();
  doc.getElementById('c').remove();
  await tick();
  log.length = 0;
  basket.rye = 1;
  assert.deepEqual(log, ['b {"rye":1}']);
  assert.equal(errors.length, 2);
});

test('persist saves, loads and follows other tabs and the Back button', async () => {
  const { window, log } = page(island('a', 'load') + island('b', 'load'));
  window.localStorage.setItem('mortise:basket', '{"rye":3}');
  let basket;
  run(window, sharing(log, {
    a: (el, { store }) => { store('basket', {}, show(log, 'a')); },
    b: (el, { store }) => { basket = store('basket', {}, undefined, { persist: true }); },
  }));
  await tick();
  assert.deepEqual(log, ['a {}', 'a {"rye":3}']);
  basket.spelt = 1;
  assert.equal(window.localStorage.getItem('mortise:basket'), '{"rye":3,"spelt":1}');
  delete basket.rye;
  window.localStorage.setItem('mortise:basket', '{"focaccia":1}');
  window.dispatchEvent(new window.StorageEvent('storage', { key: 'mortise:basket' }));
  assert.equal(log.at(-1), 'a {"focaccia":1}');
  window.localStorage.setItem('mortise:basket', '{}');
  window.dispatchEvent(new window.PageTransitionEvent('pageshow', { persisted: true }));
  assert.equal(log.at(-1), 'a {}');
});

test('bad, blocked or full storage leaves the store working in memory', async () => {
  for (const broken of ['{', 'null', '[1]', '3', 'blocked', 'full']) {
    const { window, log, errors } = page(island('a', 'load'));
    const storage = { getItem: () => broken, setItem: () => { if (broken === 'full') throw new Error('full'); } };
    Object.defineProperty(window, 'localStorage', {
      get: () => { if (broken === 'blocked') throw new Error('blocked'); return storage; },
    });
    let basket;
    run(window, sharing(log, {
      a: (el, { store }) => { basket = store('basket', { rye: 1 }, show(log, 'a'), { persist: true }); },
    }));
    await tick();
    basket.rye = 2;
    assert.deepEqual(log, ['a {"rye":1}', 'a {"rye":2}'], broken);
    assert.deepEqual(errors, [], broken);
  }
});

test('a callback may change the store, and the same value again tells nobody', async () => {
  const { window, log, errors } = page(island('a', 'load'));
  run(window, sharing(log, {
    a: (el, { store }) => {
      store('count', { n: 0 }, (c) => {
        log.push(c.n);
        c.n = 1;
        delete c.nothing;
      });
    },
  }));
  await tick();
  assert.deepEqual(log, [0, 1]);
  assert.deepEqual(errors, []);
});

test('a saved copy cannot reach the prototype, and another tab clearing storage empties the store', async () => {
  const { window, log } = page(island('a', 'load'));
  window.localStorage.setItem('mortise:basket', '{"__proto__":{"admin":true},"rye":1}');
  let basket;
  run(window, sharing(log, { a: (el, { store }) => { basket = store('basket', {}, undefined, { persist: true }); } }));
  await tick();
  assert.equal(basket.admin, undefined);
  window.localStorage.clear();
  window.dispatchEvent(new window.StorageEvent('storage', { key: null }));
  assert.equal(basket.rye, undefined);
});

test('modules load only from the folder the runtime is in', async () => {
  const src = (id, path) => `<div id="${id}" data-island="${path}" data-when="load" data-props="{}"></div>`;
  const { window, log } = page(src('a', '/m/_mortise/a.js') + src('b', '/_mortise/b.js') + src('c', '/x/_mortise/c.js'));
  const loaded = [];
  run(window, async (url) => { loaded.push(url); return { mount: () => {} }; }, '/m/_mortise/');
  await tick();
  assert.deepEqual(loaded, ['https://site.test/m/_mortise/a.js']);
});
