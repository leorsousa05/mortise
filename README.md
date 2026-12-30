<div align="center">

<img src="docs/assets/header.svg" alt="Mortise: a PHP frontend framework your coding agent can check" width="100%">

[Design](docs/superpowers/specs/2026-12-30-core-design.md) · [Plan and progress](docs/superpowers/plans/2026-12-30-core.md)

</div>

Mortise is a PHP frontend framework built to be used together with a coding agent: server components with a small template language of its own, opt-in JavaScript islands, static pages by default, and errors an agent can act on.

> [!WARNING]
> Early development. Components compile and render from PHP, but there is **no build or command line yet**, so you cannot run a site. Most of "Design goals" is still planned.

## What works today

- Splitting a `.mor` file into its `server`, markup, `style` and `client` blocks.
- Parsing `prop`, `state`, `layout`, `dynamic` and methods.
- Parsing markup: components, slots, `{expression}`, `{#if}`, `{#each}` and `{@html}`.
- Compiling to PHP with escaping for text, attributes and URLs.
- Components with typed props, slots, `load()` and `head()`, inside a layout.
- CSS scoped to its component, sent only for components that render.
- JavaScript islands that load on demand, with no script on pages without one.
- `<Image>`: WebP copies in several widths, with sizes set and lazy loading.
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

## Running the tests

You only need Docker.

```bash
cd packages/framework
docker run --rm -v "$PWD":/app -w /app -u "$(id -u):$(id -g)" composer:2 composer install
docker build -t mortise-test - < docker/Dockerfile   # PHP with GD, for the image tests
docker run --rm -v "$PWD":/app -w /app -u "$(id -u):$(id -g)" mortise-test vendor/bin/phpunit
```

## Repository layout

| Path | Contents |
| --- | --- |
| `packages/framework` | The compiler and its tests |
| `packages/skeleton` | Starting point for a new site (only `composer.json` so far) |
| `docs/superpowers` | Design and implementation plan |
