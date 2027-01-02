# Live components: design and plan

Status: approved 2027-01-01. Items marked **(call)** were filled in by Claude and not yet discussed.

## Why

Mortise sites should rank well in search and answer engines, look good, and be written by AI agents with people barely touching the code. Interactive parts should be as easy to write as in the well-known frontend frameworks, without giving up ready-made HTML.

## Goals

- A component declares its state, and the screen follows it.
- PHP renders the first view, so the content is in the HTML.
- Agents write one small language and no DOM code.
- `check` catches mistakes and every error says how to fix it.
- JavaScript is sent only to pages that use it.

## Not goals

- Server-run components (state and actions in PHP). Decided to do them later, with their own design.
- Better SEO and design checks and starter templates have their own design, done after stage 3.
- npm packages, a bundler, TypeScript, client-side routing, a virtual DOM.
- Later, not in this design: transitions, state in the address, accent-aware sorting.

## It has failed if

- An agent needs knowledge that is not in `LANGUAGE.md` or the error messages.
- PHP and JavaScript show different results for the same state.
- A site without live components gets bigger or behaves differently.

## Approaches considered

| Approach | Trade-off | |
| --- | --- | --- |
| One small expression language, compiled to PHP and JavaScript | Only supports what we define | **Chosen** |
| Translate PHP to JavaScript | Familiar, but text, numbers and arrays behave differently | Rejected |
| Write each expression twice | Easy to build, the two drift apart | Rejected |

## Names

Use the name an AI already knows from JavaScript, and make it say what it does.

- Blocks and components are capitalized: `<Server>`, `<Live>`, `<Client>`, `<ProductList>`. `<style>` stays, being plain HTML **(call)**.
- Values and helpers are camelCase: `cartTotal`, `formatMoney`.
- This renames today's `<server>` and `<client>`, so existing sites must change. The old spelling is an error that names the new one, and a component cannot be called `Server`, `Live` or `Client` **(call)**.

## A live component

```mor
<Server>
  prop array $products;
</Server>

<Live>
  fromServer products: [{id: number, name: text, price: number}];
  state search = '';
  computed found = products.filter(p => toLowerCase(p.name).includes(toLowerCase(search)));
</Live>

<div>
  <input bind:value={search} aria-label="Search products">
  <p>{length(found)} found</p>
  <ul>
    {#each found as p (p.id)}<li>{p.name}: {formatMoney(p.price, 'EUR')}</li>{/each}
  </ul>
</div>
```

```mor
<ProductSearch products={$products} client="load" />
```

- A component with `<Live>` is live. It has one root element, like an island, and `client="load"`, `"idle"` or `"visible"` **(call)**.
- `fromServer` names the props the browser may read, **and the fields inside them**. PHP sends only those fields to the visitor, so a cost price or an email left out stays on the server **(call)**.
- The same declared shape (`number`, `text`, `bool`, lists, records) is required for `shared`, `fetch` and empty lists. Saved and loaded data is checked against it **(call)**.
- Inside a live component the markup uses this language (`{search}`), not PHP (`{$search}`). Mixing them up is an error that names the fix.
- A component has `<Live>` or `<Client>`, not both **(call)**.

## The language

