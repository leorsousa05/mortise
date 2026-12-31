---
name: mortise-website
description: Use when building, redesigning or publishing a website with Mortise - new sites, pages, sections, styling, forms, or "make it look good".
---

# Build a good website with Mortise

`LANGUAGE.md` is the whole language: read it first. This file is how to work, what makes the result good, and how to publish it.

## Work

1. Run `vendor/bin/mortise context`: what the site already has.
2. Start files with `make:page` and `make:component`. Extend an existing component before writing a new one.
3. After every change, run `vendor/bin/mortise check --json` and fix all of it.
4. `check` does not run JavaScript or look at the design. Run `vendor/bin/mortise dev` and look at each page, narrow and wide, light and dark. If you cannot see it, say so.

A component that no page renders is not checked for runtime errors. Try a form with `render /contact --post email=a@b.co`, which really runs `submit()`.

## Before design: purpose and content

- Know who visits and the one thing they should do (call, book, buy, read). Ask if nobody said.
- Use real text and pictures. Never invent a name, price, address, review, statistic or date: ask, or leave a marked gap.
- Write the words first. Headings say something specific ("Rye bread, baked every morning", not "Welcome to our website"). Short paragraphs, plain words. Buttons name the action ("Book a table", not "Submit").
- The first screen says what this is, who it is for and what to do next.
- Few pages that each answer a question. Link every page from somewhere, usually the layout.

## Design

Choose a direction that fits this business and keep to it. Put shared values in `public/site.css` as custom properties, and component details in the component's `<style>`.

```css
:root {
  color-scheme: light dark;
  --ink: light-dark(#1a1a1a, #eee);
  --paper: light-dark(#fdfcf9, #151515);
  --accent: light-dark(#8a3b12, #f0a36b);
  --step: 1rem;
}
body { color: var(--ink); background: var(--paper); line-height: 1.6; }
h1, h2, h3 { line-height: 1.15; text-wrap: balance; }
p, li { max-width: 65ch; }
```

- **Type:** one or two families, body at least 16px, clear size steps, lines of 45 to 75 characters. Host fonts in `public/`.
- **Colour:** neutrals plus one accent for actions. Text contrast at least 4.5:1 (3:1 for large text) in both themes.
- **Space:** multiples of one unit. More room between sections than inside them; related things sit close.
- **Layout:** design for 360px wide first, then widen with `grid` or `flex-wrap`. No sideways scrolling.
- **Avoid the template look:** centred everything, three identical icon cards, purple gradients, animation for its own sake.

## Accessibility

- One `<h1>` per page, then headings in order. Use `header`, `nav`, `main`, `footer`.
- `<a>` goes somewhere, `<button>` does something. Both at least 44px to touch.
- Every field has a visible `<label>`. Every picture has `alt` (`""` if decoration).
- Keep focus visible. Never say something by colour alone.
- Wrap motion in `@media (prefers-reduced-motion: no-preference)`.

## Speed and pictures

- Use `<Image>` for JPEG, PNG and WebP in `public/`; `loading="eager"` only on the main picture.
- Try HTML and CSS (`<details>`, `<dialog>`, `position: sticky`) before an island. Keep pages static unless they depend on the request.
- In an island, never put secrets in `clientData()`: the visitor can read all of it.

## Forms

Ask for as little as possible. Show the error beside its field, keep what was typed (`$old`), and redirect to a `noindex` thank-you page. Saving, mail and spam limits are your code in `app/`; `submit()` with only a `redirect()` loses the message.

## Publish

1. Set the real `url` in `config/site.php`, then run `check` and `build`.
2. With PHP: upload the content of `dist/public/` to the web root and put `dist/private/` beside it, not inside. The host needs PHP 8.3+ and Apache 2.4 with `mod_rewrite` and `.htaccess` allowed.
3. On later uploads, keep `private/storage/` on the host: it holds what visitors sent.
4. Without PHP (no `dynamic;` or `submit()`): run `build --static` and upload the content of `dist/public/`.

`<Image>` needs the PHP GD extension where you build. Publish only when the user asks.
