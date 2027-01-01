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
  // A field in the page said something else than the state: calculate once more.
  let again = false;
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

  const attr = (node, name, isUrl, value) => {
    let seen;
    return () => {
    let next = value();
    if (typeof next === 'boolean' && name.toLowerCase().startsWith('aria-')) next = String(next);
    const gone = next === null || next === undefined || next === false;
    // Once a visitor has touched a field, its attribute no longer moves what it shows.
    // Only when the state changed: a render between a click and its change must not undo the click.
    const changed = next !== seen;
    seen = next;
    if (changed && name === 'checked') node.checked = !gone;
    if (changed && name === 'value' && 'value' in node) {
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
  };

  function on(node, event, mods, handler, line) {
    const keys = mods.filter((mod) => mod !== 'prevent').map((mod) => KEYS[mod]);
    node.addEventListener(event, (e) => {
      if (keys.length && !keys.includes(e.key)) return;
      if (mods.includes('prevent')) e.preventDefault();
      run(line, handler);
    });
  }

  function bind(fresh, node, number, get, set, line) {
    const read = () => {
      if (!number) return node.value;
      const value = Number(node.value);
      return node.value.trim() === '' || !Number.isFinite(value) ? null : value;
    };
    const written = node.options
      ? (Array.from(node.options).find((option) => option.defaultSelected) ?? node.options[0])?.value
      : node.defaultValue;
    // What the visitor typed before this module arrived is kept.
    // A field made just now holds nothing of the visitor's.
    if (!fresh && node.value !== written) {
      again = true;
      safely(line, () => set(read()));
    }
    node.addEventListener('input', () => run(line, () => set(read())));
    let seen;
    return () => {
      const next = get();
      if (next === seen) return;
      // No option says this: the field keeps showing what PHP showed.
      if (node.options && !Array.from(node.options).some((option) => option.value === ops.print(next))) return;
      seen = next;
      // Compared as a value, so that "1." stays as it is being typed.
      if (read() !== next) node.value = ops.print(next);
    };
  }

  function check(fresh, node, get, set, line) {
    if (!fresh && node.checked !== node.defaultChecked) {
      again = true;
      safely(line, () => set(node.checked));
    }
    node.addEventListener('change', () => run(line, () => set(node.checked)));
    let seen;
    return () => {
      const next = get() === true;
      if (next !== seen) node.checked = seen = next;
    };
  }

  function each(start, list, key, template, factory, adopt = () => true) {
    let end = start.nextSibling;
    let adopted = [];
    while (!(end.nodeType === 8 && (end.data === '/e' || end.data === '/i'))) {
      adopted.push(end);
      end = end.nextSibling;
    }
    let rows = new Map();
    const make = (item, node) => {
      let row = node;
      if (!row) {
        // Only what the .mor file itself says: values are written afterwards, as text.
        const holder = doc.createElement('template');
        holder.innerHTML = template(item);
        row = holder.content.firstElementChild;
        const urls = ['href', 'src', 'action', 'formaction', 'poster', 'cite'];
        for (const one of [row, ...row.querySelectorAll(urls.map((name) => `[${name}]`).join())]) {
          for (const name of urls) {
            if (one.hasAttribute(name)) one.setAttribute(name, address(one.getAttribute(name)));
          }
        }
      }
      const [set, inner] = factory(item);
      return { node: row, set, refresh: attach(row, inner, !node) };
    };
    return () => {
      const next = new Map();
      let at = start.nextSibling;
      (list() ?? []).forEach((item, i) => {
        const id = ops.print(key(item));
        if (next.has(id)) throw new Error(`two rows of {#each} have the key '${id}'`);
        const row = rows.get(id) ?? make(item, adopt(item) ? adopted[i] : undefined);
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
  function attach(scope, list, fresh) {
    const marked = new Map();
    for (const node of [scope, ...scope.querySelectorAll('[data-m]')]) marked.set(Number(node.getAttribute('data-m')), node);
    const comments = new Map();
    const walker = doc.createTreeWalker(scope, 128);
    while (walker.nextNode()) {
      const found = /^[mei]:(\d+)(?::-?\d+)?$/.exec(walker.currentNode.data);
      if (found) comments.set(Number(found[1]), walker.currentNode);
    }
    const writes = [];
    // A <select> is written after what may add its options.
    const fields = [];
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
      else if (kind === 'bind') write = bind(fresh, marked.get(id), ...rest);
      else if (kind === 'check') write = check(fresh, marked.get(id), ...rest);
      else if (kind === 'if') {
        // A list of the branch that shows, or of none.
        const [which, templates, branches] = rest;
        const served = Number(comments.get(id).data.split(':')[2]);
        write = each(comments.get(id), () => [which()].filter((i) => i >= 0), (i) => i, (i) => templates[i],
          (i) => [() => {}, branches[i]()], (i) => i === served);
      } else {
        const [list, key, template, factory] = rest;
        write = each(comments.get(id), list, key, () => template, factory);
      }
      if (write) (kind === 'bind' ? fields : writes).push([line, write]);
    }
    return () => [...writes, ...fields].forEach(([line, write]) => safely(line, write));
  }

  refresh = attach(el, parts);
  safely(1, render);
  if (again) safely(1, render);
}
