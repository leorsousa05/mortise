# `src/` layout and `mortise upgrade` Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task by task.

**Goal:** A Mortise project keeps its own code in `src/`, the guides in `docs/mortise/` and the cache in `.mortise/`. A 0.9 site gets there with one command that loses nothing.

**Architecture:** The framework reads one layout only, and every source label becomes a real path (`src/pages/index.mor`); the one exception is the name an island imports, which stays `client/money.js`. `\Mortise\root()` reads a static set by the `Builder`, `TestRunner` and `Project` constructors and by `App::serve()`. `mortise upgrade` computes a whole plan first; `--dry-run` prints it and a real run applies the same one.

**Tech Stack:** PHP 8.3, PHPUnit 12, Node test runner.

**Spec:** `docs/project-layout-design.md`

## Global Constraints

- PHP 8.3, no new dependency, no configurable folder names, no reading of both layouts.
- Start with `git fetch && git switch -c feat/src-layout origin/main` (the untracked design and plan come along), and commit both docs first. Line numbers below are from 0.9.1; search for the quoted text if they have moved.
- One commit per task, no co-author trailer. The user reviews before any push. No tag or release.
- `packages/framework/ai/LANGUAGE.md` has 400 lines and `DocsTest` allows at most 400: edit lines, never add one.
- Comments give only a "why" the code cannot show. A known limit is `shortcut: <limit>, <when to upgrade>`.

**Test commands** (Bash, repository root)

- PHP: `bash .claude/scripts/phpunit-win.sh [--filter X]`. Record the baseline first: 7 known failures (no symlink permission). **"Green" means those same 7 names and no others**; the exit code is non-zero because of them.
- JS: `export PHP="$(ls -d "$LOCALAPPDATA"/Microsoft/WinGet/Packages/PHP.PHP.8.3_*)/php.exe"; cd packages/framework/tests/js && timeout 250 node --test; rm -f package-lock.json`. Expect `fail 0`.

## Review Focus

1. **A prefix test left on the old name.** `str_starts_with($file, 'layouts/')` is just false afterwards: a check disappears and nothing fails.
2. **Import name mixed with file path.** `from 'src/client/money.js'` would pass `check` and give a dead island.
3. **`root()` pointing at the cache**, such as `.mortise/dev/<id>/private`, which the next edit deletes. `App::kernel()` must not set it: `dev` and `render` call it.
4. **`dirname(__DIR__) . '/storage'` in `app/`.** After the move this is `src/storage`, still inside `src/`.
5. **`upgrade` stopped halfway on Windows.** Folders must go back, and a second run must finish.

## Decisions

| Question | Answer |
| --- | --- |
| Old project | `is_dir("$root/pages") && !is_dir("$root/src/pages")` in `Project::outdated()`. `upgrade` moves `pages/` last, so an interrupted run still counts as old. |
| Where commands stop | Only in `bin/mortise`. |
| Import name or path | `Builder::shared()` keys stay `client/x.js`; `src/` is added only where a problem is reported. |
| Where `root()` lives | `src/Runtime/functions.php`, under a second `namespace Mortise;`. No change to autoloading. |
| Tests and fixtures | Rewritten once by a command. No helper that translates old paths. |
| Skill source | Stays in `skills/mortise-website/` here; only its place in a project changes. |

---

### Task 1: `\Mortise\root()`

**Files:**
- Modify (in `packages/framework/src`): `Runtime/functions.php`, `Runtime/Context.php`, `Build/Builder.php:58-61`, `Cli/TestRunner.php:46`, `Cli/Project.php:17`, `Http/App.php:64`
- Modify: `packages/framework/ai/LANGUAGE.md:16`, `skills/mortise-website/references/recipes.md:124`, `packages/framework/bench/agent/broken/bug-shop/app/Orders.php`
- Test: `packages/framework/tests/RootTest.php` (new)

**Interfaces:** Produces `Mortise\root(string $path = ''): string` (`"$root/$path"`, the root itself for `''`, trailing slash kept) and `public static ?string $root` on `Mortise\Runtime\Context` (null: `root()` throws `\LogicException`).

