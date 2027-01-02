# Mortise: the language

A site is pages, layouts and components in `.mor` files, rendered by PHP. Pages are static HTML by default; JavaScript is sent only for components that ask for it. To design or publish a site, read `docs/mortise/website/SKILL.md`.

## Layout of a project

| Path | What is in it |
| --- | --- |
| `src/pages/` | One file per page. The path is the URL. |
| `src/layouts/` | The HTML around pages. `main.mor` is the default. |
| `src/components/` | Reusable parts, used by file name: `src/components/form/Field.mor` is `<Field>`. |
| `src/app/` | Plain PHP classes only, one per file, found by name, case included: `src/app/Orders.php` is `\Orders`, `src/app/Shop/Cart.php` is `\Shop\Cart`. Never use visitor text as a class name. |
| `src/client/` | JavaScript that islands share. Plain ES modules, served as written; the import name has no `src/`. |
| `config/site.php` | `<?php return ['url' => 'https://example.com', 'name' => 'Shop', 'language' => 'en', 'image' => '/share.jpg', 'logo' => '/logo.png'];` Only `url` is required; `image` (for shared links) and `logo` are files in `public/`. |
| `public/` | Served as is: CSS, pictures, fonts. Hidden files are not published. |
| `data/` | Files `src/app/` reads; each upload replaces them. Write visitors' data to `\Mortise\root('storage/orders.jsonl')`, after `mkdir()`; never build such a path from `__DIR__`. |
| `dist/` | Written by `mortise build`. Never edit. |

## Commands

```bash
vendor/bin/mortise dev                     # http://127.0.0.1:8000, reloads the browser on change
vendor/bin/mortise check --json            # renders every page and tries live components; [] means nothing to report
vendor/bin/mortise render /contact --post name=Ann  # status and HTML, no server; --post really runs submit()
vendor/bin/mortise context                 # start here: pages, components, src/app/ classes, files, as JSON
vendor/bin/mortise build                   # writes dist/
vendor/bin/mortise build --static          # plain files, no PHP on the host; no dynamic; or submit(); url may have a path
vendor/bin/mortise make:page blog/[slug]   # a page that passes check
vendor/bin/mortise make:component Card
vendor/bin/mortise list --json             # components, their props and slots
vendor/bin/mortise sync                    # updates this file, LIVE.md and the skills
vendor/bin/mortise test                    # runs tests/*.test: pages, forms, live components
vendor/bin/mortise export orders           # CSV of what \Mortise\save('orders', …) kept
vendor/bin/mortise guide live              # one part of the reference; no topic lists them
```

A report is `{"code","file","line","message","fix"}`. Codes starting with `W` are warnings. `check` renders every page and also reads what did not run (`submit()`, untaken branches) for names that do not exist: variables without `$`, `$this->` members, classes, `Class::method()`, `$request->` and `$head->` methods. A function that nothing calls and is not a hook is an error. It parses `<Client>` and `src/client/` when Node is installed. It does not run that code: a wrong argument or a wrong method on your own object shows only when run, so try pages and forms with `render`.

## A file

`<Server>`, `<style>`, `<Live>` and `<Client>` start at the beginning of a line; `<Server>` goes first and the rest is markup. A component cannot be named `Server`, `Live` or `Client`. **A screen that follows state (counter, search, cart) is a `<Live>` component: read [LIVE.md](LIVE.md).**

```mor src/components/Card.mor
<Server>
  prop string $title;
  prop ?string $note = null;
</Server>

<article class="card">
  <h2>{$title}</h2>
  {#if $note}<p class="note">{$note}</p>{/if}
  <slot><p>Nothing to say yet.</p></slot>
  <slot name="footer" />
</article>

<style>
.card { border: 1px solid #ccc; padding: 1rem; }
h2 { margin-top: 0; }
</style>
```

## `<Server>`

Only these are allowed:

