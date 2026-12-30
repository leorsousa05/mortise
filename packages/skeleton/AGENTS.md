# This site is built with Mortise

Read `LANGUAGE.md` before writing or changing a `.mor` file. It is the whole language, and it is short. Mortise is not Blade, Vue or Svelte: do not assume their syntax.

After every change:

```bash
vendor/bin/mortise check --json
```

Fix everything it reports; each entry says how. `[]` means the site is clean.

- New page: `vendor/bin/mortise make:page about`. New component: `vendor/bin/mortise make:component Card`.
- Components that already exist: `vendor/bin/mortise list`.
- Do not edit `dist/`, `vendor/` or `.mortise-cache/`: they are generated.
