---
name: mortise-create-component
description: Use when a piece of markup is repeated on a Mortise site, or a new reusable part (card, hero, form field) is needed.
---

# Create a component

First run `vendor/bin/mortise context`: it shows what the site already has.

1. Read `LANGUAGE.md` if you have not.
2. Run `vendor/bin/mortise list`. Extend an existing component if one fits.
3. Run `vendor/bin/mortise make:component Name` (PascalCase; `form/Field` for a folder). The tag is the file name.
4. Declare each value from outside as a typed `prop`. Use `<slot />` for markup from outside.
5. Put its CSS in its own `<style>` block. It does not reach child components.
6. Use it in a page, then run `vendor/bin/mortise check --json`: a component that no page renders is not checked for runtime errors.
