# Live components

A component whose screen follows its state. PHP renders the first view, so the content is in the HTML; a small module then keeps it up to date in the browser. Use it for counters, search and filtering, tabs, carts. Use plain `<Server>` markup for everything that does not change, and `<Client>` for maps, charts and what this language cannot express.

## A counter

```mor components/Tally.mor
<Server>
  prop int $start = 0;
</Server>

<Live>
  fromServer start: number;
  state count = 0;
  computed total = start + count;
  action add(n) = count += n;
</Live>

<div>
  <p>Total: {total}</p>
  <button on:click={add(1)}>Add one</button>
  <button on:click={count = 0} disabled={count == 0}>Reset</button>
</div>
```

```mor pages/tally.mor
<Server>
  function head(Head $head): void { $head->title('Tally counter'); $head->description('Count things up, one click at a time.'); }
</Server>

<h1>Tally counter</h1>
<Tally start={5} client="load" />
```

## The block

`<Live>` is in a file in `components/`, beside optional `<Server>` and `<style>`. The markup has exactly one element around it. `client="load"`, `"idle"` or `"visible"` (the default) says when it starts. Declarations end with `;`.

| Declaration | Meaning |
| --- | --- |
| `fromServer products: [{id: number, name: text}];` | A prop the browser may read. **Only the fields named here are sent**: leave out what visitors must not see |
| `state search = '';` | A value that changes |
| `state cart: [{id: number, qty: number}] = [];` | An empty list needs its shape |
| `computed found = …;` | Calculated from the others, and kept up to date |
| `action add(p) = cart = addItem(cart, p);` | One change, named |

Shapes are `number`, `text`, `bool`, `[shape]` and `{name: shape}`.

## The language

It looks like JavaScript and is not: write names without `$`, and only what is listed here.

- Values: numbers, `'text'`, `true`, `false`, `null`, `[1, 2]`, `{id: 1, qty: 2}`.
- `+ - * / %`, `== != < <= > >=`, `&& || !`, `??`, `a ? b : c`, `item.name`, `list[0]`, `list.length`.
- Functions: `length`, `filter(list, x => …)`, `map`, `find`, `some`, `every`, `sum(list, x => …)`, `sort(list, x => …)`, `slice(list, from, to)`, `includes(list or text, what)`, `join(list, ', ')`, `toLowerCase`, `toUpperCase`, `trim`, `round`, `min`, `max`, `formatMoney(value, 'EUR')`, `formatNumber(value, 2)`, `addItem(list, item)`, `removeItem(list, item)`, `updateItem(list, item, {qty: 2})`. `a.f(x)` is `f(a, x)`.
- No loops, functions of your own, DOM or network.
- A condition is true or false: `count > 0`, not `count`.
- State changes only in events and actions, with `=`, `+=`, `-=`; several are separated by `;`.

## Markup

| Write | Meaning |
| --- | --- |
| `{total}` | Text, escaped. `{@html}` is not allowed |
| `class="tab {open ? 'on' : ''}"`, `href={url}`, `hidden={…}`, `disabled={…}` | Attributes follow the state |
| `on:click={count += 1}` | An event. Also `on:submit.prevent`, `on:keydown.enter` |
| `bind:value={search}` | A text or number field, `<textarea>` or `<select>`, both ways |
| `bind:checked={gift}` | A checkbox, both ways. Also a field of a row: `bind:checked={task.done}` |
| `{#if open}<p>…</p>{:else if …}<p>…</p>{:else}<p>…</p>{/if}` | One element per branch. What is left out is not in the page, so search engines miss it: to only hide, use `hidden={…}` |
| `{#each found as p (p.id)}<li>…</li>{/each}` | A list. The brackets hold what tells rows apart; one element is repeated |

## A list that filters

