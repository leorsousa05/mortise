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