- `prop TYPE $name;` a value from outside. Without `= default` it is required.
- `state TYPE $name;` a value the file sets itself, usually in `load()`. Give a default or set it.
- `layout other;` uses `src/layouts/other.mor`. Pages only.
- `dynamic;` renders on each request. Pages only: a component on a dynamic page may call `request()`.
- `function name()` and `static function name()`. No `public` or `private`. No other statements, no `use`.

Inside functions, read and write `$this->name`. In markup, write `$name`. Strict types are on. Classes from `src/app/` are used by their full name. Superglobals (`$_GET` and the rest) are refused: use `request()`.

Reserved names: `this`, `client`, `slot`, `errors`, `old`, `render`, and anything starting with `__`.

Order for one request: props are set, `load()`, `submit()` (form posts only), `head()`, then the markup. The page runs first, its layout after.

## Markup

| Write | Meaning |
| --- | --- |
| `{$x}` | Any one PHP expression, escaped. `null` prints nothing. A `bool` or array is an error. |
| `{@html $x}` | Not escaped. Only for HTML you trust or have sanitized. |
| `{#if $a} … {:else if $b} … {:else} … {/if}` | Condition. |
| `{#each $items as $item} … {/each}` | Loop. Also `as $key => $item`. The names must be new. |
| `<Card title="Hi" />` | A component. |
| `<slot />`, `<slot name="x">fallback</slot>` | Where the caller's content goes. |

Markup may use props, state, loop variables and `$this`. Pages also have `$errors` and `$old`. Any other variable is an error. Close every tag (void elements such as `<br>` and `<img>` need no closer).

### Attributes

- Values need quotes or `{}`: `href="/a"`, `href={$url}`, `class="btn {$kind}"`.
- `true` prints the bare name; `false` and `null` remove the attribute. `aria-*` print `"true"` or `"false"`.
- URLs may be relative, `http`, `https`, `mailto` or `tel`. Another scheme (`javascript:`, `data:`, `sms:`) is an error when written out, and becomes `#` when it comes from `{}`.
- `{}` is refused in `style`, `srcset`, `srcdoc`, `on…` handlers, `<script src>` and stylesheet or preload `href`.
- Inline `<script>` is refused. Use `<Client>`, or a file in `public/`.

### Passing props

Quoted text is for `string` props. Anything else needs `{}`: `count={3}`, `items={$list}`. A bare attribute passes `true` to a `bool` prop. A component takes only its declared props (plus `client` on islands); it does not pass `class` through.

```mor src/pages/services.mor
<Server>
  state array $services;

  function load(): void
  {
      $this->services = [['name' => 'Repair', 'price' => 40], ['name' => 'Fitting', 'price' => 90]];
  }

  function head(Head $head): void
  {
      $head->title('Services and prices');
      $head->description('What we do and what it costs.');
  }
</Server>

<h1>Services</h1>
{#each $services as $service}
  <Card title={$service['name']} note={$service['price'] > 50 ? 'By appointment' : null}>
    <p>From {$service['price']} euros.</p>
    <template slot="footer"><a href="/contact">Book</a></template>
  </Card>
{/each}
```

## Not this

These are habits from other template languages; all are errors.

| Wrong | Right |
| --- | --- |
| `{:elseif $a}` | `{:else if $a}` |
| `{#each $x as $v}…{:else}…{/each}` | `{#if $x}{#each …}{/each}{:else}…{/if}` |
| `{#each $x as $v, $i}` | `{#each $x as $i => $v}` |
| A literal `{` in text or `<pre>` | `&#123;` |
| `{` in an attribute, as in `x-data="{ open: false }"` | An island |
| `class="btn {$isOn}"` with a `bool` | `class="btn {$isOn ? 'on' : ''}"` |
| `<script type="application/ld+json">` | `$head->jsonLd([...])` |
| `<style scoped>`, `:global()`, `:deep()` | `<style>`; site-wide CSS in `public/` |
| `<Image width="…">` | `width` comes from the file |
| `[post-slug].mor` | `[postSlug].mor` or `[slug].mor` |
| `paths()` values such as `v1.2` or `two words` | Letters, numbers, `_` and `-` only |
| `export default function mount` | `export function mount` |

