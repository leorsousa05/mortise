---
name: mortise-create-page
description: Use when adding a page or URL to a Mortise site, including pages with a [parameter] and pages with a form.
---

# Create a page

First run `vendor/bin/mortise context`: it shows what the site already has.

1. Read `LANGUAGE.md` if you have not.
2. Run `vendor/bin/mortise make:page <path>`, for example `about`, `blog/index` or `blog/[slug]`. The path is the URL.
3. Write a real title and description in `head()`. Each page needs its own.
   Add the helper that fits: a post or news, `article`; something sold, `product`; questions shown on the page, `faq`; an address or contact page, `localBusiness`. Never invent an author, date, price or address: ask.
4. Use one `<h1>`. Reuse components (`vendor/bin/mortise list`) before writing new markup.
5. With a `[parameter]`: fill `paths()`, or add `dynamic;` and `sample()`.
6. With a form: add `submit()`, show `$errors`, keep `$old`, redirect to a `noindex` thank-you page.
7. Link to the new page from somewhere, usually the layout.
8. Run `vendor/bin/mortise check --json` and fix everything it reports.
9. See the result with `vendor/bin/mortise render /<path>`; send its form with `--post name=value`. No server or curl is needed.