```mor components/ProductSearch.mor
<Server>
  prop array $products;
</Server>

<Live>
  fromServer products: [{id: number, name: text, price: number}];
  state search = '';
  computed found = products.filter(p => toLowerCase(p.name).includes(toLowerCase(search)));
</Live>

<div>
  <label>Search <input type="search" bind:value={search}></label>
  <p>{length(found)} found</p>
  <ul>
    {#each found as p (p.id)}<li>{p.name}: {formatMoney(p.price, 'EUR')}</li>{/each}
  </ul>
</div>
```

```mor pages/products.mor
<Server>
  state array $products;

  function load(): void { $this->products = [['id' => 1, 'name' => 'Pen', 'price' => 2.5]]; }
  function head(Head $head): void { $head->title('Products'); $head->description('Search what the shop sells, by name.'); }
</Server>

<h1>Products</h1>
<ProductSearch products={$products} client="load" />
```

## A form that sends

The form posts to the page's `submit()` as usual (see LANGUAGE.md); the component only makes it nicer to fill in. Give the fields a `name` and the form `method="post"` and an `action`. `old` and `errors` are reserved names, so pass them on under others. A disabled button stops bad input in the browser only: `submit()` checks it again. The first view is printed disabled too and stays so without JavaScript: when visitors must be able to send without it, leave `disabled` out and let `submit()` answer.

```mor components/Signup.mor
<Server>
  prop array $sent = [];
  prop array $wrong = [];
</Server>

<Live>
  fromServer sent: {email: text}, wrong: {email: text};
  state email = sent.email ?? '';
  state news = false;
</Live>

<form method="post" action="/signup">
  <label>Email <input type="email" name="email" bind:value={email}></label>
  <p role="alert" hidden={wrong.email == null}>{wrong.email}</p>
  <label><input type="checkbox" name="news" bind:checked={news}> Send me news</label>
  {#if news}<p>One letter a month.</p>{/if}
  <button disabled={trim(email) == ''}>Sign up</button>
</form>
```

```mor pages/signup.mor
<Server>
  function submit(Request $request)
  {
      if (!str_contains($request->input('email'), '@')) {
          invalid(['email' => 'Write your email address']);
      }
      redirect('/signup');
  }

  function head(Head $head): void { $head->title('Sign up'); $head->description('Get the letter with what is new.'); }
</Server>

<h1>Sign up</h1>
<Signup sent={$old} wrong={$errors} client="load" />
```

## Write, not

| Write | Not |
| --- | --- |
| `{count}` | `{$count}` |
| `on:click={add(p)}` | `onclick="…"` |
| `round(x)` | `Math.round(x)` |
| `formatNumber(x, 2)` | `x.toFixed(2)` |
| `products.filter(p => p.stock > 0)` | a `for` loop |
| `{#if count > 0}` | `{#if count}` |
| `bind:checked={gift}` | `checked={gift}` with `on:change` |
| `count > 0 ? 'yes' : 'no'` | printing `true` or a list |

Not in live components yet: other components, `<slot />`, `<Image>`.

## Testing

Tests are in `tests/*.test`. `vendor/bin/mortise test` runs them without a browser; `--json` gives the report.

```
test "adding raises the total"
  render <Tally start={5} />
  click "Add one"
  expect text "Total: 6"
  expect no text "Total: 5"

test "searching filters"
  render <ProductSearch products={[{id: 1, name: 'Pen', price: 2}]} />
  type "zzz" into "Search"
  expect text "0 found"
```

`click` takes the button, link or checkbox with that text, label or `aria-label`; `type` takes the field with that label, `aria-label` or placeholder. `expect disabled "Sign up"` and `expect enabled "Sign up"` look at a button or checkbox. Sending a form runs no `submit()`: try that with `vendor/bin/mortise render /signup --post email=x`.

`vendor/bin/mortise check` also clicks and types at random in every live component. When that breaks one (E036), the report ends with the shortest test that does it. For this it runs each live component's `load()` once, with made-up values such as `'item 1'`: keep `load()` to reading.