## Pages and URLs

`src/pages/index.mor` is `/`, `src/pages/about.mor` is `/about`, `src/pages/blog/index.mor` is `/blog`. `[name]` in a file or folder name matches one URL segment and fills the prop of that name (`string` or `int`). Names are letters, numbers, `_` and `-`. `src/pages/404.mor` is the not-found page. `/about/` redirects to `/about`.

A static page with `[name]` must list its values in `paths()`:

```mor src/pages/blog/[slug].mor
<Server>
  prop string $slug;
  state string $heading;

  static function paths(): array
  {
      return [['slug' => 'hello'], ['slug' => 'news']];
  }

  function load(): void
  {
      $this->heading = ucfirst($this->slug);
  }

  function head(Head $head): void
  {
      $head->title($this->heading);
      $head->description("A post called {$this->slug}.");
  }
</Server>

<h1>{$heading}</h1>
```

Call `notFound()` for a missing record, and `redirect('/path')` to send the visitor elsewhere (`redirect($url, external: true)` for another site). Both only on dynamic pages or in `submit()`.

## Static and dynamic

Static pages are rendered once, by `build`. They cannot call `request()`. Content changes need a new build.

Add `dynamic;` for a page that depends on the request. A dynamic page with `[name]` also needs `static function sample(): array`, one example set of values, so `check` can render it.

```mor src/pages/search.mor
<Server>
  dynamic;

  function head(Head $head): void
  {
      $head->title('Search');
      $head->meta('robots', 'noindex');
  }
</Server>

<form action="/search"><input name="q" value={request()->param('q')} aria-label="Search"><button>Search</button></form>
```

`request()->param('q')` reads the query, `request()->input('email')` a posted field, `request()->ip()` the visitor's address (behind a proxy or CDN it is the proxy's, shared by everyone: do not limit by it there). All return a string.

## Head and SEO

Every page needs a title and a description of its own (`check` enforces it; a `noindex` page needs only the title). Set them in `head()`. Never write `<title>`, a canonical link or `og:` tags in markup: they are added for you, and yours would be a second copy.

Added to every page that is not `noindex`: the canonical link and the share tags, from the title, description, `name` and `image`. The home page describes the site. Pages below it get breadcrumbs, naming the pages above that exist. `<html lang="…">` in the layout must match `language`. A new site reports one warning, W003, until it has a share picture: ask the user for one, never make it up.

Your own call wins over what is added:

```php
$head->canonical('/other-page');                  // for a copy of another page
$head->meta('og:image', '/photo.jpg');            // a file in public/, or a full https:// address
$head->meta('robots', 'noindex');                 // no canonical, share tags or sitemap entry
$head->breadcrumbs(['Home' => '/', 'Blog' => '/blog', 'This post' => '/blog/post']);
$head->link('preload', '/font.woff2');            // stylesheet and preload: same site only
$head->jsonLd(['@context' => 'https://schema.org', '@type' => 'Event', 'name' => '…']);   // types without a helper
```

`canonical()` and `og:image` accept other sites: do not pass them what a visitor sends.

Structured data has helpers. A wrong value is reported (E024); on a live page it is logged and that block left out. Never invent a fact: ask.

| Call | Arguments |
| --- | --- |
| `$head->article(...)` | `author`, `published`; `modified`, `image` |
| `$head->product(...)` | `price`, `currency`; `name` (else the title), `availability`, `brand`, `image` |
| `$head->faq(...)` | `['question' => 'answer']`; the page must show each question |
| `$head->localBusiness(...)` | `street`, `city`; `postalCode`, `country`, `phone`, `hours`, `type` |

