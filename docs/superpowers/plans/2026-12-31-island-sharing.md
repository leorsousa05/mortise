# Island sharing: `client/*.js` and `store`

Spec: `docs/superpowers/specs/2026-12-31-island-sharing-design.md` (approved). Test-first. Order: task 1 alone, then 2, 3, 4, 5. Paths are under `packages/framework/`.

**1. Store in the runtime** (`resources/runtime.js`, `tests/js/`)
- `store(name, initial, onChange, { persist })`, one object per name and page; called at once, then on set and delete.
- `persist`: saved as `mortise:<name>`; turned on by whichever island asks first; reloaded on other-tab changes and on Back.
- Tests: shared between islands; destroyed island not told; one failing callback; bad, blocked or full storage.

**2. Write shared files** (`Builder.php`, `DevServer.php`, `Islands.php`, `Compiler.php`)
- Each `client/**/*.js` copied unchanged to `/_mortise/<name>-<hash>.js`; addresses go in the manifest.
- Dev server watches `client/`. Tests: hash changes with content, edits show in dev.

**3. Import map** (`Kernel.php`, `App.php`, `Renderer.php`)
- Only on pages with islands and shared files, placed before every module script.
- Tests: order, absent otherwise, static and dynamic pages get the same map.

**4. `check` error E028** (`Code.php`, `Checks.php`)
- A `client/...` import that names no file, with file and line; ignores comments and strings.

**5. Docs and test site**
- `LANGUAGE.md` (about 3 of the 7 spare lines), add-island skill, README runtime size.
- `~/Projects/active/mysite`: use `store` and delete `public/basket.js`. It has no git, so I copy the changed files aside first.

**My calls, comment if you disagree**
- A failed save is silent, so the test site's "Could not save it" message goes away.
- `check` also reports `./money.js` inside shared files, since it fails in the browser.

**Checks before done**
- PHP and JavaScript tests, runtime under 3 KB gzip (estimate about 2.1), `Audit` and `Security`, then a browser try by you: add bread, second tab, Back, order clears it.

**Execution:** I do all tasks here, one review at the end. On start, the detailed plan goes to `docs/superpowers/plans/`; commits only after you see the diff.
