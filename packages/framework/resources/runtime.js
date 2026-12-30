// Mortise islands: imports a component's module when its element needs it.
export function run(window, load = (url) => import(url)) {
  const { document, location } = window;
  const mounted = new Map();

  // {@html} can put any attribute on a page, so only names that the build writes are imported:
  // no query (a second copy of a module), no "%2f" (a path out of the folder on some servers).
  function moduleUrl(src) {
    const url = new URL(src, location.href);
    const written = url.origin === location.origin && !url.search && !url.hash
      && /^\/_mortise\/[a-z0-9-]+\.js$/.test(url.pathname);
    return written ? url.href : null;
  }

  function detach(el, listeners) {
    listeners.splice(0).forEach(([event, listener]) => el.removeEventListener(event, listener, true));
  }

  function destroy(el) {
    const entry = mounted.get(el);
    const { module, listeners } = entry;
    entry.gone = true;
    detach(el, listeners);
    // While mount() still runs, start() calls this again once there is something to destroy.
    if (entry.mounting) return;
    mounted.delete(el);
    try {
      module.destroy?.(el);
    } catch (error) {
      window.console.error(error);
    }
  }

  async function start(el) {
    try {
      const url = moduleUrl(el.dataset.island);
      if (!url) return;
      const module = await load(url);
      if (!el.isConnected) return;

      const listeners = [];
      const entry = { module, listeners, mounting: true, gone: false };
      mounted.set(el, entry);
      const state = (initial, onChange) => {
        const proxy = new Proxy(initial, {
          set(target, key, value) {
            target[key] = value;
            onChange?.(proxy);
            return true;
          },
        });
        return proxy;
      };
      // Capture, so that events which do not bubble (focus, blur) can be delegated too.
      const on = (event, selector, handler) => {
        if (entry.gone) return;
        const listener = (e) => {
          const match = e.target.closest?.(selector);
          // An element inside a nested island belongs to that island.
          if (match && match.closest('[data-island]') === el) handler(e, match);
        };
        el.addEventListener(event, listener, true);
        listeners.push([event, listener]);
      };

      try {
        await module.mount(el, { data: JSON.parse(el.dataset.props), state, on });
      } finally {
        entry.mounting = false;
      }
      if (entry.gone || !el.isConnected) destroy(el);
    } catch (error) {
      window.console.error(error);
      if (mounted.has(el)) destroy(el);
    }
  }

  const visible = window.IntersectionObserver && new window.IntersectionObserver((entries) => {
    for (const { isIntersecting, target } of entries) {
      if (isIntersecting) {
        visible.unobserve(target);
        start(target);
      }
    }
  });

  // Through the prototype: <img name="querySelectorAll"> would shadow the document's own method.
  for (const el of window.Document.prototype.querySelectorAll.call(document, '[data-island]')) {
    const { when } = el.dataset;
    if (when === 'idle') {
      // typeof: an element with that id would otherwise stand in where the function is missing.
      if (typeof window.requestIdleCallback === 'function') window.requestIdleCallback(() => start(el));
      else window.setTimeout(() => start(el));
    } else if (when === 'visible' && visible && el.checkVisibility?.() !== false) {
      // A hidden element never intersects, and may be waiting for its own module to show it.
      visible.observe(el);
    } else {
      start(el);
    }
  }

  // An element that was only moved is connected again by the time this runs.
  new window.MutationObserver(() => {
    for (const [el, entry] of mounted) {
      if (!el.isConnected && !entry.gone) destroy(el);
    }
  }).observe(document, { childList: true, subtree: true });
}

if (typeof document !== 'undefined') run(window);
