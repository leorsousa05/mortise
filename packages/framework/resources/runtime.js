// Mortise islands: imports a component's module when its element needs it.
export function run(window, load = (url) => import(url), folder = '/_mortise/') {
  const { document, location } = window;
  const mounted = new Map();
  const stores = new Map();

  // One object per name, for every island of the page. A saved copy is read again, never trusted:
  // storage can be off, full or hold anything.
  function createStore(name, initial) {
    // Without a prototype, a saved "__proto__" is only a key.
    const target = Object.assign(Object.create(null), initial);
    const callbacks = new Set();
    const key = `mortise:${name}`;
    const tell = () => callbacks.forEach((callback) => callback());
    const changed = () => {
      if (store.persist) {
        try {
          window.localStorage.setItem(key, JSON.stringify(target));
        } catch {}
      }
      tell();
    };
    const store = {
      key,
      callbacks,
      persist: false,
      proxy: new Proxy(target, {
        set(_, property, value) {
          // Nothing changed, so a callback that sets what it was told does not call itself forever.
          // An object is told again: it may have been changed in place.
          if (property in target && Object(value) !== value && Object.is(target[property], value)) return true;
          target[property] = value;
          changed();
          return true;
        },
        deleteProperty(_, property) {
          if (!(property in target)) return true;
          delete target[property];
          changed();
          return true;
        },
      }),
      // "removed": another tab took the copy away, so nothing saved means empty.
      load(removed) {
        let saved;
        try {
          saved = JSON.parse(window.localStorage.getItem(key) ?? (removed ? '{}' : 'null'));
        } catch {
          return;
        }
        if (!saved || typeof saved !== 'object' || Array.isArray(saved)) return;
        // Replaced, not merged: a deleted key must stay deleted.
        Object.keys(target).forEach((property) => delete target[property]);
        Object.assign(target, saved);
        tell();
      },
    };
    return store;
  }

  // Another tab wrote, or the Back button brought this page back as it was.
  const reload = (e) => stores.forEach((store) => {
    // The key is null when a tab cleared all of the storage.
    if (store.persist && (e.persisted || e.key === store.key || e.key === null)) store.load(e.type === 'storage');
  });
  window.addEventListener('storage', reload);
  window.addEventListener('pageshow', reload);

  // {@html} can put any attribute on a page, so only names that the build writes are imported:
  // no query (a second copy of a module), no "%2f" (a path out of the folder on some servers).
  function moduleUrl(src) {
    const url = new URL(src, location.href);
    const written = url.origin === location.origin && !url.search && !url.hash
      && url.pathname.startsWith(folder) && /^[a-z0-9-]+\.js$/.test(url.pathname.slice(folder.length));
    return written ? url.href : null;
  }

  function detach(listeners) {
    listeners.splice(0).forEach((remove) => remove());
  }

  function destroy(el) {
    const entry = mounted.get(el);
    const { module, listeners } = entry;
    entry.gone = true;
    detach(listeners);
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
        listeners.push(() => el.removeEventListener(event, listener, true));
      };
      const store = (storeName, initial, onChange, { persist } = {}) => {
        let shared = stores.get(storeName);
        if (!shared) stores.set(storeName, shared = createStore(storeName, initial));
        // Whichever island asks first: which one starts first depends on the scroll.
        if (persist && !shared.persist) {
          shared.persist = true;
          shared.load();
        }
        if (onChange && !entry.gone) {
          const callback = () => {
            try {
              onChange(shared.proxy);
            } catch (error) {
              window.console.error(error);
            }
          };
          // Subscribed first, so that a change made by the first call reaches it too.
          shared.callbacks.add(callback);
          listeners.push(() => shared.callbacks.delete(callback));
          callback();
        }
        return shared.proxy;
      };

      try {
        await module.mount(el, { data: JSON.parse(el.dataset.props), state, on, store });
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

// Modules come from the folder this file is in, which has a path in front of it on some hosts.
if (typeof document !== 'undefined') run(window, undefined, new URL('.', import.meta.url).pathname);
