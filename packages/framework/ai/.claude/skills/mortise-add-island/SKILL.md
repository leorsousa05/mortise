---
name: mortise-add-island
description: Use when a Mortise site needs behaviour in the browser - a menu, a slider, a counter, anything that needs JavaScript.
---

# Add an island

1. First ask whether HTML and CSS do it (`<details>`, `<dialog>`, `:target`, `position: sticky`). Then no island is needed.
2. Read the "Islands" part of `LANGUAGE.md`.
3. Make a component with one root element whose HTML is already useful without JavaScript.
4. Add `<client>` with `export function mount(el, { data, state, on, store })`. Plain JavaScript only: no imports from npm. Code two islands need goes in `client/` (`import … from 'client/name.js'`); values they share go in `store()`.
5. Pass only what the browser needs through `clientData()`. Never secrets: everything in it is visible to the visitor.
6. Use `textContent`, not `innerHTML`, for anything from `data`.
7. Choose `client="load"`, `"idle"` or `"visible"`.
8. Run `vendor/bin/mortise check --json`, then try it in `vendor/bin/mortise dev`. `check` does not run JavaScript.