- [ ] **Step 1: Write the failing tests** (`RootTest extends SiteTestCase`; fixture: a page at `/where` with `dynamic;`, a `head()` and `<p>{\Mortise\root('storage/x')}</p>`; restore `Context::$root` in `tearDown()`)
  - `testDevAndRenderGiveTheProjectNotTheCache`: the `DevServer` body (asked twice, for the cached compile) and `Builder::answer('/where')['body']` contain `"<p>{$this->root}/storage/x</p>"`.
  - `testTheBuiltSiteGivesItsPrivateFolder`: build, run a child PHP script that sets `REQUEST_METHOD=GET`, `REQUEST_URI=/where` and requires `dist/public/index.php`; output contains `/private/storage/x</p>`.
  - `testEveryEntrySetsIt`: for `Builder`, `TestRunner`, `Project`: set `Context::$root = null`, construct, `assertSame($this->root, \Mortise\root())`.
  - `testWithoutAProjectItThrows`: `\LogicException`.
- [ ] **Step 2: Run** `--filter RootTest`. Expected: FAIL, `root()` undefined.
- [ ] **Step 3: Implement.** Each constructor assigns `Context::$root = $root`; `serve()` assigns `$this->private` before `kernel()`, not in `__construct()` or `kernel()` (say why in one line). Replace `__DIR__ . '/../storage'` in the recipe and `dirname(__DIR__) . '/storage/orders.txt'` in `bug-shop` with `\Mortise\root(...)`. In `LANGUAGE.md:16`, same table row: "Write visitors' data to `\Mortise\root('storage/orders.jsonl')`, after `mkdir()`; never build such a path from `__DIR__`."
- [ ] **Step 4: Run** `--filter RootTest` (`OK (4 tests`), then the suite: green.
- [ ] **Step 5: Commit** `feat: add root(), a path from the top of the project`

---

### Task 2: Read the site from `src/`

One commit: framework, fixtures and doc examples only pass together. Review the output of Steps 1-2 apart from the hand edits in Steps 3-5.

- [ ] **Step 1: Move the files** (`live-*` bench folders hold only `public/` and stay)

```bash
mkdir -p site/src packages/skeleton/src
for d in app components layouts pages; do git mv site/$d site/src/$d; git mv packages/skeleton/$d packages/skeleton/src/$d; done
cd packages/framework/bench/agent/broken
for b in bug-*; do mkdir -p $b/src; for d in app components layouts pages; do [ -d $b/$d ] && git mv $b/$d $b/src/$d; done; done
```

- [ ] **Step 2: Rewrite fixtures and doc examples**

```bash
cd packages/framework
perl -pi -e 's#(?<=[\x27"])(?=(?:pages|components|layouts|app)/)#src/#g;
             s#(?<=\})/(?=(?:pages|components|layouts|app|client)\b)#/src/#g;
             s#(?<=\x27)(?=client/[^\x27]+\x27 =>)#src/#g' tests/*.php tests/js/live-compile.php
perl -pi -e 's#^(```(?:mor|php) )(?=(?:pages|components|layouts|app)/)#$1src/#;
             s#`(?=(?:pages|components|layouts|app)/)#`src/#g' ai/LANGUAGE.md ai/LIVE.md ../../skills/mortise-website/SKILL.md ../../skills/mortise-website/references/*.md
