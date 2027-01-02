---
name: mortise-website
description: Use for any work on a website built with Mortise - a new site, a page or section, styling or redesign, navigation, a contact form, a blog or product list, accessibility, SEO, publishing, or "make it look good". Use it even when the request only says "add a page" or "fix the layout" in a project that has .mor files.
---

# Build a good website with Mortise

`docs/mortise/LANGUAGE.md` is the whole language: read it first. This skill is how to work and what makes the result good.

## Work

1. Run `vendor/bin/mortise context`: what the site already has.
2. Start files with `make:page` and `make:component`. Extend an existing component before writing a new one.
3. After every change, run `vendor/bin/mortise check --json` and fix all of it.
4. `check` does not run JavaScript or judge the design. Run `vendor/bin/mortise dev` and look at each page, narrow and wide, light and dark. If you cannot see it, say so.

A component that no page renders is not checked for runtime errors. Test every form with a `visit` test in `tests/` (`mortise test`); `render /contact --post` also runs `submit()`, but on the real `storage/`.

## Rules that decide quality

- Know who visits and the one thing they should do. Ask if nobody said.
- Never invent a name, price, address, review, statistic or date: ask, or leave a marked gap. A visitor cannot tell invented from real.
- Choose a look that fits this business. A default that would suit any business suits none.
- Design for a 360px screen first.
- A screen that follows state (counter, search, filter, cart) is a `<Live>` component, not `<Client>`: read `docs/mortise/LIVE.md` first and cover it with `mortise test`.
- Do with HTML and CSS what they can do, and add an island where it makes the visit better: a page that never answers the visitor feels dead. Never put secrets in `clientData()`: the visitor can read it.

## A new site or a redesign

Before writing any page, look at the business as it is today (its website, its social pages), ask to use its logo and photographs, and read the design reference below.

## Read what the task needs

| Task | File |
| --- | --- |
| New site, new page, or writing its text | `references/content.md` |
| Styling, layout, "make it look good" | `references/design.md` |
| Before saying a page is done | `references/accessibility.md` |
| Navigation, contact form, blog or product list, small island | `references/recipes.md` |
| Going live | `references/publishing.md` |
