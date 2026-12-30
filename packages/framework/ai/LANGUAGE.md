# Mortise: the language

A site is pages, layouts and components in `.mor` files, rendered by PHP. Pages are static HTML by default; JavaScript is sent only for components that ask for it.

## Layout of a project

| Path | What is in it |
| --- | --- |
| `pages/` | One file per page. The path is the URL. |
| `layouts/` | The HTML around pages. `main.mor` is the default. |
| `components/` | Reusable parts, used by file name: `components/form/Field.mor` is `<Field>`. |
| `app/` | Plain PHP classes. After adding one, run `composer dump-autoload`. |
| `config/site.php` | `<?php return ['url' => 'https://example.com'];` |
| `public/` | Served as is: CSS, pictures, fonts. Hidden files are not published. |
| `dist/` | Written by `mortise build`. Never edit. |

## Commands

```bash
vendor/bin/mortise dev                     # http://127.0.0.1:8000, recompiles on change
vendor/bin/mortise check --json            # renders every page; [] means clean
vendor/bin/mortise build                   # writes dist/
vendor/bin/mortise make:page blog/[slug]   # a page that passes check
vendor/bin/mortise make:component Card
vendor/bin/mortise list --json             # components, their props and slots
vendor/bin/mortise sync                    # updates this file and the skills
```

A report is `{"code","file","line","message","fix"}`. Codes starting with `W` are warnings.

`check` runs what renders. A branch never taken, `submit()`, a component no page uses, and a page whose `paths()` returns nothing are compiled but not run: missing functions are still reported there, but a wrong method, class or argument is not. Try forms in `dev`.

## A file

Up to four parts. `<server>`, `<style>` and `<client>` must start at the beginning of a line. Put `<server>` first. The rest is markup.

```mor components/Card.mor
<server>
  prop string $title;
  prop ?string $note = null;
</server>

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

## `<server>`

Only these are allowed:

- `prop TYPE $name;` a value from outside. Without `= default` it is required.
- `state TYPE $name;` a value the file sets itself, usually in `load()`. Give a default or set it.
- `layout other;` uses `layouts/other.mor`. Pages only.
- `dynamic;` renders on each request. Pages only: a component on a dynamic page may call `request()`.
- `function name()` and `static function name()`. No `public` or `private`. No other statements, no `use`.

Inside functions, read and write `$this->name`. In markup, write `$name`. Strict types are on. Classes from `app/` are used by their full name. Superglobals (`$_GET` and the rest) are refused: use `request()`.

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
- Inline `<script>` is refused. Use `<client>`, or a file in `public/`.

### Passing props

Quoted text is for `string` props. Anything else needs `{}`: `count={3}`, `items={$list}`. A bare attribute passes `true` to a `bool` prop. A component takes only its declared props (plus `client` on islands); it does not pass `class` through.

```mor pages/services.mor
<server>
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
</server>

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

`pages/index.mor` is `/`, `pages/about.mor` is `/about`, `pages/blog/index.mor` is `/blog`. `[name]` in a file or folder name matches one URL segment and fills the prop of that name (`string` or `int`). Names are letters, numbers, `_` and `-`. `pages/404.mor` is the not-found page. `/about/` redirects to `/about`.

A static page with `[name]` must list its values in `paths()`:

```mor pages/blog/[slug].mor
<server>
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
</server>

<h1>{$heading}</h1>
```

Call `notFound()` for a missing record, and `redirect('/path')` to send the visitor elsewhere (`redirect($url, external: true)` for another site). Both only on dynamic pages or in `submit()`.

## Static and dynamic

Static pages are rendered once, by `build`. They cannot call `request()`. Content changes need a new build.

Add `dynamic;` for a page that depends on the request. A dynamic page with `[name]` also needs `static function sample(): array`, one example set of values, so `check` can render it.

```mor pages/search.mor
<server>
  dynamic;

  function head(Head $head): void
  {
      $head->title('Search');
      $head->meta('robots', 'noindex');
  }
</server>

<form action="/search"><input name="q" value={request()->param('q')} aria-label="Search"><button>Search</button></form>
```

`request()->param('q')` reads the query, `request()->input('email')` a posted field. Both always return a string.

## Head and SEO

Every page needs a title and a description (`check` enforces it; a `noindex` page needs only the title). Never write `<title>` in markup. Set it in `head()`:

```php
$head->title('…');
$head->description('…');
$head->canonical('https://example.com/about');
$head->meta('og:image', 'https://example.com/share.jpg');
$head->link('preload', '/font.woff2');          // stylesheet and preload: same site only
$head->jsonLd(['@context' => 'https://schema.org', '@type' => 'LocalBusiness', 'name' => '…']);
```

A page beats a component, and a component beats the layout. JSON-LD entries add up. The layout must have `<head></head>`: the tags go inside it.

The build writes `sitemap.xml` (static pages, without `noindex` ones; dynamic pages are not listed) and `robots.txt`. A file of the same name in `public/` wins.

## Layouts

A layout is a file with `<slot />` where the page goes. A page hands it values with `function layoutProps(): array { return ['section' => 'Blog']; }`, and the layout declares `prop string $section = '';`.

## Forms

A page with `function submit(Request $request)` accepts a `method="post"` form. It works on static pages too. Cross-site posts are refused automatically; there is no token to add. `submit()` must end with `redirect()` or `invalid()`: do not give it a return type. Sending mail, saving data and spam protection are your code, in `app/`.

```mor pages/contact.mor
<server>
  function submit(Request $request)
  {
      if (!filter_var($request->input('email'), FILTER_VALIDATE_EMAIL)) {
          invalid(['email' => 'Enter a valid email address.']);
      }
      // Send or save the message here.
      redirect('/thanks');
  }

  function head(Head $head): void
  {
      $head->title('Contact us');
      $head->description('Send us a message.');
  }
</server>

<h1>Contact</h1>
<form method="post">
  <label>Email <input type="email" name="email" value={$old['email'] ?? ''} required></label>
  {#if isset($errors['email'])}<p role="alert">{$errors['email']}</p>{/if}
  <button>Send</button>
</form>
```

```mor pages/thanks.mor
<server>
  function head(Head $head): void
  {
      $head->title('Thank you');
      $head->meta('robots', 'noindex');
  }
</server>

<h1>Thank you</h1>
```

`invalid()` shows the page again with `$errors` and `$old`. A form in a layout or component needs `action="/contact"`.

## Images

```mor components/Hero.mor
<server>
  prop string $title;
</server>

<header>
  <Image src="/photo.svg" alt="The shop front" loading="eager" />
  <h1>{$title}</h1>
</header>
```

`<Image>` takes `src` (a file in `public/`, written from the root with a leading `/`), `alt` (required, `""` for decoration), `sizes`, `class` and `loading` (`lazy` by default; `eager` for the main picture). JPEG, PNG and WebP get smaller WebP copies, width and height (needs PHP GD). For other addresses use `<img>` with `alt`.

## CSS

`<style>` applies only to the elements written in that file, not to child components or `{@html}` content. What you put in a component's slot is styled by your file, not by the component. Styles for the whole site go in `public/`, linked from the layout. `@import` is refused. `@keyframes` names are shared by the whole site, so make them unique.

## Islands (JavaScript in the browser)

A component with `<client>` is an island. Its markup needs exactly one HTML element around it. `<client>` is one plain ES module, served as written (no build step, no npm packages), and must export `mount`; it may export `destroy(el)`.

```mor components/Counter.mor
<server>
  prop int $start = 0;

  function clientData(): array
  {
      return ['count' => $this->start];
  }
</server>

<div>
  <button type="button">Add one</button>
  <output>{$start}</output>
</div>

<client>
export function mount(el, { data, state, on }) {
  const counter = state({ count: data.count }, (s) => {
    el.querySelector('output').textContent = s.count;
  });
  on('click', 'button', () => counter.count++);
}
</client>
```

```mor pages/counter.mor
<server>
  function head(Head $head): void
  {
      $head->title('Counter');
      $head->description('A small island.');
  }
</server>

<Counter start={5} client="load" />
```

- `el` is the element. `data` is what `clientData()` returned, and nothing else of the component reaches the browser.
- `state(object, onChange)` calls `onChange` after each assignment.
- `on(event, selector, (event, match) => …)` listens inside the island.
- `client="load"`, `"idle"` or `"visible"` (default) says when it starts.
- Treat `data` as untrusted: never put it into `innerHTML`. If you print visitor HTML with `{@html}`, the sanitizer must remove `data-island`, `data-when` and `data-props`.