- Looks like JavaScript. Values: text, numbers, true/false, `null`, lists, records.
- Operators: `+ - * / %`, comparisons (`==` is strict), `&& || !`, `??`, `a ? b : c`, `a.b`, `a[i]`, records such as `{id: p.id, qty: 1}`, and `x => expression` inside helpers. `a.f(x)` means `f(a, x)`.
- Helpers, a fixed set: `length`, `filter`, `map`, `find`, `some`, `every`, `sum`, `sort`, `slice`, `includes`, `join`, `toLowerCase`, `toUpperCase`, `trim`, `round`, `min`, `max`, `formatMoney`, `formatNumber`, `retry`, `addItem`, `removeItem`, `updateItem` **(call)**.
- No loops, classes, functions of your own, DOM access or network calls.
- Common JavaScript habits work: `===`, `!==` and `list.length`. Any other unsupported one is an error that gives the fix, never a silent `null`.
- A change used in several places gets a name: `action add(p) = cart = addItem(cart, p);`, then `on:click={add(p)}`. An action only changes state.
- Expressions only calculate. State changes only in event handlers, with `=`, `+=`, `-=`, several separated by `;`. A field of a keyed list item can be assigned (`item.qty += 1`).
- Types come from the declared shapes and initial values, so `check` can reject `'a' * 2`. Text with `+` joins; mixing text and numbers is allowed only toward text **(call)**.
- A value that is missing reads as `null` and prints nothing, in both languages. `a.b` reads only the value's own fields.
- Conditions must be true or false: `if count` is an error, write `count > 0` **(call)**.

## Markup

| Write | Meaning |
| --- | --- |
| `{expr}` | Text, always escaped. `{@html}` is refused. |
| `class={…}`, `disabled={…}`, `hidden={…}` | Attributes follow state. The current rules for URLs and refused attributes apply. |
| `on:click={count += 1}` | Event. `on:submit.prevent`, `on:keydown.enter` **(call)**. |
| A form that sends data | Posts to the page's `submit()` as today; `disabled={!valid}` on the button stops bad input. |
| `bind:value={name}`, `bind:checked={ok}` | Two-way form field. |
| `{#if}`, `{:else if}`, `{:else}` | As today. |
| `{#each list as item (item.id)}` | The key in brackets is required when the list can change. |

Content hidden by `{#if}` is not in the HTML, so search engines do not see it. `hidden={…}` keeps it there. `check` warns when a heading or long text sits behind an `{#if}` that starts false.

What a visitor types before the component starts is read into its state, not overwritten. The browser applies the same URL and refused-attribute rules as PHP.

## Components together

- Props go down and update when the parent's state changes. Each level declares the prop in `<Server>`, names it in `fromServer` and passes it on (`<Row item={item} />`).
- Props are read-only in the child: assigning to one is an error that says to `emit` instead **(call)**.
- For values needed far down the tree, use `shared`. There is no separate context feature, so there is one way to do it **(call)**.
- Events go up: the child runs `emit('picked', id)`, the parent writes `on:picked={chosen = event}`.
- A live component may contain live components and plain ones. A plain one is rendered once by PHP, so passing it a value that can change is an error.
- Inside an `{#if}` or `{#each}` that can change, only live components without server `load()` or state are allowed: no plain components, `<Image>` or slots, because PHP cannot render what the browser adds later **(call)**.
- For pictures in a filtered list, loop over the whole list from the server and hide rows with `hidden={…}`: every `<Image>` is then rendered by PHP and seen by search engines. The error for `<Image>` in a changing list shows this **(call)**.
- The outermost live component starts all those inside it, so `client=` is refused on nested ones **(call)**.
- Slot content is rendered once by PHP **(call)**.
- What PHP prints once also takes only values that cannot change. A `{#each}` over a `fromServer` list is not a changing one, so pictures and plain components may stand in it. Islands keep their own `client=`.

## Islands and failures

- A `<Client>` island may sit inside a live component, outside its changing blocks, and follows it through `shared` **(call)**. Maps, charts, timers and focus go there instead of effects, refs or lifecycle hooks.
- Menus and dialogs use `<details>`, `popover` and `<dialog>`, documented in `LANGUAGE.md`.
- If one live component fails, its ready-made HTML stays and the others keep running. `mortise dev` names the `.mor` file and line.

## Shared state and data

```
shared cart: [{id: number, qty: number}] = [];
fetch prices: [{id: number, price: number}] from '/prices.json';
```

