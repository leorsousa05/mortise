// Mortise live components: after every event, each marked place that now differs is written.
const KEYS = { enter: 'Enter', escape: 'Escape', space: ' ', up: 'ArrowUp', down: 'ArrowDown' };

export function live(el, ops, context, file, update, parts) {
  const doc = el.ownerDocument;
  // This file sits in <the site's folder>/_mortise/.
  const folder = context.folder ?? (import.meta.url.startsWith('http') ? new URL('..', import.meta.url).pathname : '/');
  const fail = (line, error) => doc.defaultView.console.error(`${file}:${line}: ${error.message}`);
  const safely = (line, work) => {
    try {
      work();
    } catch (error) {
      fail(line, error);
    }
  };
  let refresh;
  const render = () => {
    update();
    refresh();
  };
  const run = (line, action) => safely(line, () => {
    action();
    render();
  });
  const address = (url) => {
    if (!ops.safeUrl(url)) return '#';
    return /^\/(?![/\\])/.test(url) ? folder + url.slice(1) : url;
  };

  function text(start, value) {
    let node = start.nextSibling;
    if (node.nodeType !== 3) node = start.parentNode.insertBefore(doc.createTextNode(''), node);
    return () => {
      const next = ops.print(value());
      if (node.data !== next) node.data = next;
    };
  }

  const attr = (node, name, isUrl, value) => () => {
    let next = value();
    if (typeof next === 'boolean' && name.toLowerCase().startsWith('aria-')) next = String(next);
    const gone = next === null || next === undefined || next === false;
    // Once a visitor has touched a field, its attribute no longer moves what it shows.
    if (name === 'checked') node.checked = !gone;
    if (name === 'value' && 'value' in node) {
      const shown = gone || next === true ? '' : ops.print(next);
      if (node.value !== shown) node.value = shown;
    }
    if (gone) {
      node.removeAttribute(name);
      return;
    }
    if (next !== true) next = isUrl ? address(ops.print(next)) : ops.print(next);
    else next = '';
    if (node.getAttribute(name) !== next) node.setAttribute(name, next);
  };

  function on(node, event, mods, handler, line) {
    const keys = mods.filter((mod) => mod !== 'prevent').map((mod) => KEYS[mod]);
    node.addEventListener(event, (e) => {
      if (keys.length && !keys.includes(e.key)) return;
      if (mods.includes('prevent')) e.preventDefault();
      run(line, handler);
    });
  }

  function bind(node, number, get, set, line) {
    const read = () => {
      if (!number) return node.value;
      const value = Number(node.value);
      return node.value.trim() === '' || !Number.isFinite(value) ? null : value;
    };
    const written = node.options
      ? (Array.from(node.options).find((option) => option.defaultSelected) ?? node.options[0])?.value
      : node.defaultValue;
    // What the visitor typed before this module arrived is kept.
    if (node.value !== written) safely(line, () => set(read()));
    node.addEventListener('input', () => run(line, () => set(read())));
    return () => {
      const next = get();
      // No option says this: the field keeps showing what PHP showed.
      if (node.options && !Array.from(node.options).some((option) => option.value === ops.print(next))) return;
      // Compared as a value, so that "1." stays as it is being typed.
      if (read() !== next) node.value = ops.print(next);
    };
  }

  function each(start, list, key, template, factory) {
    let end = start.nextSibling;
    let adopted = [];
    while (!(end.nodeType === 8 && end.data === '/e')) {
      adopted.push(end);
      end = end.nextSibling;
    }
    let rows = new Map();
    const make = (item, node) => {
      let row = node;
      if (!row) {
        // Only what the .mor file itself says: values are written afterwards, as text.
        const holder = doc.createElement('template');
        holder.innerHTML = template;
        row = holder.content.firstElementChild;
        const urls = ['href', 'src', 'action', 'formaction', 'poster', 'cite'];
        for (const one of [row, ...row.querySelectorAll(urls.map((name) => `[${name}]`).join())]) {
          for (const name of urls) {
            if (one.hasAttribute(name)) one.setAttribute(name, address(one.getAttribute(name)));
          }
        }
      }
      const [set, inner] = factory(item);
      return { node: row, set, refresh: attach(row, inner) };
    };
    return () => {
      const next = new Map();
      let at = start.nextSibling;
      (list() ?? []).forEach((item, i) => {
        const id = ops.print(key(item));
        if (next.has(id)) throw new Error(`two rows of {#each} have the key '${id}'`);
        const row = rows.get(id) ?? make(item, adopted[i]);
        row.set(item);
        next.set(id, row);
        if (row.node === at) at = at.nextSibling;
        else start.parentNode.insertBefore(row.node, at);
      });
      while (at !== end) {
        const gone = at;
        at = at.nextSibling;
        gone.remove();
      }
      rows = next;
      adopted = [];
      rows.forEach((row) => row.refresh());
    };
  }

  /** Finds the marked places under one element, and gives back what rewrites them. */
  function attach(scope, list) {
    const marked = new Map();
    for (const node of [scope, ...scope.querySelectorAll('[data-m]')]) marked.set(Number(node.getAttribute('data-m')), node);
    const comments = new Map();
    const walker = doc.createTreeWalker(scope, 128);
    while (walker.nextNode()) {
      const found = /^[me]:(\d+)$/.exec(walker.currentNode.data);
      if (found) comments.set(Number(found[1]), walker.currentNode);
    }
    const writes = [];
    for (const [kind, id, ...rest] of list) {
      const line = rest.at(-1);
      let write = null;
      if (kind === 'text') write = text(comments.get(id), rest[0]);
      else if (kind === 'attr') write = attr(marked.get(id), ...rest.slice(0, 3));
      else if (kind === 'content') {
        const node = marked.get(id);
        write = () => {
          const next = rest[0]();
          if (node.textContent !== next) node.textContent = next;
        };
      } else if (kind === 'on') on(marked.get(id), ...rest);
      else if (kind === 'bind') write = bind(marked.get(id), ...rest);
      else write = each(comments.get(id), ...rest.slice(0, 4));
      if (write) writes.push([line, write]);
    }
    return () => writes.forEach(([line, write]) => safely(line, write));
  }

  refresh = attach(el, parts);
  safely(1, render);
}