```

Then by hand, and read the whole diff:
- `SharedFilesTest`: reported files are `src/client/link.js` and `src/client/x.js`; import names and import-map keys stay `client/…`. `StaticBuildTest:40` also stays.
- `ContextTest:36` `'src/client/money.js'`; `PublishingTest:43` `"$private/src/app/Shop.php"`; `InitTest:54` create `src/` before linking `src/pages`.
- `StaticBuildTest:101-129`: `"$site/src/app/Site.php"`, `glob("$site/src/components/*.mor")`, remove `src` then copy `['src', 'config', 'public']`.
- `DocsTest::useSkeleton()`: `['config', 'src', 'public']`.
- `LANGUAGE.md:13,397`: the folder is `src/client/`; on the existing line add "the import name has no `src/`".

- [ ] **Step 3: Framework code**

| File and line | Change |
| --- | --- |
| **Prefix tests, silent if missed** | |
| `Compiler/Compiler.php:88` | `src/pages/`, `src/layouts/`; message "belongs in a file in src/components/" |
| `Compiler/Compiler.php:163` | `src/layouts/` |
| `Compiler/CssScoper.php:141` | `~^src/(pages\|components)/~` |
| `Build/Checks.php:257,474` | `src/pages/404.mor` |
| `Build/Builder.php:939` | `src/layouts/` |
| `Cli/Project.php:96,104` | `src/pages/404.mor`, `strlen('src/pages/')` |
| **Reading** | |
| `Build/Builder.php:60,123,284` | `App::classes("…/src/app")` |
| `Build/Builder.php:288` | `problem("src/$file", …)` |
| `Build/Builder.php:296,562,569,586` | `files('src/layouts')` and the others |
| `Build/Builder.php:589,612,620,818,820` | page regex, 404 name, `strlen('src/pages/')` |
| `Build/Builder.php:610` | `There is no src/layouts/….mor` |
| `Build/Builder.php:928,934` | `src/app`; label `'src/app' . substr(…)` |
| `Build/Builder.php:412` | `foreach (['src/app', 'config'] …)`, never all of `src/` |
| `Build/Builder.php:455` | `publishable('src/client')`; key stays `"client/$name"` |
| `Http/App.php:39` | `"{$this->private}/src/app"` |
| `Build/DevServer.php:62,80` | `src/app`; fallback `'src/pages'` |
| `Build/DevServer.php:108` | `['src/client', 'src/components', 'src/layouts', 'src/pages', 'config', 'public']` |
| `Cli/TestRunner.php:54,204,207,208,268` | `src/app`, `src/components` |
| `Cli/Project.php:23,25,92,142,155,276,281,288,310,312,316` | `src/…` in paths and messages |
| `Cli/Project.php:114-133` | keep the loop over `layouts`/`components` (also JSON keys); call `sources("src/$folder", '.mor')` |
| `Build/Checks.php:431` | `$scripts[] = ["src/$file", 1, $code]` |
| `Build/Checks.php:434` | import pattern accepts `(?:(?:src/)?client/\|\./)`, so `'src/client/money.js'` is E028 |
| `Code.php:64,81` | "Create src/components/<Name>.mor…"; "Create that file in src/client/, or correct the name; write it in full, without src/, as in 'client/money.js'." |
| `site/src/app/Site.php:83`, `site/src/components/Replay.mor:5-8` | the shown text (`Site.php:37` still resolves) |

- [ ] **Step 4: Bench and scripts.** `bench/run.sh` copies `config`, `src`, `public`, and `now.mor` goes to `$work/src/pages/`; `bench/compare-php.sh` writes `src/pages/index.mor` (leave `compare-js.sh`); `bench/agent/verify.mjs:281` `join(project, 'src/app')`; `bench/agent/tasks/blog.txt` "a PHP class in src/app/"; `tests/apache/run.sh` every `$work/{layouts,components,pages}` path. CI workflows, `composer.json` and `.gitattributes` need no change.
- [ ] **Step 5: Tests for the silent places** (`tests/LayoutTest.php`, extends `SiteTestCase`)
  - `testALiveBlockInAPageOrLayoutIsRefused`: E033 in `src/pages/index.mor` and in `src/layouts/main.mor`.
  - `testBodyStyledInAComponentIsReported`: E014 in `src/components/C.mor`.
  - `testThe404PageNeedsNoDescription`: `src/pages/404.mor` with only a title, `check() === []`.
  - `testAnImportWithSrcIsReported`: `from 'src/client/a.js'` with the file there gives E028.
  - `testDevSeesEditsInLayoutsAndComponents`: edit each, `clearstatcache()`, new text in the body.
  - `testOnlyAppConfigAndDataArePrivate`: `scandir('dist/private/src') === ['.', '..', 'app']`.
  - `testTheOldLayoutIsNotRead`: `pages/old.mor` beside `src/`, `answer('/old')['status'] === 404`.
- [ ] **Step 6: Prove.**

```bash
grep -rnE "['\"\`~({/](pages|components|layouts|app|client)/" packages/framework/{src,bin,bench} | grep -vE "src/(pages|components|layouts|app|client)/|compare-js"
```

Expected: only the import name `client/` and comments. PHP and JS green. In `site/`, `php ../packages/framework/bin/mortise check --static` prints `No problems`.
- [ ] **Step 7: Commit** `feat!: read pages, components, layouts, app and client from src/`

---

### Task 3: The cache moves to `.mortise/`

**Files:** `Build/Builder.php:249,250,303,391`; `Build/DevServer.php:44,56,116,121`; `tests/{Builder,DevServer,Publishing,StaticBuild}Test.php`; `/.gitignore:4`; `packages/skeleton/.gitignore:4`; `packages/skeleton/AGENTS.md:23`.

- [ ] Change the tests' paths and add `assertDirectoryDoesNotExist("{$this->root}/.mortise-cache")` to `DevServerTest::testServesPagesAndPicksUpChanges`. Run: FAIL.
- [ ] Replace `.mortise-cache` with `.mortise` everywhere.
- [ ] `git grep -n "mortise-cache" -- . ':!docs'` shows only that assertion; suite green.
- [ ] Commit `feat!: keep the cache in .mortise/`

---

### Task 4: The guides go to `docs/mortise/`

**Files:** `Cli/Project.php` (after `sync()`), `bin/mortise:18,138-148`, `packages/skeleton/AGENTS.md:3,5`, `ai/LANGUAGE.md:3`, `skills/mortise-website/SKILL.md:8,25`, `tests/DocsTest.php:75-92`, `tests/InitTest.php`.

**Interfaces:** Produces `Project::guides(): array` (files written, from the project's top). It calls `sync()` twice: `__DIR__ . '/../../ai'` into `docs/mortise/`, and `__DIR__ . '/../../../../skills/mortise-website'` into `docs/mortise/website/` (both also resolve in the bench's flat layout). `init` and `sync` call it.

- [ ] Failing tests:
  - `DocsTest::testSyncBringsTheReferenceAndSkills`: `guides()` returns exactly `docs/mortise/LANGUAGE.md`, `docs/mortise/LIVE.md`, `docs/mortise/website/SKILL.md` and each `references/*.md` that SKILL.md names. `AGENTS.md` and `LANGUAGE.md` contain `docs/mortise/website/SKILL.md`; `AGENTS.md` and `SKILL.md` contain `docs/mortise/LANGUAGE.md`.
  - `InitTest::testANewSiteHasAClearTop`: after `init()` and `guides()`, the top level is exactly `.gitignore AGENTS.md CLAUDE.md config docs public src`.
- [ ] Implement; suite green. `bench/agent/project.sh <scratch folder> bug-shop` gives `docs/mortise/website/SKILL.md` and no top-level `LANGUAGE.md`.
- [ ] Commit `feat!: write the guides to docs/mortise/`

---

### Task 5: `check` reports paths that lead out of the source folders (E037)

**Files:** create `Build/OwnPaths.php`, `tests/OwnPathsTest.php`; modify `Code.php`, `Build/Checks.php`, `Build/Builder.php:285`.

**Interfaces:**
- `OwnPaths::uses(string $code, string $file): list<array{line: int, out: bool}>`: every `__DIR__`/`__FILE__` in PHP code; `$file` is the path from the project's top.
- `Code::OutsideSource = 'E037'`, fix: "Use \Mortise\root('storage/...'): a path from the top of the project."
- `Checks::ownPaths(array $app, array $compiled): array` (code by file; source by compiled path).

**Rule:** read `\PhpToken`s. Start from the file's folders below `src/`; apply each wrapping `dirname(x)` or `dirname(x, n)` and each literal joined with `.`, including the literal start of `"/../storage/$x"`. `out` when the path goes above `src/`, ends at `src/` itself, or enters `src/` under a top-level name (`config data dist docs public storage tests vendor`). In a `.mor` file every use is reported (the compiled copy is never in `src/`), read from the compiled file so that text on a page is not. Comment: `shortcut: __DIR__ kept in a variable, or joined with DIRECTORY_SEPARATOR, is not followed; follow assignments if that shows up.`

- [ ] Failing tests (provider; file `src/app/A.php` unless named):

| Code | `out` |
| --- | --- |
| `__DIR__ . '/../../storage'` | true |
| `__DIR__ . '/../storage'` | true |
| `__DIR__ . "/../storage/$x"` | true |
| `dirname(__DIR__) . '/storage'` | true |
| `dirname(__DIR__)` | true |
| `dirname(__FILE__, 3)` | true |
| `__DIR__ . '/data.json'` | false |
| `dirname(__DIR__) . "/components/$f"` | false |
| `__DIR__ . '/../../app/B.php'` in `src/app/Shop/A.php` | false |
| `'__DIR__'`, `// __DIR__` | no entry |

  With `Builder::check()`: `[['E037', 'src/app/Store.php', 3]]`; `__DIR__` in a page's `load()` gives E037 at its line; a page printing `__DIR__` as text gives `[]`.
- [ ] Implement: in `Builder::inspect()`, after `missingFunctions`, pass `$this->files('src/app', '.php')` and `$compiled`.
- [ ] Suite green, including `testTheWebsiteOfTheFrameworkChecksAndBuilds` and the recipes test.
- [ ] Commit `feat: report a path that leaves src/ through __DIR__`

---

### Task 6: `mortise upgrade`, moving the folders

**Files:** create `Cli/Upgrade.php`, `tests/UpgradeTest.php`; modify `Build/Files.php:44-55`, `bin/mortise`, `Cli/Project.php`, `tests/SiteTestCase.php`.

**Interfaces:**
```php
// Project
public function outdated(): ?Diagnostic;  // E017 at 'pages':1; the fix says to commit or copy, then run upgrade
final class Upgrade {
    /** @param ?\Closure(string, string): void $move Files::move(); tests pass one that fails */
    public function __construct(private readonly string $root, private readonly ?\Closure $move = null);
    /** Reads only. Paths are those after the move.
     *  @return array{moves: array<string,string>, edits: array<string,string>, removes: list<string>, reports: list<Diagnostic>}
     *  @throws \InvalidArgumentException when it must stop */
    public function plan(): array;
    /** @return list<Diagnostic> what could not be finished */
    public function apply(array $plan): array;
}
// SiteTestCase: "mortise <arguments>" run in $this->root (pattern of RenderTest:97): [exit code, out, err]
protected function command(string ...$arguments): array;
```

**Behaviour:**
- `Files::move()` now returns quietly when the last `rename()` fails outside the builder's error handler. Make the last line `@rename($from, $to) || throw new \RuntimeException("Could not move $from: " . (error_get_last()['message'] ?? ''));`. Both callers in `replaceDist()` already handle a throw.
- `plan()` stops when there is neither `pages/` nor `src/pages/`; when a folder to move, `src`, `docs`, `docs/mortise` or `skills` is a link (`Files::isLink`); or when the project is old and a folder is both at the top and in `src/`, or `docs/mortise/` exists.
- Moves only for an old project, in order `app, client, components, layouts, pages`. If one throws, move the finished ones back in reverse, remove `src/` if this run made it, rethrow; if going back fails too, name what is still in `src/`.
- `upgrade [--dry-run]`; any other argument exits 2 and changes nothing. First line: "Commit or copy the project first: upgrade does not use git." Then one line per move, change and removal, then what is left to fix. Exit 0 when done (also with reports), 1 when stopped. A second run prints "Nothing to do".

- [ ] Failing tests. `OLD` fixture: all five folders, `config/`, `public/`, `tests/`, `storage/kept.txt`, the 0.9 top files. `tree()` maps each file to its content.
  - `testMovesAnOldProject` (new paths only; `storage/ config/ public/ tests/` identical)
  - `testDryRunChangesNothing` (`tree()` equal; output names `src/pages`)
  - `testStopsWhenADestinationExists`, `testStopsAtALinkedFolder` (`pages` and `skills`)
  - `testAFailedMovePutsTheOthersBack` (`$move` throws at `layouts`; `tree()` equal, no `src/`)
  - `testFinishesAfterBeingStoppedHalfway` (`src/app` there, `pages/` still at the top)
  - `testASecondRunChangesNothing`
  - `testAMistypedOptionDoesNothing` (`command('upgrade', '--dryrun')[0] === 2`)

  Link test on Windows: `exec('cmd /c mklink /J …')` with the target inside the test folder, so it runs without permission.
- [ ] Implement. `--filter UpgradeTest` passes with none skipped; suite green.
- [ ] Commit `feat: add mortise upgrade, which moves a 0.9 site into src/`

---

### Task 7: `upgrade` rewrites one form and reports the rest

**Files:** `Build/OwnPaths.php`, `Cli/Upgrade.php`, both test files.

**Interfaces:** `OwnPaths::useRoot(string $code): string`: `__DIR__ . '/../storage…'` inside a function becomes `\Mortise\root('storage…')`; all else stays byte for byte.

**Behaviour:**
- Match `T_DIR`, `.`, and a `T_CONSTANT_ENCAPSED_STRING` matching `~^(['"])/\.\./storage(/.*)?\1$~s`; keep the quote.
- "Inside a function": keep a stack of `{` (count `T_CURLY_OPEN`, `T_DOLLAR_OPEN_CURLY_BRACES`); the nearest function-or-class brace is a function's, and the position is not between `function`/`fn` and its body. A call in a constant or default is a fatal error.
- Only files directly in `app/` (read from `app/`, or `src/app/` if moved; label with the new path).
- Reports, never edits: E037 for every `__DIR__`/`__FILE__` left (`.php` by `OwnPaths::uses()` ignoring `out`; `.mor` by text) in the source folders, `config/ public/ data/ tests/` and top-level `*.php`; E017 for an old folder name in `composer.json` `autoload`/`autoload-dev`, and in quoted path strings in `.php` files of `config/` and `public/`.

- [ ] Failing tests:
  - `testUseRoot` (provider). Changed: in a method, in a closure, `'/../storage/a.jsonl'`, double quotes. Unchanged: const, property default, parameter default, class constant of an anonymous class in a method, `'/../storage-old'`, `"/../storage/$x"`, `dirname(__DIR__) . '/storage'`.
  - `testRewritesStorageOnlyInTopLevelAppFiles` (`app/Shop/X.php` reported, unchanged)
  - `testReportsEachKindWithItsLine` (`assertSame` on `[code, file, line]`; files unchanged)
  - `testDryRunGivesTheSameReports`
  - `testABookingLandsInTheTopStorage` (upgrade, `answer('/book', […])`; `storage/b.jsonl` exists, `src/storage` does not)
- [ ] Implement; filters and suite green.
- [ ] Commit `feat: let upgrade fix storage paths and report the others`

---

### Task 8: `upgrade` moves the guides, edits the text files, clears the cache

**Files:** `Cli/Upgrade.php`, `tests/UpgradeTest.php`.

**Behaviour:** `apply()` order: moves, edits, `Project::guides()`, removes, cache. All after the moves is safe to repeat.
- Remove `LANGUAGE.md`, `LIVE.md`, and under `skills/mortise-website/` only the names the framework ships (from `Files::all()` on its own folders); then `rmdir` what became empty.
- `AGENTS.md`, `CLAUDE.md` (with `preg_replace`, keeping line endings; skip and report a link): `skills/mortise-website/` → `docs/mortise/website/`; bare `LANGUAGE.md`/`LIVE.md` (also `@LANGUAGE.md`) get `docs/mortise/`; `.mortise-cache` → `.mortise`; `pages/ components/ layouts/ app/` at the start of a path get `src/`, and `client/` only when no file name follows.
- `.gitignore`: the cache name, and lines starting with an old folder (`app/secrets.php` → `src/app/secrets.php`), so an ignored file stays ignored.
- Delete `.mortise-cache/` last; if a running `dev` holds it, report "delete it yourself".

- [ ] Failing tests: `testMovesTheGuidesAndKeepsOtherSkills` (`skills/mine/SKILL.md`, `skills/mortise-website/notes.md` stay); `testEditsOnlyOldPathsInTheTextFiles` (full expected `AGENTS.md`, CRLF, an untouched `client/money.js`); `testAnIgnoredFileStaysIgnored`; `testFinishesTheGuidesOnASecondRun`; `testAnUpgradedProjectWorks` (`check()`, `TestRunner::run()`, `build()` each `=== []`).
- [ ] Implement; `--filter UpgradeTest` and suite green.
- [ ] Commit `feat: let upgrade move the guides and clean up`

---

### Task 9: Old projects are told to upgrade

**Files:** `bin/mortise` (before the `dev` block; usage text), `tests/UpgradeTest.php`.

**Behaviour** when `outdated()` is not null (all exit 1 unless said):
- `check build test list`: the problem on stderr, or `[problem]` with `--json`.
- `render --json`: `{status: null, location: null, body: '', problems: [...]}`; `context`: always `{"problems":[...]}`.
- `dev init make:page make:component`: stderr.
- `sync`: same text, writes nothing, **exit 0** (Composer runs it during the update).
- `guide`, `upgrade` and usage work as always.

- [ ] Failing tests: `testAnOldProjectIsToldToUpgrade` (provider, the ten commands: exit 1, output has `mortise upgrade`, `tree()` equal); `testJsonKeepsItsShapeForAnOldProject`; `testSyncOnAnOldProjectSucceedsAndWritesNothing`; `testAnEmptyFolderIsNotOld`.
- [ ] Implement; suite green.
- [ ] Commit `feat: stop on a 0.9 layout and name the upgrade`

---

### Task 10: README and the trial on a real site

**Files:** `README.md:35,73,95,104-119` and a new "Upgrading to 0.10" above 0.9. Older notes and `docs/live-components-*.md` stay.

- [ ] README: the layout in one short block; `src/components/Hello.mor`, `src/client/`, `docs/mortise/LANGUAGE.md`; `mortise upgrade` in the command table. Upgrade note: commit or copy, stop `dev`, `composer require mortise/framework:^0.10`, `upgrade --dry-run`, `upgrade`, fix what it lists, `check`. On the host keep `private/storage/`; the old `private/app/` can go.
- [ ] Trial on a **copy** of `C:\Users\conta\Projects\spoke-and-bell` in the scratchpad (`app/Bookings.php:28` has the rewritten form):
  1. Point the copy's `composer.json` at this repository (path repository, `"mortise/framework": "@dev"`), `composer update`: `sync` prints the upgrade message and Composer succeeds.
  2. `check` exits 1 naming `upgrade`; `--dry-run` changes nothing; `upgrade` moves and rewrites.
  3. `check`, `test`, `build` clean.
  4. `dev`: each page in a browser, send a booking; it is in the top `storage/bookings.jsonl`, and `src/storage` does not exist.
  5. Set `url` to `http://127.0.0.1:8100` (else the form is refused as cross-site), build, `php -S 127.0.0.1:8100 -t dist/public dist/public/index.php`, send a booking: it is in `dist/private/storage/`.
  6. `init` in an empty folder; compare the top level with the design; run each command once.
- [ ] If Docker is available, `tests/apache/run.sh` prints no `FAIL`; else say it was not run.
- [ ] PHP and JS green; put the trial's results in the PR. The PR needs CI green on both systems, where the 7 symlink tests really run.
- [ ] Commit `docs: describe the src/ layout and the upgrade to 0.10`

## Known limits

- Relative links inside a moved folder are not handled by `upgrade`.
- The agent bench can no longer compare against tags older than 0.10.