- `shared` is one value for all live components on a page, built on today's `store()`, so islands can read it too. Declaring it twice with different shapes or first values is an error. The runtime wraps lists and single values for `store()`, which holds only records **(call)**. `saved` is the same, kept between visits with `persist`; a page empties it from a `<Client>` block.
- `fetch` reads a JSON file in `public/` **(call)**. Pages cannot answer JSON. Its code is a file of its own, under 1.5 KB compressed, that only components with a `fetch` load. The value is `null` while loading and after a failure. The address may use state; a changed address cancels the older request, a late reply is ignored, and `retry(prices)` asks again **(call)**. It gives `prices`, `prices.loading` and `prices.error`. PHP renders the loading view, so content that matters for search belongs in props, not in `fetch`.

## Testing (ideas borrowed from the Blood language)

```
test "adding raises the total"
  render <Cart />
  click "Add"
  expect text "€12.00"
```

- `mortise test` runs such tests without a browser. The syntax is a sketch; the plan fixes it **(call)**.
- A test says what `fetch` returns, failures included.
- `check` clicks and types at random in every live component and reports what breaks or differs between PHP and JavaScript.
- Every failure prints a command that replays it, with the shortest steps that still fail.
- `mortise guide <topic>` prints one part of the reference.

## How it works

- The compiler parses the language into a tree and writes two things: PHP for the first render, and one JavaScript module per component that updates exactly the places that depend on each value.
- PHP marks those places in the HTML so the module can find them.
- A small runtime, in its own file so that island-only sites do not grow, handles starting, events and updates. Target: under 4 KB compressed **(call)**. With `shared` it is about 8 KB, which is the limit the test now holds it to.
- Live markup is parsed and written separately, leaving today's PHP path as it is. Rows and branches added in the browser are built from templates in the module.
- No `eval`, and values never reach `innerHTML`. The marks in the HTML are reserved names, and `{@html}` sanitizers must strip them.
- On a site in a subfolder, the runtime adds the folder to addresses, including those in `fetch`.
- Works with `build --static`. No secret key, no server calls.
- `<Client>` islands stay for maps, charts and anything else the language cannot express.

## Risk: two languages giving different answers

Accented text, decimals, division by zero, sorting and money differ between PHP and JavaScript. Every operator and helper goes through matching functions: all numbers are decimals, text is counted by character, and number printing and rounding are fixed rules. Sorting is by character code at first, so "É" comes after "Z"; accent-aware sorting is later. Case changes use a table shipped with Mortise. `formatMoney` uses a small table keyed by the site's `language`. Each helper has cases that run in both and must match. CI already has PHP and Node. No new required PHP extension **(call)**.

## Build stages

Each stage is its own pull request, tested and usable before the next starts.

| Stage | What you get | Done when |
| --- | --- | --- |
| 0. Names | `<Server>` and `<Client>` replace the lowercase blocks, in the compiler, starter site, website, docs and skills | Existing tests pass with the new spelling |
| 1. Language | Parser, type check, PHP and JavaScript output | The same cases give the same results in both |
| 2. First live component | `<Live>`, `fromServer`, `state`, `computed`, text and attributes, events and actions, runtime, `bind:value`, `{#each}` with keys, `mortise test`, `mortise guide` | A counter works in a browser and `--static` |
| **Checkpoint** | An AI agent builds a counter and a filtered list from the docs alone | It succeeds; if not, the language changes before more is built |
| 3. Forms and lists | `bind:checked`, forms, `{#if}`, random testing with replay | A searchable list and a validated form work |
| Then | SEO, answer-engine, accessibility and design checks, and starter templates (own design) | |
| 4. Components together | Props, `emit`, `shared`, islands inside | A cart across several components works |
| 5. Data | `fetch`, faked in tests | Loading, error and retry work |

Every stage ships its `LANGUAGE.md` section, its error messages, `context` support and a task in `bench/agent` that an agent must finish from the docs alone.

## Left to the builder

Names of internal classes, the form of the HTML markers, the update algorithm for lists, and error codes.