Arguments after the semicolon are optional. Dates are `'2026-03-01'` or `'2026-03-01T09:30+00:00'` (not a database's `'2026-03-01 09:30:00'`). `price` is a number such as `4.5`; `currency` a code such as `'EUR'`; `availability` one of `InStock OutOfStock PreOrder BackOrder PreSale SoldOut Discontinued InStoreOnly OnlineOnly LimitedAvailability MadeToOrder Reserved`. `hours` is `'Mo-Fr 07:00-16:00'` or a list of those. `type` is a schema.org name such as `'Bakery'`. Text goes in quotes, `postalCode` too. `localBusiness` needs `name` in `config/site.php`; leave out what you do not know.

```mor src/pages/rye-bread.mor
<Server>
  state array $questions;

  function load()
  {
      $this->questions = ['Is it baked daily?' => 'Yes, every morning.'];
  }

  function head(Head $head): void
  {
      $head->title('Rye bread');
      $head->description('A dark rye loaf, baked every morning.');
      $head->product(price: 4.5, currency: 'EUR', availability: 'InStock');
      $head->faq($this->questions);
  }
</Server>

<h1>Rye bread</h1>
{#each $this->questions as $question => $answer}
  <h2>{$question}</h2>
  <p>{$answer}</p>
{/each}
```

```mor src/pages/news.mor
<Server>
  function head(Head $head): void
  {
      $head->title('Our new oven');
      $head->description('What changes now that we have a second oven.');
      $head->article(author: 'Ana Silva', published: '2026-03-01');
  }
</Server>

<h1>Our new oven</h1>
```

```mor src/pages/visit.mor
<Server>
  function head(Head $head): void
  {
      $head->title('Visit us');
      $head->description('Where the bakery is and when it is open.');
      $head->localBusiness(street: 'Example Street 1', city: 'Porto', postalCode: '4000-001', country: 'PT', hours: 'Mo-Sa 07:00-16:00', type: 'Bakery');
  }
</Server>

<h1>Visit us</h1>
```

A page beats a component, and a component beats the layout. `faq` and `jsonLd` entries add up; a `jsonLd` entry replaces the added one of the same `@type`, and `localBusiness` replaces the site's `Organization` on its own page only, so call it on the home page too. The layout must have `<head></head>`: the tags go inside it.

The build writes `sitemap.xml` and `robots.txt`, and `llms.txt` when the site has a name (a list of the pages for AI tools: a proposal that major search engines have not committed to). Only static pages without `noindex` are listed. A file of the same name in `public/` wins.

## Layouts

A layout is a file with `<slot />` where the page goes. A page hands it values with `function layoutProps(): array { return ['section' => 'Blog']; }`, and the layout declares `prop string $section = '';`.

## Forms

A page with `function submit(Request $request)` accepts a `method="post"` form. It works on static pages too. Cross-site posts are refused automatically; there is no token to add. `submit()` must end with `redirect()` or `invalid()`: do not give it a return type.

Save first, then tell the owner: `\Mortise\save('messages', [...])` adds a dated line to `storage/messages.jsonl`. `\Mortise\mail($to, $subject, $text, replyTo: $email)` returns false and logs when it cannot send. It sends only on a built site, with PHPMailer (`composer require phpmailer/phpmailer`) and a `config/mail.php` returning `host`, `username`, `password` and optionally `port`, `from`: ask the user for them, never make them up, and keep that file out of git. In `dev` and in tests, mail goes to `storage/outbox.jsonl`. Spam protection is built in: a hidden field stops robots, and one address may post 20 times in ten minutes. `'spam' => 50` or `false` in `config/site.php` changes that; raise it behind a CDN or proxy that hides visitor addresses, since they then share one limit.

```mor src/pages/contact.mor
<Server>
  function submit(Request $request)
  {
      if (!filter_var($request->input('email'), FILTER_VALIDATE_EMAIL)) {
          invalid(['email' => 'Enter a valid email address.']);
      }
      $email = $request->input('email');
      \Mortise\save('messages', ['email' => $email]);
      \Mortise\mail('owner@example.com', 'New message', "From $email", replyTo: $email);
      redirect('/thanks');
  }

  function head(Head $head): void
  {
      $head->title('Contact us');
      $head->description('Send us a message.');
  }
</Server>

<h1>Contact</h1>
<form method="post">
  <label>Email <input type="email" name="email" value={$old['email'] ?? ''} required></label>
  {#if isset($errors['email'])}<p role="alert">{$errors['email']}</p>{/if}
  <button>Send</button>
</form>
```

```mor src/pages/thanks.mor
<Server>
  function head(Head $head): void { $head->title('Thank you'); $head->meta('robots', 'noindex'); }
</Server>
<h1>Thank you</h1>
```

`invalid()` shows the page again with `$errors` and `$old`; a second argument sets the status (422; `429` for too many tries). A form in a layout or component needs `action="/contact"`. Test every form with a page test (`visit "/contact"`, see Testing in `LIVE.md`).

## Images

```mor src/components/Hero.mor
<Server>
  prop string $title;
</Server>

<header>
  <Image src="/photo.svg" alt="The shop front" loading="eager" />
  <h1>{$title}</h1>
</header>
```

`<Image>` takes `src` (a file in `public/`, written from the root with a leading `/`), `alt` (required, `""` for decoration), `sizes`, `class` and `loading` (`lazy` by default; `eager` for the main picture). JPEG, PNG and WebP get smaller WebP copies, width and height (needs PHP GD). For other addresses use `<img>` with `alt`.

## CSS

`<style>` applies only to the elements written in that file, not to child components or `{@html}` content. What you put in a component's slot is styled by your file, not by the component. Styles for the whole site go in `public/`, linked from the layout. `@import` is refused, and so are `//` comments. The `<body>` and `<html>` belong to the layout: style them there or in `public/`, not in a page or component. `@keyframes` names are shared by the whole site, so make them unique.

## Islands (JavaScript in the browser)

A component with `<Client>` is an island. Its markup needs exactly one HTML element around it. `<Client>` is one plain ES module, served as written (no build step, no npm packages), and must export `mount`; it may export `destroy(el)`.

```mor src/components/Counter.mor
<Server>
  prop int $start = 0;

  function clientData(): array
  {
      return ['count' => $this->start];
  }
</Server>

<div>
  <button type="button">Add one</button>
  <output>{$start}</output>
</div>

<Client>
export function mount(el, { data, state, on }) {
  const counter = state({ count: data.count }, (s) => {
    el.querySelector('output').textContent = s.count;
  });
  on('click', 'button', () => counter.count++);
}
</Client>
```

```mor src/pages/counter.mor
<Server>
  function head(Head $head): void
  {
      $head->title('Counter');
      $head->description('A small island.');
  }
</Server>

<Counter start={5} client="load" />
```

- `el` is the element. `data` is what `clientData()` returned, and nothing else of the component reaches the browser.
- `state(object, onChange)` calls `onChange` after each assignment.
- `on(event, selector, (event, match) => …)` listens inside the island.
- Shared code is in `src/client/`: `src/client/money.js` is imported with `import { price } from 'client/money.js'`, always that full name, never `./`. Needs Safari 16.4; a strict Content-Security-Policy must allow the inline import map, and `connect-src 'self'` for a live `fetch`.
- `store(name, initial, onChange, { persist: true })` is one object for every island of the page. `onChange(object)` runs at once, then after each change (top-level keys only). A saved copy replaces the initial value, so read a key with a fallback. `persist` keeps it in `localStorage`: pass it in every island that uses the store, and treat what it holds as visitor input.
- `client="load"`, `"idle"` or `"visible"` (default) says when it starts.
- Treat `data` as untrusted: never put it into `innerHTML`. If you print visitor HTML with `{@html}`, the sanitizer must remove `data-island`, `data-when`, `data-props`, `data-m`, `data-live` and comments.
