# Live Components Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Components whose screen follows their state, written by AI agents in one small language.

**Architecture:** A `<Live>` block and its markup compile to PHP (first render) and to a JavaScript module. The module is started by today's island runtime and imports a separate live runtime, so `resources/runtime.js` and island-only sites do not change.

**Tech Stack:** PHP 8.3, PHPUnit 12, plain ES modules, `node --test` with jsdom.

**Spec:** [live-components-design.md](live-components-design.md)

## Global Constraints

- PHP 8.3 or newer. No new required PHP extension, no third-party runtime dependency, no bundler.
- No `eval`; values never reach `innerHTML`.
- A site without live components gets no new JavaScript.
- Works with `build --static`, also under a URL path.
- Blocks are `<Server>`, `<Live>`, `<Client>`, `<style>`. Names are camelCase, components PascalCase.
- Every error has a code and a fix that names what to write.
- CI passes on Linux (PHP 8.3, 8.5) and Windows (8.3).
- One pull request per stage. Commit locally per task; show the diff and wait for approval before pushing.

## How not to go wrong

1. A stage starts only after the previous one is merged.
2. Every task starts with a failing test.
3. PHP and JavaScript share one file of cases (`tests/fixtures/live-cases.json`). A helper without cases there does not ship.
4. Stop at the checkpoint. Stages 3 to 5 get their detailed tasks only after it, because the language may change.

## Review Focus

1. Private fields: a record with `cost` or `email` must not appear anywhere in the HTML when the shape leaves it out (test in Task 6).
2. Hostile text: `</script>`, `"><img onerror=…>` and `javascript:` in data stay text and unsafe addresses become `#`, on first render and after updates (Tasks 6, 7).
3. Numbers: `0.1 + 0.2`, `-2.5` rounded, division by zero and very large values print the same in both (Task 4).
4. A visitor clicks before the module has loaded: nothing breaks, and the ready HTML stays (Task 7).
5. A module throws: only that component stops; its HTML stays (Task 7).

## File Structure

| Path | Job |
| --- | --- |
| `src/Live/Parser.php`, `src/Live/Node/*.php` | Text to tree, for expressions and the `<Live>` block |
| `src/Live/Shape.php`, `src/Live/Types.php` | Declared shapes, type check, field filtering |
| `src/Live/ToPhp.php`, `src/Live/ToJs.php` | Tree to code |
| `src/Live/Ops.php`, `resources/live/ops.js` | Operators and helpers, same names in both |
| `src/Live/Emitter.php` | Markup to PHP and to the module |
| `resources/live/runtime.js` | State, updates and events in the browser |
| `src/Cli/TestRunner.php`, `src/Cli/Guide.php` | `mortise test`, `mortise guide` |

Paths below are under `packages/framework/` unless they start at the root.

---

## Stage 0: capitalized blocks (release 0.7.0)

### Task 1: The compiler reads `<Server>` and `<Client>`

**Files:** Modify `src/Compiler/BlockSplitter.php`, `ComponentMap.php`, `Compiler.php`, `ServerBlock.php`, `Emitter.php`, `MarkupParser.php`, `src/Code.php`, `src/Cli/Project.php`, `src/Runtime/Component.php`, `functions.php`. Test `tests/BlockSplitterTest.php`, `tests/ComponentTest.php`.

**Produces:** `Blocks->server` and `->client` keep their property names; only the tags change.

- [ ] Add failing tests:

```php
public function testTheOldSpellingNamesTheNewOne(): void
{
    $this->expectExceptionMessage('<server> is now written <Server>');
    BlockSplitter::split("<server>\n</server>\n<p></p>", 'pages/a.mor');
}

public function testReadsTheCapitalizedBlocks(): void
{
    $blocks = BlockSplitter::split("<Server>\nprop int \$a;\n</Server>\n<p></p>\n<Client>\nexport function mount() {}\n</Client>", 'components/A.mor');
    $this->assertStringContainsString('prop int', $blocks->server);
    $this->assertStringContainsString('mount', $blocks->client);
}
```

- [ ] Add a test that `components/Server.mor`, `Live.mor` and `Client.mor` are refused with "is a block name".
- [ ] Run `vendor/bin/phpunit --filter "BlockSplitter|Component"`. Expected: the new tests fail.
- [ ] Change the splitter, including `closingServer()`, which compares the token text with `Server`. Old opening tags at the start of a line are errors, checked on the masked markup (comments and attributes blanked), so `<client` inside an attribute stays allowed. Update every message in `src/`.
- [ ] Run the same command. Expected: new tests pass.

