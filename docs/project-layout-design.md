# Project layout: `src/` and `mortise upgrade`

Status: approved. For v0.10.0.

## Why

A new project has about 18 entries at the top level. Code, four Markdown files, skill files, tests and generated folders sit side by side, so neither a person nor an agent can see what the site is made of.

## Goals

- What you write is in `src/`. The framework's guides are in one folder. Generated things are easy to tell apart.
- An existing site moves with one command, and nothing of the owner's is lost.
- One layout. The framework does not read both.

## Not goals

- No change to routing, the `.mor` language, addresses or the shape of `dist/public`.
- No configurable folder names.

## Layout

```
src/
  pages/  components/  layouts/  app/  client/
public/        served as is
config/        site.php
data/          files app/ reads (only if the site has them)
tests/         *.test
docs/mortise/  LANGUAGE.md, LIVE.md, website/ (the skill: SKILL.md and references/)
AGENTS.md  CLAUDE.md  composer.json  .gitignore
storage/       visitors' data, written while the site runs
.mortise/      cache (was .mortise-cache)
dist/  vendor/
```

`AGENTS.md`, `CLAUDE.md` and `composer.json` stay on top: tools look for them there.

A new site from `mortise init` gets `src/`, `public/`, `config/`, `docs/mortise/` and the three top files.

## Approaches

| | Trade |
| --- | --- |
| **A. `src/` and `docs/mortise/` (chosen)** | Clear top level. Breaks every existing site once; needs `upgrade`. |
| B. Move only guides, skill and cache | Breaks little. Code folders still sit beside everything else. |
| C. A folder per feature | Good for large sites. Changes how files map to addresses; much more work. |

## What changes in the framework

- Every place that reads `pages/`, `components/`, `layouts/`, `app/` or `client/` reads it under `src/`: builder, checks, dev server, test runner, `context`, `list`, `make:*`, the class loader.
- `client/` moves to `src/client/`, but islands still import `client/money.js`: the import name and the file path become two separate things.
- Problems are reported with the real path, such as `src/pages/index.mor:3`.
- The build copies into `dist/private` only `src/app`, `config/` and `data/`, with the same hidden-file filter as now, and never all of `src/`.
- `dist/private` keeps the same shape as the project (`private/src/app`), so a path that works in `dev` works on the host. `private/storage` stays where it is.
- `init` and `sync` write the guides to `docs/mortise/`. `AGENTS.md` and `CLAUDE.md` point there.
- The guides, README, the repository's own `site/`, the skeleton and the agent bench use the new paths.

## Paths in your own PHP

Sites write `__DIR__ . '/../storage'` in `app/`. After the move that points at `src/storage`, and nothing fails: bookings are just saved in the wrong place.

So a new function, `\Mortise\root('storage/bookings.jsonl')`, returns a path from the project's top. The builder, dev server, test runner and `context` set the project folder before any site code runs; the built site sets it to `dist/private`. It is never taken from the dev server's cache folder.

`check` reports a path that leaves `src/` through `__DIR__` or `__FILE__`, in any of these forms: `__DIR__ . '/../..'` and `dirname(__DIR__)`. Paths that stay inside `src/` are fine.

## `vendor/bin/mortise upgrade`

Run once, after `composer update`. `--dry-run` prints the plan and changes nothing.

1. **Check first.** It stops, having changed nothing, if a destination exists, or a folder to move or `skills/` is a link.
2. **Moves** `pages/`, `components/`, `layouts/`, `app/`, `client/` into `src/`. If one move fails (a file open in another program), the ones already done are moved back.
3. **Rewrites one form only:** `__DIR__ . '/../storage…'` in a file directly in `app/`, inside a function, becomes `\Mortise\root('storage…')`.
4. **Reports everything else** with file and line, for a person or agent to fix: other uses of `__DIR__` or `__FILE__` anywhere in `.php` and `.mor` files, and old folder names in `composer.json` autoload, `config/` and PHP files in `public/`. It changes none of these.
5. **Guides:** writes them to `docs/mortise/`, then removes `LANGUAGE.md`, `LIVE.md` and the files under `skills/mortise-website/` that the framework ships. Anything else in `skills/` stays.
6. In `AGENTS.md`, `CLAUDE.md` and `.gitignore`, changes only the old paths.
7. Deletes `.mortise-cache/`.

It does not move or edit `public/`, `config/`, `data/`, `tests/`, `storage/`, `composer.json` or `vendor/`. It does not use git; it tells you to commit or copy the project first.

**An old project** is one with `pages/` at the top and no `src/pages/`. Until it is upgraded, `check`, `build`, `dev`, `test`, `render`, `context`, `list`, `make:*` and `init` stop and say to run `upgrade`. `sync`, which Composer runs on update, prints the same, writes nothing and succeeds. Sites pinned to `^0.9` are not affected.

## Done means

- `init` gives the layout above, and `check`, `test`, `build`, `render` and `dev` work on it.
- Tests cover `upgrade`: a full old project, `--dry-run`, a taken destination, a linked folder, a move that fails halfway, running it twice, the one rewrite and each kind of report.
- A copy of a real 0.9 site (Spoke & Bell) is upgraded, then checked, built and used in a browser, including a booking, which must land in the top `storage/`.
- All existing tests pass on the new layout.

## Left to the builder

How the old layout is detected, and how the framework's own tests are moved to the new paths.
