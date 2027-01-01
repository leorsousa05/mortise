import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { gzipSync } from 'node:zlib';
import { JSDOM } from 'jsdom';

const component = (live, markup, props = {}) => ({ source: `<Live>\n${live}\n</Live>\n\n${markup}\n`, props });

const components = {
  Counter: component(
    "state count = 0;\ncomputed double = count * 2;\nstate name = '';\naction add(n) = count += n;",
    '<div class="c {count > 1 ? \'big\' : \'\'}"><button id="add" on:click={add(1)}>Add</button><b>{count}</b><i hidden={count == 0}>{double}</i>'
      + '<button id="name" disabled={count > 1} on:click={name = \'</b><img src=x>\'}>Name</button><p title={name}>{name}</p>'
      + '<a href={\'/p/\' + count}>go</a><textarea>n={count}</textarea></div>',
  ),
  Search: {
    source: "<Server>\n  prop array $products;\n</Server>\n<Live>\n  fromServer products: [{id: number, name: text}];\n  state search = '';\n"
      + '  computed found = products.filter(p => toLowerCase(p.name).includes(toLowerCase(search)));\n</Live>\n\n'
      + '<div><input bind:value={search} aria-label="Search"><p>{length(found)} found</p><ul>{#each found as p (p.id)}<li><a href="/about">{p.name}</a></li>{/each}</ul></div>\n',
    props: { products: [{ id: 1, name: 'Pen' }, { id: 2, name: 'Paper' }, { id: 3, name: '<script>x</script>' }] },
  },
  Cart: component(
    'state rows = [{id: 1, qty: 1}, {id: 2, qty: 1}];\nstate size = 0;\ncomputed total = sum(rows, r => r.qty);',
    '<form on:submit.prevent={size += 1}><ul>{#each rows as r (r.id)}<li><button type="button" on:click={r.qty += 1}>+</button>'
      + '<input bind:value={r.qty} aria-label="Quantity"><span>{r.qty}</span></li>{/each}</ul><b>{total}</b><i>{size}</i>'
      + '<button type="button" id="dup" on:click={rows = addItem(rows, {id: 1, qty: 9})}>dup</button></form>',
  ),
};

components.Form = component(
  "state done = false;\nstate n = 1;\nstate size = '';",
  '<div><input type="checkbox" checked={done} on:change={done = !done}><button id="reset" on:click={done = false; n += 1}>Reset</button><input id="n" value={n} on:input={n = n}>'
    + '<select bind:value={size}><option value="s">S</option><option value="m">M</option></select></div>',
);
components.Added = component('state rows = [1];', '<div><button on:click={rows = addItem(rows, 2)}>+</button>{#each rows as r (r)}<form action="/send"><img src="/a.png" alt=""></form>{/each}</div>');

components.Panel = component(
  "state tab = 'a';\nstate rows = [{id: 1, open: false}];",
  '<div><button id="b" on:click={tab = \'b\'}>B</button><button id="none" on:click={tab = \'\'}>None</button>'
    + '{#if tab == \'a\'}<p class="a">first {tab}</p>{:else if tab == \'b\'}<section><input aria-label="T" bind:value={tab}><a href="/x">{tab}</a></section>{/if}'
    + '<ul>{#each rows as r (r.id)}<li><button class="t" on:click={r.open = !r.open}>t</button>{#if r.open}<em>open {r.id}</em>{/if}</li>{/each}</ul></div>',
);
components.Early = component("state q = '';", '<div><input bind:value={q} aria-label="Q">{#if q == \'\'}<p>empty</p>{:else}<b>{q}</b>{/if}</div>');

components.Check = component(
  'state all = false;\nstate rows = [{id: 1, on: true}, {id: 2, on: false}];',
  '<div><input id="all" type="checkbox" bind:checked={all}><button on:click={all = !all}>flip</button><ul>{#each rows as r (r.id)}<li><input type="checkbox" bind:checked={r.on}><b>{r.on ? \'on\' : \'off\'}</b></li>{/each}</ul>{#if all}<p>all</p>{/if}</div>',
);