### Task 2: Rename everywhere else

**Files:** Modify every file listed by `git grep -lE "</?(server|client)>" -- . ':!docs'`: tests, `ai/LANGUAGE.md`, `README.md`, `packages/skeleton/`, `site/`, `skills/`, `bench/`.

- [ ] Replace `<server>`, `</server>`, `<client>`, `</client>` with the capitalized forms. Keep the two tests of Task 1 that write the old spelling.
- [ ] Also change the `(?:server|client)` pattern in `site/app/Site.php`, which highlights code and would stop without an error.
- [ ] Check by hand: `git grep -nE "&lt;/?(server|client)" site` for escaped examples on the website.
- [ ] Run the full suite and `cd tests/js && node --test`. Expected: only the failures that also happen on `main` on this machine; none in CI.
- [ ] Add an "Upgrade" note to `README.md`: rename the two tags by hand (`sync` never edits a site's `.mor` files), rename any component called `Server`, `Live` or `Client`, then `vendor/bin/mortise sync`.
- [ ] Commit: `feat!: write the blocks as <Server> and <Client>`.

---

## Stage 1: the language

### Task 3: Parser

**Files:** Create `src/Live/Parser.php`, `src/Live/Node/`. Test `tests/LiveParserTest.php`.

**Produces:**
- `Parser::expression(string $code, string $file, int $line): Node`
- `Parser::statements(string $code, string $file, int $line): array` of `Assign(Node target, string op, Node value)`
- `Parser::block(string $code, string $file, int $line): LiveBlock` with `fromServer` (name to Shape), `state`, `computed`, `actions`, in source order.
- `Shape::parse()` for `number text bool`, `[shape]`, `{name: shape}`, in `src/Live/Shape.php`, since `block()` returns shapes.

- [ ] Failing tests: operator precedence (`1 + 2 * 3` is `add(1, mul(2, 3))`), `a.f(x)` equals `f(a, x)`, `===` equals `==`, `list.length` equals `length(list)`, lambdas, records.
- [ ] Failing tests for errors, each asserting the code and the fix: `for (…)`, `function`, `=>` with a block body, `new`, `Math.round(x)` ("write round(x)"), `x.toFixed(2)` ("write formatNumber(x, 2)"), `$count` ("write count"), assignment inside `{…}`.
- [ ] Implement a hand-written tokenizer and precedence parser. Add the new error codes to `src/Code.php`.
- [ ] `vendor/bin/phpunit --filter LiveParser` passes. Commit.

### Task 4: Meaning, in both languages

**Files:** Create `src/Live/Ops.php`, `ToPhp.php`, `ToJs.php`, `resources/live/ops.js`, `tests/fixtures/live-cases.json`, `tests/js/compile.php`, `tests/js/parity.test.js`. Test `tests/LiveOpsTest.php`.

**Produces:** `ToPhp::expression(Node): string`, `ToJs::expression(Node): string`, and `ToPhp::statements(array): string`, `ToJs::statements(array): string` for handlers and actions, both with cases. The site's `language` goes from `Builder::site()` through `Compiler` to both. Both call `Ops` / `ops` functions named `add sub mul div mod eq lt get length filter map find some every sum sort slice includes join toLowerCase toUpperCase trim round min max formatMoney formatNumber addItem removeItem updateItem`.

Rules: all numbers are floats; printing uses up to 15 significant digits with no trailing `.0`; `round` goes half away from zero; division by zero and arithmetic with `null` give `null`; `%` keeps the left sign; text length and slicing count code points; sorting is by code point; `a.b` reads own fields only; `==` compares lists and records by their content; `-0` prints `0`; large and tiny numbers have one exponent form; printing a bool or a list in `{…}` is a type error. Every printed value goes through `Ops` before `Escape`. `ToJs` writes record keys as `["__proto__"]` does, and prefixes names that are reserved words in JavaScript.

Case changes use a table shipped for PHP and JavaScript (no mbstring); code points come from `/u` patterns; `trim` removes a listed set of spaces. Cases include "É", "ß" and a no-break space. Safe-address cases (control characters, `java\nscript:`) are shared too, so the JavaScript copy of `Escape::safeUrl` cannot drift.

`formatMoney(value, currency)` follows the site's `language`: `en` "€1,234.50"; `pt-BR` "R$ 1.234,50"; `pt`, `de`, `es`, `fr`, `it` "1.234,50 €"; other languages as `en`. Symbols for USD, EUR, GBP, BRL; otherwise the code. The space is a no-break space.

- [ ] Write the cases file first, one object per case, at least one per function and one per rule:

```json
[
  { "code": "0.1 + 0.2", "values": {}, "expect": "0.3" },
  { "code": "round(0 - 2.5)", "values": {}, "expect": "-3" },
  { "code": "1 / 0", "values": {}, "expect": "" },
  { "code": "length('ação')", "values": {}, "expect": "4" },
  { "code": "item.constructor", "values": { "item": {} }, "expect": "" },
  { "code": "formatMoney(1234.5, 'EUR')", "values": {}, "language": "en", "expect": "€1,234.50" }
]
```

- [ ] `LiveOpsTest` evaluates `ToPhp` output for each case and compares the printed text. `parity.test.js` gets the JavaScript from `php compile.php` and does the same. Both fail.
- [ ] Implement until `vendor/bin/phpunit --filter LiveOps` and `node --test parity.test.js` pass. Commit.

### Task 5: Shapes and types

**Files:** Create `src/Live/Shape.php`, `Types.php`. Test `tests/LiveTypesTest.php`.

**Produces:** `Shape::pick(mixed $value): mixed`, which casts every number to float; `Types::check(LiveBlock $block): array` of diagnostics.

- [ ] Failing tests: `'a' * 2`, unknown name (suggests the closest), unknown field of a shaped record, non-boolean condition ("write count > 0"), assignment to a `fromServer` or `computed` value, `pick` dropping `cost` from `[{id: 1, cost: 9}]`, `pick` throwing on a wrong type.
- [ ] Implement. `vendor/bin/phpunit --filter LiveTypes` passes. Commit, open the stage pull request.

---

## Stage 2: the first live component

### Task 6: First render in PHP, and the module's address

**Files:** Create `src/Live/Emitter.php`. Modify `BlockSplitter.php` (`Live` block), `MarkupParser.php` (`parse($markup, $file, bool $live = false)` keeps braces as raw text), `Compiler.php`, `ComponentMap.php` and `Emitter.php` (a live component counts as an island, so `client=` is accepted), `src/Runtime/Component.php` (`data-props` comes from the picked values, not `clientData()`). Also create `src/Live/Module.php`. Test `tests/LiveRenderTest.php`.

**Consumes:** Tasks 3 to 5. **Produces:** the root carries the island attributes (`data-island`, `data-when`, `data-props` with picked values only); a changing text sits between `<!--m:N-->` and `<!--/m-->`; an element with changing attributes or events carries `data-m="N"`.

- [ ] Failing tests: a counter renders `0`; private fields are absent from the whole page; hostile text is escaped; `href={url}` with `javascript:` becomes `#`; `{@html}`, `on…=` attributes, `{#each}` (until Task 8b), `<Client>` with `<Live>` and two root elements are errors.
The address in `data-island` is a hash of the module's code, so `Module::code()` is written in this task; Task 7 makes it run.

- [ ] Failing tests: `{count}` inside `<textarea>` or `<title>` marks the element itself, never a comment, which would show as text; a nested component's marks stay inside it.
- [ ] Implement, reusing `Escape` and the attribute rules in `src/Compiler/Emitter.php`. Move those rules to a shared place rather than copying them.
- [ ] Add the reserved marker names to the `{@html}` note in `LANGUAGE.md`.
- [ ] `vendor/bin/phpunit --filter LiveRender` passes. Commit.

### Task 7: The browser side

**Files:** Create `resources/live/runtime.js`, `tests/js/live.test.js`. Modify `src/Live/Emitter.php` (module), `src/Build/Builder.php` (`writeScripts` writes `ops` and the live runtime only when a live component exists).

**Produces:** each module is `export function mount(el, { data })`, built on `component(el, { state, computed, bindings, events })` from the live runtime. Events: `on:name={…}` with `.prevent` and key names. Actions: `action add(p) = …;`.

- [ ] Failing jsdom tests on compiled output: a click updates only the marked places; `computed` follows state; `hidden`, `disabled` and `class` follow; hostile text stays text; a throwing component leaves its HTML and a second one still works; events and marks of a nested component are not touched by the outer one (skip nodes whose closest `[data-island]` is not `el`); an updated `href="/x"` keeps the site's folder.
- [ ] Failing PHP tests: a site without live components has no new files in `public/_mortise/`; under `build --static` with a URL path, imports and addresses keep the folder.
- [ ] Implement. No framework-wide diffing: each binding lists the names it reads and reruns when one changes.
- [ ] In `mortise dev`, a component that throws logs its `.mor` file and line to the console.
- [ ] Imports between modules are relative (`./`). A test fails if the live runtime with `ops` is over 4 KB compressed.
- [ ] Both suites pass. Try the counter in the browser pane with `mortise dev`. Commit.

### Task 8: `mortise test` and `mortise guide`

**Files:** Create `src/Cli/TestRunner.php`, `Guide.php`. Modify `bin/mortise`. Test `tests/TestRunnerTest.php`.

**Produces:** tests live in `tests/*.test`:

```
test "adding raises the count"
  render <Counter start={2} />
  click "Add one"
  expect text "3"
```

`click "…"` picks the button or link with that visible text; none or several is an error listing what exists. The runner keeps state in PHP, using the `ToPhp` output. `expect text` and `expect no text`. A failure prints file, line, the visible text and the command that reruns it. `--json` gives the usual report shape. Visible text comes from the compiled tree, not from ext-dom. `mortise guide <topic>` prints one section of the reference; each section has a short topic name, and with no topic the names are listed. `LANGUAGE.md` is already at the 400 lines `DocsTest` allows, so the live part is its own file, `ai/LIVE.md`, which `sync` copies too.

- [ ] Failing tests: a passing file, a failing expectation (exit 1), an unknown button, a syntax error with its line, `guide live` and an unknown topic. Add `test` and `guide` to the commands `DocsTest` knows.
- [ ] Implement. `vendor/bin/phpunit --filter TestRunner` passes. Commit.

### Task 9: Docs for agents, and the checkpoint

**Files:** Create `ai/LIVE.md` (with a Write / Not table); modify `ai/LANGUAGE.md` (a line pointing to it), `bench/agent/verify.mjs` (add `live-counter` and `live-list`, and let its loader follow imports), `src/Cli/Project.php` (`context` lists live components and their shapes), `skills/`. Create `bench/agent/tasks/live-counter.txt` and `live-list.txt`, like the existing ones.

- [ ] Every example in the new docs passes `DocsTest`.
- [ ] Commit and open the stage pull request.
- [ ] **Checkpoint:** after merging, run both bench tasks with a fresh agent that has only the project and its docs. The filter task may use `hidden={…}` over a fixed list. Record tries, errors hit and wrong guesses.
- [ ] Decide with the owner: continue, or change the language first.

---

## Before the checkpoint, part two

### Task 8b: `bind:value` and keyed `{#each}`

The checkpoint needs a filtered list, so these two come forward from stage 3. Runs after Task 8, before Task 9.

**Files:** Modify `src/Live/Emitter.php`, `Module.php`, `resources/live/runtime.js`, `src/Cli/TestRunner.php` (a `type "…" into "label"` step). Test `tests/LiveRenderTest.php`, `tests/js/live.test.js`.

- [ ] Failing tests: typing filters the list; text typed before the module starts is kept; rows keep their elements by key; a duplicate key is an error; hostile text in a new row stays text; `<Image>` and plain components inside `{#each}` are errors that show the `hidden` recipe.
- [ ] Implement. Rows added in the browser are built from a `<template>` in the module.
- [ ] Both suites pass. Commit.

## Stage 3: forms and lists

Written after the checkpoint, which passed with the language unchanged.

### Task 10: `{#if}`

- [x] One element per branch, true or false conditions. Rows and branches share one mechanism in the runtime; a branch that PHP rendered is taken over only if the state still picks it.
- [x] `check` warns (W006) when a heading or long text is behind an `{#if}` that a single state value starts as false.

### Task 11: checkboxes and forms

- [x] `bind:checked`. A `method="post"` form posts to `submit()` natively; `mortise test` can tick a box and `expect disabled "…"`.

### Task 12: random testing

- [x] `check` clicks and types at random in every live component, the same steps each time, and prints the shortest test that breaks it (E036). It runs in PHP only, as a site has no Node: agreement with JavaScript stays with the framework's own tests.

### Task 13: docs and bench

- [x] `LIVE.md` covers all of it. Bench task `live-order`, unlike the examples in the docs.

## After stage 3

Detailed tasks for these are written then.

| Stage | Tasks |
| --- | --- |
| SEO and design | Its own design and plan |
| 4. Together | Nested components and start order; props and `emit`; `shared` over `store()`; `<Client>` islands inside |
| 5. Data | `fetch` with loading, error, cancel and `retry`; faked responses in `mortise test` |
