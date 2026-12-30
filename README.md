<div align="center">

<img src="docs/assets/header.svg" alt="Mortise: a PHP frontend framework your coding agent can check" width="100%">

[Design](docs/superpowers/specs/2026-12-30-core-design.md) · [Plan and progress](docs/superpowers/plans/2026-12-30-core.md)

</div>

Mortise is a PHP frontend framework built to be used together with a coding agent: server components with a small template language of its own, opt-in JavaScript islands, static pages by default, and errors an agent can act on.

> [!WARNING]
> Early development. The command line works, but there is **no starter site, language reference or agent skills yet**.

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
- `sitemap.xml` and `robots.txt` written by the build.
- `mortise check`: missing titles and descriptions, images without `alt`, broken internal links and more, each with a fix.
- `mortise dev`, `make:page`, `make:component` and `list`.
- Routing from file paths, forms with cross-site protection, and 404 and error pages.
- Errors with a code, file, line and suggested fix.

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
cd packages/framework
docker run --rm -v "$PWD":/app -w /app -u "$(id -u):$(id -g)" composer:2 composer install
docker build -t mortise-test - < docker/Dockerfile   # PHP with GD, for the image tests
docker run --rm -v "$PWD":/app -w /app -u "$(id -u):$(id -g)" mortise-test vendor/bin/phpunit
tests/apache/run.sh   # builds a site and serves it with Apache
```

## Repository layout

| Path | Contents |
| --- | --- |
| `packages/framework` | The compiler and its tests |
| `packages/skeleton` | Starting point for a new site (only `composer.json` and `.gitignore` so far) |
| `docs/superpowers` | Design and implementation plan |
