# Mortise website on GitHub Pages

## Intent

A website for Mortise, built only with Mortise, that looks and is very fast. It replaces the
bakery test site as the showcase.

## Approaches to the address

| Approach | Trade-off |
| --- | --- |
| **Base path support (picked)** | Free, one repo; the framework must prefix its addresses |
| Own domain | Less work; yearly cost and DNS |
| Extra `*.github.io` repo | No base path work; a second repo |

## Part 1: `mortise build --static`

- Writes `dist/public` as plain files: `index.html`, `about/index.html`, `404.html`, assets,
  `sitemap.xml`. No `index.php`, `.htaccess`, `_html` or `dist/private`.
- A `dynamic;` page or a `submit()` fails the build with a new error that names the file.
- `url` in `config/site.php` may have a path (`https://name.github.io/mortise`), with `--static`
  only. The normal build keeps refusing it.
- You keep writing `/about`. The build adds the path to `href`, `src`, `srcset`, `poster`,
  island and import map addresses, and the runtime accepts it. Canonical and share addresses
  and the sitemap carry it too.
- Not rewritten: addresses in your JavaScript and in CSS files in `public/` (use relative ones).
- `mortise dev` still serves at the root.

## Part 2: the site, in `site/`

One page. Dark, very large type, sharp edges, the header's amber joint as the motif.

1. Hero: what Mortise is, one line; the install command with a copy button.
2. **This page, measured**: bytes and load time read in your browser, so the numbers are true
   for you. Beside them the benchmark figures, labelled with the machine.
3. One `.mor` file beside what it renders.
4. The agent loop: write, `check`, fix, `build`.
5. What you get: pages, SEO, islands, speed.
6. Start: three commands, links to the reference and the repo. Footer says it is version 0.x.

- Motion in CSS only, off for `prefers-reduced-motion`.
- JavaScript only for the copy button and the measuring; the page reads fully without it.
- System fonts, no third-party requests, no analytics.
- Keyboard use and WCAG AA contrast; works at 360 px wide.
- No invented facts: no user counts, quotes or numbers that were not measured.

## Publishing

A GitHub Action on each push to `main` runs `check` and `build --static` and publishes to Pages.
Turning Pages on for the repo is a separate step that I ask about first.

## Done when

- Tests cover the static build and the base path.
- The published page works at `/mortise/`, with no missing file.
- Lighthouse on the published page: 95 or more on performance, accessibility and SEO.

## Limits

- Pages caches for 10 minutes; our cache headers do not apply there.
- Crawlers read `robots.txt` only at a domain's root, so under `/mortise/` it has no effect.
- The install command works only once the package is on Packagist.

## Not included

A docs section, dynamic features on Pages, a custom domain.

## Left to the builder

Wording, the exact layout and animation, file and error names.