components.Tasks = component(
  'state rows = [{id: 1, done: false}];\nstate sel = 0;\ncomputed n = length(filter(rows, r => r.done));',
  '<div><p>{n} done, {sel}</p><ul>{#each rows as r (r.id)}<li on:click={sel = r.id}><input type="checkbox" bind:checked={r.done}></li>{/each}</ul></div>',
);
components.Late = component(
  "state on = false;\nstate size = 10;\nstate q = '';\nstate touched = false;\nstate m = 'm';",
  '<div><button on:click={on = !on}>o</button>{#if on}<p><input type="range" min="0" max="100" bind:value={size}></p>{/if}<b>{size}</b>'
    + '<input id="q" on:input={touched = true} bind:value={q}><i>{q}</i><select bind:value={m}><option value="s">S</option>{#if on}<option value="m">M</option>{/if}</select></div>',
);

components.Badge = {
  source: "<Server>\n  prop string $label;\n</Server>\n<Live>\n  fromServer label: text;\n</Live>\n<em><button class=\"hit\" on:click={emit('hit', label)}>{label}</button></em>\n",
  props: null,
};
components.Row = {
  source: "<Server>\n  prop array $item;\n  prop int $step = 1;\n</Server>\n<Live>\n  fromServer item: {id: number, name: text}, step: number;\n  state n = 0;\n  state mine = item;\n  state q = '';\n</Live>\n"
    + "<li><button class=\"add\" on:click={n += step; emit('picked', item.name)}>+</button><b>{n}</b><span>{item.name}</span><button class=\"mine\" on:click={mine.name = 'x'}>x</button><s>{mine.name}</s>"
    + "<input bind:value={q} aria-label=\"Q\"><u>{q}</u><Badge label={item.name} on:hit={emit('picked', 'badge ' + event)} /></li>\n",
  props: null,
};
components.Board = component(
  "state rows = [{id: 1, name: 'a'}, {id: 2, name: 'b'}];\nstate last = '';\nstate by = 1;\nstate two = true;",
  '<div><button id="rev" on:click={rows = sort(rows, r => 0 - r.id)}>r</button><button id="add" on:click={rows = addItem(rows, {id: 3, name: \'<i>c</i>\'})}>a</button>'
    + '<button id="drop" on:click={rows = filter(rows, r => r.id != 1)}>d</button><button id="back" on:click={rows = addItem(rows, {id: 1, name: \'a\'})}>k</button>'
    + '<button id="by" on:click={by += 1}>by</button><button id="two" on:click={two = !two}>t</button><p>{last}</p><h6>{join(map(rows, r => r.name), \',\')}</h6>'
    + '<ul>{#each rows as r (r.id)}<Row item={r} step={by} on:picked={last = event} />{/each}</ul>{#if two}<Badge label={last} on:hit={by += 10} />{/if}<i>{by}</i></div>',
);

