# This site is built with Mortise

Read `docs/mortise/LANGUAGE.md` before writing or changing a `.mor` file. It is the whole language, and it is short. Mortise is not Blade, Vue or Svelte: do not assume their syntax.

Before building or restyling pages, or publishing, read `docs/mortise/website/SKILL.md`: what makes a good site.

Start with `vendor/bin/mortise context`: it says what the site already has, so you need not open every file.

After every change:

```bash
vendor/bin/mortise check --json
```

Fix everything it reports; each entry says how. `[]` means nothing to report.

A new site reports one warning, W003: it has no picture for shared links. Ask the user for one; never create or invent it. Until they give you one, the work is done with that warning left. The same for facts you do not have (author, date, price, address).

- See what an address answers, without a server: `vendor/bin/mortise render /about`. Send a form: add `--post name=value` for each field.
- Run the site: `vendor/bin/mortise dev`. Write `dist/` for publishing: `vendor/bin/mortise build`.
- New page: `vendor/bin/mortise make:page about`. New component: `vendor/bin/mortise make:component Card`.
- Components that already exist: `vendor/bin/mortise list`.
- Do not edit `dist/`, `vendor/` or `.mortise/`: they are generated.
