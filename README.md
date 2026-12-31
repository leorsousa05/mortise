<div align="center">

<img src="docs/assets/header.svg" alt="Mortise: a PHP frontend framework your coding agent can check" width="100%">

[Design](docs/superpowers/specs/2026-12-30-core-design.md) · [Plan and progress](docs/superpowers/plans/2026-12-30-core.md)

</div>

Mortise is a PHP frontend framework built to be used together with a coding agent: server components with a small template language of its own, opt-in JavaScript islands, static pages by default, and errors an agent can act on.

> [!WARNING]
> Early development. The core is in place, but it is **not on Packagist**, and the landing page and local business templates are not written yet.

## What works today

- Splitting a `.mor` file into its `server`, markup, `style` and `client` blocks.
- Parsing `prop`, `state`, `layout`, `dynamic` and methods.
- Parsing markup: components, slots, `{expression}`, `{#if}`, `{#each}` and `{@html}`.
- Compiling to PHP with escaping for text, attributes and URLs.
- Components with typed props, slots, `load()` and `head()`, inside a layout.
- CSS scoped to its component, sent only for components that render.
- JavaScript islands that load on demand, with no script on pages without one.
- `<Image>`: WebP copies in several widths, with sizes set and lazy loading.
- `mortise build`: static pages that Apache serves without starting PHP, with code and config outside the web root.
- `sitemap.xml`, `robots.txt` and `llms.txt` written by the build.
- Canonical links, share tags, breadcrumbs and site data on every indexed page, with no code.
- `$head->article()`, `product()`, `faq()` and `localBusiness()`: structured data that refuses wrong input.
- `mortise check`: missing titles and descriptions, images without `alt`, broken internal links and more, each with a fix.
- `mortise dev`, `make:page`, `make:component` and `list`.
- Routing from file paths, forms with cross-site protection, and 404 and error pages.
- Errors with a code, file, line and suggested fix.

## Start a site

```bash
composer create-project mortise/skeleton my-site
cd my-site
vendor/bin/mortise dev
```

## The component format

```
<server>
  prop string $title;
  prop ?string $image = null;
</server>

<section class="hero">
  <h1>{$title}</h1>
  {#if $image}
    <Image src={$image} alt={$title} />
  {/if}
  <slot />
</section>

<style> .hero { padding: 4rem 1rem; } </style>
```

## Design goals

- **One way to do each thing**, described in one reference file an agent can read in full.
- **A check command** that reports problems as JSON, each with a fix.
- **SEO by default**, also for AI search and answer engines.
- **Fast:** static HTML without starting PHP, and no JavaScript on pages without islands.
- **Plain hosting:** PHP 8.3 or newer on Apache, with no Node, database or third-party runtime dependencies.

## For your coding agent

A new site comes with `AGENTS.md`, and `mortise sync` puts in the [language reference](packages/framework/ai/LANGUAGE.md) and three skills: create a page, create a component, add an island. Every example in them is compiled and checked by the tests.

## Speed

Measured by `packages/framework/bench/run.sh` on the starter site (PHP 8.3, OPcache, Apache in Docker, AMD Ryzen 5 5500):

| What | Result | Target |
| --- | --- | --- |
| Static page, median server time | 1.1 ms | under 10 ms |
| Dynamic page, median server time | 1.7 ms | under 30 ms |
| Island runtime | 2.6 KB gzip | under 3 KB |
| JavaScript on a page without islands | 0 | 0 |
| Lighthouse mobile performance | 100 | 95 or more |

## Command line

```bash
vendor/bin/mortise dev                    # http://127.0.0.1:8000, recompiles on change
vendor/bin/mortise check                  # renders every page and reports problems; --json
vendor/bin/mortise build                  # writes dist/; --json
vendor/bin/mortise make:page blog/about
vendor/bin/mortise make:component Card
vendor/bin/mortise list                   # components and their props; --json
vendor/bin/mortise sync                   # updates the framework's docs in your project
```

Hidden files in `public/` (except `.well-known/`) are not published, and links that lead out of it are refused.

`check` runs your site's code. `build` does not repeat the `check` tests for titles, `alt` and links, so run `check` first.

Upload the content of `dist/public/` to the web root and `dist/private/` beside it, not inside it. The build needs `config/site.php` returning `['url' => 'https://your-site.example']`. Apache 2.4 with `mod_rewrite` and `.htaccess` allowed is required.

## Running the tests

You only need Docker.

```bash
cd packages
docker run --rm -v "$PWD":/packages -w /packages/framework -u "$(id -u):$(id -g)" composer:2 composer install
docker build -t mortise-test - < framework/docker/Dockerfile   # PHP with GD, for the image tests
docker run --rm -v "$PWD":/packages -w /packages/framework -u "$(id -u):$(id -g)" mortise-test vendor/bin/phpunit
framework/tests/apache/run.sh   # builds a site and serves it with Apache
framework/bench/run.sh          # speed targets; LIGHTHOUSE=1 adds Lighthouse
```

## Releasing

Packagist reads one package per repository, so `bin/release.sh v0.1.0` copies `packages/framework` and `packages/skeleton` to `mortise-framework` and `mortise-skeleton` and tags both.

To try a change on a site before releasing, in that site:

```bash
composer config repositories.local path /path/to/mortise/packages/framework
composer require mortise/framework:@dev
```

## Repository layout

| Path | Contents |
| --- | --- |
| `packages/framework` | The compiler, command line, docs for agents and tests |
| `packages/skeleton` | Starting point for a new site  |
| `bin` | The release script |
| `docs/superpowers` | Design and implementation plan |
