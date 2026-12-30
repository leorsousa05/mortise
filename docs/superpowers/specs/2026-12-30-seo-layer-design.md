# Mortise SEO layer: design

Sub-project 2 of 4 (see `2026-12-30-core-design.md`). Date: 2026-12-30.

## Intent

SEO, GEO and AEO are the reason to choose Mortise: they should be good by default for a developer working with a coding agent. Today every share tag and structured-data array is written by hand, and a wrong field passes `check` silently.

## Goals

- What can be derived from the page appears without being asked for.
- Facts only the author knows (author, price, address) go through helpers that reject wrong input.
- `check` verifies both, with a code, file, line and fix.
- A page's own call always beats the automatic value.

Success: a small site with an article, a product, an FAQ and a business address has canonical links, share tags, breadcrumbs and structured data without one hand-written JSON-LD array, and `check` names any missing or wrong fact.

## Non-goals

Multiple languages (`hreflang`), RSS, ratings and reviews, analytics, generated share images, starter templates (on hold).

Anti-goals: printing a claim the author did not make (an invented date, author or address); making the business helper a requirement for sites that are not businesses; promising search results.

## Constraints

As the core: PHP 8.3+, no runtime dependencies, Apache shared hosting, static pages by default, no extra JavaScript, same speed targets, `LANGUAGE.md` at most 400 lines with every example checked by the tests. Everything printed is escaped, and JSON-LD cannot close its `<script>` element.

## Approaches

1. **More methods on `$head` (chosen).** One place to learn; a misspelled argument fails loudly. `Head` grows.
2. One class per schema type, `$head->add(new Article(...))`. Easier for users to extend, more names for an agent to learn.
3. Keep raw arrays and only check them. Least to build, but wrong fields are invented until `check` runs.

`$head->jsonLd()` stays for every type without a helper.

## Site facts

`config/site.php` gains optional keys: `name`, `language` (such as `en` or `pt-BR`), `image` (default share picture, a file in `public/`) and `logo`. A site with only `url` still builds. `check` warns when `name` is missing, and what needs a name is left out.

## Automatic

On every page that is indexed (not `noindex`, not 404):

- **Canonical:** site URL plus path, without query or trailing slash.
- **Share tags:** `og:title`, `og:description`, `og:url`, `og:type`, `og:site_name`, `og:image` (the page's, else the default) and `twitter:card`. Picture paths become full URLs.
- **Site data:** `WebSite` and `Organization` JSON-LD on the home page, when `name` is set.
- **Breadcrumbs:** `BreadcrumbList` on pages below the home page. Only parents that are real pages are listed. *My call:* the current page uses its title and parents use their URL segment made readable ("opening-hours" → "Opening hours"), because other pages' titles are not known while one renders. `$head->breadcrumbs([name => path])` replaces the list.
- **Language:** *My call:* the layout already writes `<html lang>`, so `check` requires it to match `language` instead of rewriting the tag.

## Helpers

Named arguments. Wrong input (bad date, unknown currency code, empty value) is an error at the calling line.

| Call | Arguments | Notes |
| --- | --- | --- |
| `article` | `author`, `published`, `modified?`, `image?` | Headline is the page title; `og:type` becomes `article` |
| `product` | `price`, `currency`, `name?`, `availability?`, `brand?`, `image?` | One offer |
| `faq` | `[question => answer]` | The same text must be visible on the page |
| `localBusiness` | `street`, `city`, `postalCode`, `country`, `phone?`, `hours?`, `type?` | Name from `config/site.php`; `hours` as `'Mo-Fr 07:00-16:00'` |

### Rules for helpers and automatic values (my calls)

- Pages, components and layouts may call helpers. For `article`, `product` and `localBusiness` there is one per page: page beats component beats layout, and the last call wins among equals. `faq` entries add up.
- A hand-written `jsonLd()` entry of the same `@type` replaces the automatic or helper one. `localBusiness` replaces the automatic `Organization`. A top-level `@graph` is accepted without `@type`.
- A page sets its own share picture with `$head->meta('og:image', '/photo.jpg')` or the `image` argument. Site paths become full URLs and must exist in `public/`.
- Wrong helper input fails in `check`, `build` and `dev`, at the calling line. On a live dynamic page it is logged and that block is left out, so bad data never takes a page down.
- Checks on finished pages report the page file at line 1, as today.

Decided by the user: a site with no share picture gets **one** warning for the whole site until a picture is added. The starter ships no placeholder picture, and its `AGENTS.md` tells the agent to ask for one and never invent it. So a new starter site reports exactly that one warning.

## `llms.txt`

`build` writes `/llms.txt`: the site name, the home page's description, and each indexed static page as a linked title with its description. A file of that name in `public/` wins. It is a proposal that major search engines have not committed to, and the docs say so. `robots.txt` is unchanged.

## New checks

Errors: two indexed pages with one title; `<html lang>` missing or not matching `language`; a configured `image` or `logo` that is not in `public/`; hand-written JSON-LD without `@context` or `@type`; wrong helper input.

Warnings: two pages with one description; no share picture; an FAQ question that does not appear in the page's text; no site `name`.

## Docs and skills

`LANGUAGE.md` describes the helpers and what is automatic. The create-page skill says which helper fits which page. The starter site gets `name` and `language`.

## Left to the builder

Class structure (`Head` may hand schema building to another class), how the path reaches the renderer on static and dynamic pages, error codes, and exact schema.org field mapping, checked by hand once against a structured-data validator.
