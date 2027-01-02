<div align="center">

<img src="https://raw.githubusercontent.com/leorsousa05/mortise/main/docs/assets/header.svg" alt="Mortise: a PHP frontend framework your coding agent can check" width="100%">

[![Packagist](https://img.shields.io/packagist/v/mortise/framework?color=d97706)](https://packagist.org/packages/mortise/framework)
![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-1c1917)
![MIT licence](https://img.shields.io/badge/licence-MIT-1c1917)

[Language reference](https://github.com/leorsousa05/mortise/blob/main/packages/framework/ai/LANGUAGE.md) · [Roadmap](https://github.com/leorsousa05/mortise/blob/main/ROADMAP.md)

</div>

Mortise is a PHP frontend framework built to be used with a coding agent: server components with a small template language of its own, live components and opt-in JavaScript islands, static pages by default, and errors an agent can act on. It needs no Node, database or third-party runtime dependencies.

> [!WARNING]
> Early version (0.x). The language can still change between releases, and it has not been tried on a real shared host.

<img src="https://raw.githubusercontent.com/leorsousa05/mortise/main/docs/assets/how-it-works.svg" alt="You describe the site, your agent writes it, mortise check says what to fix, mortise build writes static pages" width="100%">

## Quick start

You need PHP 8.3 or newer and Composer.

```bash
mkdir my-site && cd my-site
composer require mortise/framework
vendor/bin/mortise init     # the starter site
vendor/bin/mortise dev      # http://127.0.0.1:8000
```

Set `url`, `name` and `language` in `config/site.php`. Then open your coding agent in the folder and say what you want:

> Build a site for a barber shop: home, services with prices and a booking request form. Ask me for any fact you do not know.

It reads `AGENTS.md` and `docs/mortise/LANGUAGE.md`, which `init` puts there. The project looks like this:

```
src/          pages/, components/, layouts/, app/, client/: what you write
public/       served as it is
config/       site.php, and mail.php for a site that sends mail
docs/mortise/ the reference and the website skill
```

<div align="center">
<a href="https://leorsousa05.github.io/mortise/"><img src="https://raw.githubusercontent.com/leorsousa05/mortise/main/docs/assets/website.png" alt="Home page of the Mortise website: the words Say it. It ships. on yellow, a 3D wooden joint and the install command" width="720"></a>
<br><em><a href="https://leorsousa05.github.io/mortise/">The Mortise website</a>, built with Mortise.</em>
</div>

For a host without PHP, such as GitHub Pages, run `vendor/bin/mortise build --static` and publish `dist/public/`. Pages with forms or `dynamic;` need PHP. The website in [`site/`](https://github.com/leorsousa05/mortise/tree/main/site) is built this way.

## One file, one component

```
<Server>
  prop string $name;

  function clientData(): array
  {
      return ['name' => $this->name];
  }
</Server>

<div>
  <h2>{$name}</h2>
  <button type="button">Say hello</button>
  <output></output>
</div>

<style> h2 { color: #d97706; } </style>

<Client>
export function mount(el, { data, on }) {
  on('click', 'button', () => {
    el.querySelector('output').textContent = `Hello, ${data.name}`;
  });
}
</Client>
```

Save it as `src/components/Hello.mor` and use it as `<Hello name="Ana" />`. CSS stays inside the component, and the script loads only on pages that use it.

## Live components

A component whose screen follows its state, written in a small language that looks like JavaScript. PHP renders the first view, so the content is in the HTML. `mortise test` drives it without a browser, and `mortise check` clicks and types in it at random. See [the reference](https://github.com/leorsousa05/mortise/blob/main/packages/framework/ai/LIVE.md).

```
<Live>
  state count = 0;
</Live>

<button on:click={count += 1}>Clicked {count} times</button>
```

Live components can hold others (values go down as attributes, `emit` sends news up) and share values across a page with `shared`, or keep them between visits with `saved`. `<Image>`, plain and `<Client>` components and `<slot />` work inside them, where PHP can print them. `fetch` reads a JSON file of the site, with loading, error and `retry`.

## What you get

| | |
| --- | --- |
| **Pages** | Routes from file names, layouts, components with typed props, slots |
| **Forms** | Cross-site and spam protection, `\Mortise\save()` with CSV export, `\Mortise\mail()` through PHPMailer, and tests that fill and send them |
| **SEO** | `sitemap.xml`, `robots.txt`, `llms.txt`, canonical and share tags, breadcrumbs, `article()`, `product()`, `faq()`, `localBusiness()` |
| **Browser** | Islands that load on demand, shared files in `src/client/`, a small shared `store`; island runtime under 3 KB gzip. A page with live components also loads about 8 KB gzip of shared script, plus about 1.5 KB where one uses `fetch` and a module for each component |
| **Speed** | Static pages served without starting PHP, `<Image>` with WebP copies and lazy loading |
| **Agents** | One language reference, a [website-building skill](skills/mortise-website/SKILL.md) for any agent, `check --json` with a fix for each problem |

## Commands

| Command | What it does |
| --- | --- |
| `mortise init` | Puts the starter site in the project, keeping files you have |
| `mortise dev` | Serves the site, recompiles on change and reloads the browser |
| `mortise check` | Renders every page, tries live components and reports problems (`--json`) |
| `mortise test` | Runs `tests/*.test` on pages, their forms and live components (`--json`) |
| `mortise render /about` | Prints one page and its problems; `--post name=value` sends its form (`--json`) |
| `mortise context` | Prints the pages, layouts, components and classes of the site as JSON, for agents |
| `mortise guide live` | Prints one topic of the reference; without a topic, lists them |
| `mortise build` | Writes `dist/` (`--json`); `--static` writes plain files for hosts without PHP |
| `mortise make:page about` | New page |
| `mortise make:component Card` | New component |
| `mortise list` | Components and their props (`--json`) |
| `mortise sync` | Updates the docs for agents in your project |
| `mortise export orders` | Prints what `\Mortise\save()` kept as CSV |
| `mortise upgrade` | Moves a 0.9 project to the `src/` layout (`--dry-run` shows the plan) |

Run them as `vendor/bin/mortise`.

## Upgrading to 0.11

Run `composer require mortise/framework:^0.11`, `vendor/bin/mortise sync` and `vendor/bin/mortise check`. Two things change on an existing site:

- Forms with `method="post"` get spam protection: a hidden field named `mortise_extra` and 20 posts per 10 minutes per visitor. `'spam'` in `config/site.php` changes the number, or `false` turns it off. Behind a CDN or proxy that hides visitor addresses, all visitors share one limit: raise it.
- A site that sends mail with `\Mortise\mail()` needs `composer require phpmailer/phpmailer`, a `config/mail.php` (see the [language reference](https://github.com/leorsousa05/mortise/blob/main/packages/framework/ai/LANGUAGE.md)) and `/config/mail.php` in `.gitignore`. Sending through a real mail server has not been tested yet: send yourself a message first.

## Upgrading to 0.10

Your code moves into `src/`, and the guides into `docs/mortise/`. Commit or copy the project and stop `mortise dev`, then:

```bash
composer require mortise/framework:^0.10
vendor/bin/mortise upgrade --dry-run
vendor/bin/mortise upgrade
vendor/bin/mortise check
```

`upgrade` moves the folders and rewrites `__DIR__ . '/../storage'` in `app/` to `\Mortise\root('storage')`. It lists every other path it cannot be sure of: fix those before you publish. On your host, keep `private/storage/`.

## Upgrading to 0.9

Run `composer require mortise/framework:^0.9` and `vendor/bin/mortise sync`. `floor` is now the name of a function in `<Live>`: rename an action or value with that name.

## Upgrading to 0.8

Run `composer require mortise/framework:^0.8` and `vendor/bin/mortise sync`. `retry` is now a reserved word in `<Live>`: rename an action or value with that name.

## Upgrading to 0.7

The blocks are now written `<Server>` and `<Client>`. In your site, rename them in every `.mor` file by hand (`sync` never edits your files), rename any component called `Server`, `Live` or `Client`, then run `composer require mortise/framework:^0.7` and `vendor/bin/mortise sync`.

## Deploying

Run `composer install --no-dev`, since `build` copies all of `vendor/`, dev packages included. Then run `check` and `build`, and `composer install` to get your dev packages back. Upload the content of `dist/public/` to the web root and put `dist/private/` beside it, not inside it. On later uploads, keep `private/storage/` on the host: it holds what visitors sent, so deleting or replacing `private/` loses it. The host needs PHP 8.3+ and Apache 2.4 with `mod_rewrite` and `.htaccess` allowed. `<Image>` needs the GD extension where you build.

## Speed

Measured by `packages/framework/bench/run.sh` on the starter site (PHP 8.3, OPcache, Apache in Docker, AMD Ryzen 5 5500):

| What | Result | Target |
| --- | --- | --- |
| Static page, median server time | 1.0 ms | under 10 ms |
| Dynamic page, median server time | 1.6 ms | under 30 ms |
| Island runtime | 2.7 KB gzip | under 3 KB |
| JavaScript on a page without islands | 0 | 0 |
| Lighthouse mobile performance | 100 | 95 or more |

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

The browser side of live components is tested separately and needs Node and PHP on your machine: in `packages/framework/tests/js`, run `npm install` once, then `node --test`.

## Working on Mortise

| Path | Contents |
| --- | --- |
| `packages/framework` | The compiler, command line, docs for agents and tests |
| `packages/skeleton` | The starter site that `mortise init` copies |
| `site` | The website of Mortise, published with GitHub Pages |

`composer.json` at the root is what Packagist reads: push a tag such as `v0.1.0` to release. To try a change on a site before that, in the site:

```bash
composer config repositories.local path /path/to/mortise/packages/framework
composer require mortise/framework:@dev
```