const dir = mkdtempSync(join(tmpdir(), 'mortise-live-'));
writeFileSync(join(dir, 'package.json'), '{"type":"module"}');
const pages = JSON.parse(execFileSync(
  process.env.PHP ?? 'php',
  [new URL('live-compile.php', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1'), dir],
  { input: JSON.stringify(components), encoding: 'utf8' },
));

// The module of one component, mounted on the HTML that PHP rendered for it.
async function mount(name, { before, folder = '/shop/' } = {}) {
  const { window } = new JSDOM(pages[name].html, { url: 'https://site.test/shop/' });
  const errors = [];
  window.console = { error: (...args) => errors.push(args.join(' ')) };
  const el = window.document.querySelector('[data-island]');
  const html = el.outerHTML;
  before?.(el);
  const module = await import(pathToFileURL(join(dir, pages[name].module)));
  module.mount(el, { data: JSON.parse(el.dataset.props), folder });
  const text = (selector) => el.querySelector(selector).textContent;
  const click = (selector) => el.querySelector(selector).click();
  const type = (field, value) => {
    field.value = value;
    field.dispatchEvent(new window.Event('input'));
  };
  return { window, el, errors, html, text, click, type, all: (s) => [...el.querySelectorAll(s)] };
}

test('mounting changes nothing that PHP rendered, except the folder', async () => {
  const { el, html, errors } = await mount('Counter', { folder: '/' });
  assert.equal(el.outerHTML, html);
  assert.deepEqual(errors, []);
});

test('a click updates text, computed values and attributes, and hostile text stays text', async () => {
  const { el, text, click, errors } = await mount('Counter');
  click('#add');
  click('#add');
  assert.equal(text('b'), '2');
  assert.equal(text('i'), '4');
  assert.equal(el.querySelector('i').hidden, false);
  assert.equal(el.querySelector('textarea').textContent, 'n=2');
  assert.equal(el.className, 'c big');
  assert.equal(el.querySelector('a').getAttribute('href'), '/shop/p/2');
  assert.equal(el.querySelector('#name').disabled, true);
  el.querySelector('#name').disabled = false;
  click('#name');
  assert.equal(text('p'), '</b><img src=x>');
  assert.equal(el.querySelectorAll('img').length, 0);
  assert.deepEqual(errors, []);
});

test('typing filters a list, and rows keep their elements by key', async () => {
  const { el, all, text, type, errors } = await mount('Search');
  const [pen, paper] = all('li');
  type(el.querySelector('input'), 'pa');
  assert.deepEqual(all('li').map((li) => li.textContent), ['Paper']);
  assert.equal(all('li')[0], paper);
  assert.equal(text('p'), '1 found');
  type(el.querySelector('input'), '');
  assert.deepEqual(all('li').map((li) => li.textContent), ['Pen', 'Paper', '<script>x</script>']);
  assert.equal(all('li')[1], paper);
  assert.notEqual(all('li')[0], pen);
  assert.equal(all('script').length, 0);
  assert.equal(all('li a')[0].getAttribute('href'), '/shop/about');
  assert.deepEqual(errors, []);
});

test('what was typed before the module arrived is kept', async () => {
  const { el, all } = await mount('Search', { before: (root) => { root.querySelector('input').value = 'pen'; } });
  assert.equal(el.querySelector('input').value, 'pen');
  assert.deepEqual(all('li').map((li) => li.textContent), ['Pen']);
});

test('fields of rows change, a form submits, and a repeated key is reported with its line', async () => {
  const { window, el, all, text, type, click, errors } = await mount('Cart');
  all('li button')[1].click();
  assert.equal(text('b'), '3');
  type(all('li input')[0], '5');
  assert.equal(all('li span')[0].textContent, '5');
  assert.equal(text('b'), '7');
  const submit = new window.Event('submit', { cancelable: true });
  el.dispatchEvent(submit);
  assert.equal(submit.defaultPrevented, true);
  assert.equal(text('i'), '1');
  click('#dup');
  assert.match(errors.join(), /components\/Cart\.mor:\d+: two rows of \{#each\} have the key '1'/);
});

test('checked and value follow the state after the visitor touched them', async () => {
  const { window, el, click } = await mount('Form');
  assert.equal(el.querySelector('select').value, 's');
  const box = el.querySelector('input');
  box.click();
  assert.equal(box.checked, true);
  el.querySelector('#n').value = '50';
  click('#reset');
  assert.equal(box.checked, false);
  assert.equal(el.querySelector('#n').value, '2');
});

test('rows added in the browser keep the site folder in every address', async () => {
  const { all, click } = await mount('Added');
  click('button');
  assert.equal(all('form')[1].getAttribute('action'), '/shop/send');
  assert.equal(all('img')[1].getAttribute('src'), '/shop/a.png');
});

test('{#if} swaps branches, keeps them working, and nests in rows', async () => {
  const { el, html, click, errors } = await mount('Panel', { folder: '/' });
  assert.equal(el.outerHTML, html);
  const first = el.querySelector('.a');
  click('.t');
  assert.equal(el.querySelector('em').textContent, 'open 1');
  click('.t');
  assert.equal(el.querySelector('em'), null);
  click('#b');
  assert.equal(first.isConnected, false);
  assert.equal(el.querySelector('section a').textContent, 'b');
  assert.equal(el.querySelector('section a').getAttribute('href'), '/x');
  click('#none');
  assert.equal(el.querySelector('section, .a'), null);
  assert.deepEqual(errors, []);
});

test('a branch that changed before the module arrived is not adopted', async () => {
  const { el, errors } = await mount('Early', { before: (el) => { el.querySelector('input').value = 'hi'; } });
  assert.equal(el.querySelector('p'), null);
  assert.equal(el.querySelector('b').textContent, 'hi');
  assert.deepEqual(errors, []);
});

test('a checkbox follows the state, and the state follows the visitor', async () => {
  const { el, click, all, errors } = await mount('Check');
  click('#all');
  assert.equal(el.querySelector('p').textContent, 'all');
  click('button');
  assert.equal(el.querySelector('#all').checked, false);
  assert.equal(el.querySelector('p'), null);
  all('li input')[1].click();
  assert.deepEqual(all('li b').map((b) => b.textContent), ['on', 'on']);
  assert.deepEqual(errors, []);
});

test('a box ticked before the module arrived stays ticked', async () => {
  const { el } = await mount('Check', { before: (el) => { el.querySelector('#all').checked = true; } });
  assert.equal(el.querySelector('p').textContent, 'all');
});

test('a click handler around a checkbox does not untick it', async () => {
  const { el, text, errors } = await mount('Tasks');
  el.querySelector('input').click();
  assert.equal(el.querySelector('input').checked, true);
  assert.equal(text('p'), '1 done, 1');
  assert.deepEqual(errors, []);
});

test('a box ticked in a row before the module arrived is counted', async () => {
  const { text } = await mount('Tasks', { before: (el) => { el.querySelector('input').checked = true; } });
  assert.equal(text('p'), '1 done, 0');
});

test('new fields do not overwrite the state, other handlers do not wipe typing, late options show', async () => {
  const { el, text, click, type } = await mount('Late');
  type(el.querySelector('#q'), 'a');
  assert.equal(text('i'), 'a');
  assert.equal(el.querySelector('#q').value, 'a');
  click('button');
  assert.equal(text('b'), '10');
  assert.equal(el.querySelector('input[type=range]').value, '10');
  assert.equal(el.querySelector('select').value, 'm');
});

test('the runtime and the operators are small', () => {
  const size = ['ops.js', 'runtime.js']
    .map((file) => gzipSync(readFileSync(new URL(`../../resources/live/${file}`, import.meta.url))).length)
    .reduce((a, b) => a + b);
  assert.ok(size < 7 * 1024, `${size} bytes`);
});

const row = (page, name) => page.all('li').find((li) => li.querySelector('span').textContent === name);
const inRow = (page, name, selector) => row(page, name).querySelector(selector);

test('a nested component starts with its parent and keeps its own state', async () => {
  const page = await mount('Board');
  assert.equal(page.el.outerHTML, page.html);
  inRow(page, 'b', '.add').click();
  inRow(page, 'b', '.add').click();
  assert.equal(inRow(page, 'b', 'b').textContent, '2');
  assert.equal(inRow(page, 'a', 'b').textContent, '0');
  assert.equal(page.text('p'), 'b');
  page.click('#rev');
  page.click('#by');
  inRow(page, 'b', '.add').click();
  assert.equal(inRow(page, 'b', 'b').textContent, '4');
  assert.deepEqual(page.errors, []);
});

test('a row made in the browser has working components, and text stays text', async () => {
  const page = await mount('Board');
  page.click('#add');
  inRow(page, '<i>c</i>', '.add').click();
  assert.equal(inRow(page, '<i>c</i>', 'b').textContent, '1');
  assert.equal(page.text('p'), '<i>c</i>');
  assert.equal(page.el.querySelector('i + i'), null);
  inRow(page, '<i>c</i>', '.hit').click();
  assert.equal(page.text('p'), 'badge <i>c</i>');
  page.click('#drop');
  page.click('#back');
  assert.equal(inRow(page, 'a', 'b').textContent, '0');
  assert.deepEqual(page.errors, []);
});

test('a child in {#if}, its event, and a copy of what it was given', async () => {
  const page = await mount('Board');
  inRow(page, 'a', '.mine').click();
  // The child changed its own copy: after the parent renders again, its list says what it did.
  page.click('#by');
  assert.equal(page.text('h6'), 'a,b');
  assert.equal(page.all('li s')[0].textContent, 'x');
  page.all('.hit').at(-1).click();
  assert.equal(page.el.querySelector('ul ~ i').textContent, '12');
  page.click('#two');
  assert.equal(page.all('.hit').length, 2);
  page.click('#two');
  page.all('.hit').at(-1).click();
  assert.equal(page.el.querySelector('ul ~ i').textContent, '22');
  assert.deepEqual(page.errors, []);
});

test('what was typed into a child before it started is kept', async () => {
  const page = await mount('Board', { before: (el) => { el.querySelector('li input').value = 'early'; } });
  assert.equal(page.text('li u'), 'early');
});
