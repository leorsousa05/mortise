# Live components

A component whose screen follows its state. PHP renders the first view, so the content is in the HTML; a small module then keeps it up to date in the browser. Use it for counters, search and filtering, tabs, carts. Use plain `<Server>` markup for everything that does not change, and `<Client>` for maps, charts and what this language cannot express.

## A counter

```mor src/components/Tally.mor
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

```mor src/pages/tally.mor
<Server>
  function head(Head $head): void { $head->title('Tally counter'); $head->description('Count things up, one click at a time.'); }
</Server>

<h1>Tally counter</h1>
<Tally start={5} client="load" />
```

## The block

`<Live>` is in a file in `src/components/`, beside optional `<Server>` and `<style>`. The markup has exactly one element around it. `client="load"`, `"idle"` or `"visible"` (the default) says when it starts. Declarations end with `;`.

| Declaration | Meaning |
| --- | --- |
| `fromServer products: [{id: number, name: text}];` | A prop the browser may read. **Only the fields named here are sent**: leave out what visitors must not see |
| `state search = '';` | A value that changes |
| `state cart: [{id: number, qty: number}] = [];` | An empty list needs its shape |
| `shared cart: [{id: number, qty: number}] = [];` | One value for every live component on the page (see below) |
| `saved order: [{id: number, qty: number}] = [];` | Like `shared`, and kept in the browser between visits (see below) |
| `fetch stock: [{id: number, left: number}] from '/stock.json';` | A JSON file of this site, read in the browser (see below) |
| `computed found = …;` | Calculated from the others, and kept up to date |
| `action add(p) = cart = addItem(cart, p);` | One change, named. With nothing to pass, `action toggle = open = !open;`, called as `toggle()` |

Shapes are `number`, `text`, `bool`, `[shape]` and `{name: shape}`.

## The language

It looks like JavaScript and is not: write names without `$`, and only what is listed here.

- Values: numbers, `'text'`, `true`, `false`, `null`, `[1, 2]`, `{id: 1, qty: 2}`.
- `+ - * / %`, `== != < <= > >=`, `&& || !`, `??`, `a ? b : c`, `item.name`, `list[0]`, `list.length`.
- Functions: `length`, `filter(list, x => …)`, `map`, `find`, `some`, `every`, `sum(list, x => …)`, `sort(list, x => …)`, `slice(list, from, to)`, `includes(list or text, what)`, `join(list, ', ')`, `toLowerCase`, `toUpperCase`, `trim`, `round` (halves away from zero), `floor` (down), `min`, `max`, `formatMoney(value, 'EUR')`, `formatNumber(value, 2)`, `addItem(list, item)`, `removeItem(list, item)`, `updateItem(list, item, {qty: 2})`. `a.f(x)` is `f(a, x)`.
- No loops, functions of your own or DOM, and no network but `fetch`.
- A condition is true or false: `count > 0`, not `count`.
- State changes only in events and actions, with `=`, `+=`, `-=`; several are separated by `;`.

## Markup

| Write | Meaning |
| --- | --- |
| `{total}` | Text, escaped. `{@html}` is not allowed |
| `class="tab {open ? 'on' : ''}"`, `href={url}`, `hidden={…}`, `disabled={…}` | Attributes follow the state |
| `on:click={count += 1}` | An event. Also `on:submit.prevent`, `on:keydown.enter` |
| `bind:value={search}` | A text or number field, `<textarea>` or `<select>`, both ways. The `<option>`s are fixed, or loop over a `fromServer` list: `{#each bikes as b (b.id)}<option value={b.id}>{b.name}</option>{/each}`. They cannot follow state |
| `bind:checked={gift}` | A checkbox, both ways. Also a field of a row: `bind:checked={task.done}` |
| `<input type="checkbox" value="bell" bind:group={picked}>` | Ticking puts the value in a list of texts or numbers, unticking takes it out. Also `value={job.id}` |
| `{#if open}<p>…</p>{:else if …}<p>…</p>{:else}<p>…</p>{/if}` | One element per branch. What is left out is not in the page, so search engines miss it: to only hide, use `hidden={…}` |
| `{#each found as p (p.id)}<li>…</li>{/each}` | A list. The brackets hold what tells rows apart; one element is repeated |

## A list that filters

```mor src/components/ProductSearch.mor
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

```mor src/pages/products.mor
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

```mor src/components/Signup.mor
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

```mor src/pages/signup.mor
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

## Pictures, plain components and islands inside

`<Image>`, a component without `<Live>`, a component with `<Client>` and `<slot />` work inside a live component. PHP prints them once and the browser leaves them as they are, so:

- What you pass them cannot change: a `fromServer` value or fixed text, not state, `shared` or `computed` from them.
- They cannot stand where the browser adds rows or branches. Loop over the **whole** `fromServer` list and hide rows with `hidden={…}`, as below; search engines then see every picture.
- No `on:` or `bind:` on them: put it on an element around them.
- In a `{#each}` or `{#if}`, a plain component or slot goes inside an element; `<Image>` can stand alone.
- An island keeps its `client=`, and follows the component through `shared` and `store()`.

```mor src/components/Badge.mor
<Server>
  prop string $label;
</Server>

<small>{$label}</small>
```

```mor src/components/Gallery.mor
<Server>
  prop array $pictures;
</Server>

<Live>
  fromServer pictures: [{id: number, name: text, src: text}];
  state query = '';
</Live>

<div>
  <label>Search <input type="search" bind:value={query}></label>
  <ul>
    {#each pictures as p (p.id)}<li hidden={!toLowerCase(p.name).includes(toLowerCase(query))}>
      <Image src={p.src} alt={p.name} />
      <Badge label={p.name} />
    </li>{/each}
  </ul>
</div>
```

```mor src/pages/gallery.mor
<Server>
  function head(Head $head): void { $head->title('Gallery'); $head->description('Our pictures, with search.'); }
</Server>

<h1>Gallery</h1>
<Gallery pictures={[['id' => 1, 'name' => 'Rye', 'src' => '/photo.svg']]} client="load" />
```

`mortise test` shows what PHP prints, but runs no island, and slots are empty there.

## Components inside components

A live component can use others, also in `{#each}` and `{#if}`. Values go down as attributes, news comes up with `emit`.

```mor src/components/SnackRow.mor
<Server>
  prop array $snack;
</Server>

<Live>
  fromServer snack: {id: number, name: text, price: number};
  state count = 0;
</Live>

<li>
  {snack.name}: {count}
  <button on:click={count += 1; emit('added', snack.price)}>Add {snack.name}</button>
</li>
```

```mor src/components/SnackList.mor
<Server>
  prop array $snacks;
</Server>

<Live>
  fromServer snacks: [{id: number, name: text, price: number}];
  state total = 0;
</Live>

<div>
  <ul>
    {#each snacks as s (s.id)}<SnackRow snack={s} on:added={total += event} />{/each}
  </ul>
  <p>Total: {formatMoney(total, 'EUR')}</p>
</div>
```

```mor src/pages/snacks.mor
<Server>
  function head(Head $head): void { $head->title('Snacks'); $head->description('Pick snacks and see the total.'); }
</Server>

<h1>Snacks</h1>
<SnackList snacks={[['id' => 1, 'name' => 'Nuts', 'price' => 4]]} client="load" />
```

- Only the outermost component has `client=`; it starts the ones inside.
- The child names what it takes in `fromServer`. The value follows the parent's; the child cannot change it, and a list or record arrives as a copy. To change the parent, `emit('name', value)`: the parent hears it with `on:name={…}`, where `event` is the value. It goes one level up.
- Inside `{#each}` and `{#if}` pass every `fromServer` name, and use a child with no state or functions in `<Server>`: new rows are made in the browser.
- Each child keeps its own state, by the key of its row.

## Shared values

Components that are not inside one another, such as a buy button and a cart, share a value by declaring it the same way. Change it in events and actions as you change state.

```mor src/components/BuyBread.mor
<Live>
  shared basket: [{id: number, name: text}] = [];
  action add(name) = basket = addItem(basket, {id: length(basket) + 1, name: name});
</Live>

<div><button on:click={add('Rye')}>Buy rye</button></div>
```

```mor src/components/Basket.mor
<Live>
  shared basket: [{id: number, name: text}] = [];
</Live>

<div>
  <p>{length(basket)} in the basket</p>
  <ul>{#each basket as item (item.id)}<li>{item.name}</li>{/each}</ul>
</div>
```

```mor src/pages/bakery.mor
<Server>
  function head(Head $head): void { $head->title('Bakery'); $head->description('Buy bread and see your basket.'); }
</Server>

<h1>Bakery</h1>
<BuyBread client="load" />
<Basket client="load" />
```

- The shape is required, the first value is fixed, and every file that declares a name says both the same.
- It starts again on each page load. To keep it, declare it `saved`.
- A `<Client>` island reads it with `store('basket', {value: []})`, and finds it under `value`.
- PHP shows the first value: what search engines must see belongs in props.

## Saved values

`saved` is a `shared` value that the browser keeps between visits, such as a cart: it survives a reload and a form that comes back with an error. Copy this pattern whole.

```mor src/components/OrderForm.mor
<Server>
  prop array $breads;
</Server>

<Live>
  fromServer breads: [{id: number, name: text, price: number}];
  saved order: [{id: number, qty: number}] = [];
  computed total = sum(order, r => (r.qty > 0 ? r.qty : 0) * (find(breads, b => b.id == r.id).price ?? 0));
  action add(id) = order = find(order, r => r.id == id) == null ? addItem(order, {id: id, qty: 1}) : order;
</Live>

<div>
  {#each breads as b (b.id)}<button on:click={add(b.id)}>Add {b.name}</button>{/each}
  <form method="post" action="/order">
    {#each order as r (r.id)}<p>
      <label>{find(breads, b => b.id == r.id).name ?? 'No longer sold'} <input type="number" name="qty_{r.id}" required min="1" max="99" step="1" bind:value={r.qty}></label>
      <button type="button" on:click={order = removeItem(order, r)}>Remove</button>
    </p>{/each}
    <p>Total: {formatMoney(total, 'EUR')}</p>
    <button disabled={length(order) == 0}>Order</button>
  </form>
</div>
```

```mor src/pages/order.mor
<Server>
  state array $breads;

  function load(): void { $this->breads = [['id' => 1, 'name' => 'Rye', 'price' => 4]]; }

  function submit(Request $request)
  {
      $any = false;
      foreach ($this->breads as $bread) {
          $qty = $request->input('qty_' . $bread['id']);
          if ($qty === '') {
              continue;
          }
          if (!ctype_digit($qty) || (int) $qty < 1 || (int) $qty > 99) {
              invalid(['order' => 'Write a whole number from 1 to 99']);
          }
          $any = true;
      }
      if (!$any) {
          invalid(['order' => 'Your order is empty']);
      }
      redirect('/order/thanks');
  }

  function head(Head $head): void { $head->title('Order bread'); $head->description('Order bread ahead.'); }
</Server>

<h1>Order bread</h1>
<p role="alert">{$errors['order'] ?? ''}</p>
<OrderForm breads={$breads} client="load" />
```

Nothing else can empty a saved value after the order, so the page that follows does it. Anyone who opens that page empties the cart, so link to it from nowhere else:

```mor src/components/ForgetOrder.mor
<span hidden></span>

<Client>
  export function mount(el, { store }) {
    store('order', { value: [] }, undefined, { persist: true }).value = [];
  }
</Client>
```

```mor src/pages/order/thanks.mor
<Server>
  function head(Head $head): void { $head->title('Thank you'); $head->description('Your order arrived.'); $head->meta('robots', 'noindex'); }
</Server>

<h1>Thank you</h1>
<ForgetOrder client="load" />
```

- Save ids and quantities only. Look names and prices up in a `fromServer` list, so old prices never come back.
- The visitor can change what is saved: `submit()` checks every field again.
- Put quantity fields inside the `<form>`, with `required min="1" max="99" step="1"`, so the browser blocks a bad order.
- Ids in a saved list must never repeat, or the list stops updating on every visit.
- Adding or retyping a field drops what visitors had saved. Removing one does not: the old field stays in the copy.
- PHP shows the first value until the script runs, and `mortise test` cannot reload a page.
- A `<Client>` block using the same name passes `{ persist: true }` and keeps the value under `value`. With two tabs open, the last change wins.

## Fetched data

`fetch` reads a JSON file in `public/` after the page is open, for what changes without a new build, such as stock. It says what the file holds, and gives three values: `stock`, `stock.loading` and `stock.error`.

```mor src/components/Stock.mor
<Live>
  fetch stock: [{bread: text, left: number}] from '/stock.json';
  computed loaves = sum(stock, s => s.left);
</Live>

<div>
  {#if stock.loading}<p>Looking in the shop…</p>{/if}
  {#if stock.error}<p>We could not look. <button on:click={retry(stock)}>Try again</button></p>{/if}
  <ul>
    {#each stock as s (s.bread)}<li>{s.bread}: {s.left}</li>{/each}
  </ul>
  {#if !stock.loading && !stock.error}<p>{loaves} loaves left</p>{/if}
</div>
```

```mor src/pages/stock.mor
<Server>
  function head(Head $head): void { $head->title('Bread left today'); $head->description('What is still on the shelf.'); }
</Server>

<h1>Bread left today</h1>
<Stock client="load" />
```

- The value is `null` while it loads, after a failure and when its address is `null`. `length`, `sum` and `{#each}` take that as empty, so look at `.loading` and `.error` before saying there is nothing.
- The address may follow `state`, `shared` and `fromServer`: `from id == null ? null : '/stock/' + id + '.json'`. A new address starts over, and a late reply is ignored. Nothing is encoded, so build it from ids, never from typed text.
- The file holds what the shape says, or it is an error; fields you leave out are dropped. **The whole file is public**, also those.
- Search engines and visitors without JavaScript see only the loading view: content that matters goes in a prop.
- PHP cannot print what is fetched: no `<Image>`, plain component or `<Client>` block shows it. Handed to a live component, give a value to use until it arrives: `rows={stock ?? []}`.
- `check` opens the file of a fixed address and compares it with the shape. A test answers with `reply`:

```
test "stock arrives after a failure"
  render <Stock />
  expect text "Looking"
  reply "/stock.json" with error
  click "Try again"
  reply "/stock.json" with [{bread: 'Rye', left: 3}]
  expect text "3 loaves left"
```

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

A second `render` in a test puts a component beside the first, sharing values as on a page:

```
test "buying fills the basket"
  render <BuyBread />
  render <Basket />
  click "Buy rye"
  expect text "1 in the basket"
```

`click` takes the button, link or checkbox with that text, label or `aria-label`; `type` takes the field with that label, `aria-label` or placeholder. `expect disabled "Sign up"` and `expect enabled "Sign up"` look at a button or checkbox. In a component test, sending a form runs no `submit()`: test the page.

A page test starts with `visit` and runs the real `submit()` with an empty `\Mortise\root('storage')` of its own; no mail is sent. Browser checks such as `required` are skipped, so that yours are tested.

```
test "a message is saved and the owner told"
  visit "/contact"
  type "ana@example.com" into "Email"
  click "Send"
  expect at "/thanks"
  expect saved "messages" with "ana@example.com"
  expect mail to "owner@example.com" with "ana@example.com"
```

`vendor/bin/mortise check` also clicks and types at random in every live component. When that breaks one (E036), the report ends with the shortest test that does it. For this it runs each live component's `load()`, also that of the ones inside and again when it fails, and the `head()` of those inside, with made-up values such as `'item 1'`: keep both to reading.
