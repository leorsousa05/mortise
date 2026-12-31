# Sharing between islands

## Intent

Islands cannot share code or data. In a test site, the agent wrote `public/basket.js` by hand
(save, notify, other tabs), under a name without a hash, so visitors could keep an old copy.

## Approaches

| Approach | Trade-off |
| --- | --- |
| Shared files only | Smallest; every site writes its own notify and save code |
| **Shared files and a store (picked)** | A few hundred bytes of runtime; one more thing to document |
| Events between islands | No build work; no single source of truth |

## Shared files

`client/*.js` (subfolders allowed) are plain ES modules, served as written, like `<client>`.

```js
import { price } from 'client/money.js';
```

- The build writes each to `/_mortise/<name>-<hash>.js`.
- A page with islands gets an import map from `client/...` to those addresses, so no source is
  rewritten and shared files can import each other. `mortise dev` does the same.
- `mortise check` reports a `client/...` import that names no file.

## Store

`mount()` gets `store` beside `state` and `on`:

```js
export function mount(el, { store }) {
  const basket = store('basket', {}, (b) => {
    el.textContent = Object.values(b).reduce((a, n) => a + n, 0);
  }, { persist: true });

  basket.rye = 2; // every island using 'basket' is told
}
```

- One object per name and page. The first call's initial value wins.
- The callback runs at once, then after each set or delete. This differs from `state()`, which
  waits for the first change; a store may already hold saved values.
- Top-level keys only, as with `state()`.
- A destroyed island stops being told.
- `persist: true` keeps it in `localStorage` (`mortise:<name>`) and follows other tabs. If storage
  is off, full or holds bad data, the store still works in memory. A saved value is visitor
  input: docs say to treat it as such.
- One callback that throws does not stop the others.

## Constraints

- Runtime stays under 3 KB gzip (now 1620 B). No script on pages without islands.
- No npm, no build step for JavaScript. `LANGUAGE.md` stays within 400 lines (now 393).

## Not included

Nested change detection, server sync, npm imports, clearing a store from PHP.

## Known limits

- Import maps need Safari 16.4 or newer; older browsers do not run islands that use `client/`.
- The import map is an inline script, so a site with a strict Content-Security-Policy must allow it.

## Done when

The test site's basket works with `store` alone, without `public/basket.js`; PHP and JavaScript
tests pass; `LANGUAGE.md` and the add-island skill describe both.
