# Starter looks

Each is a start, not a finish: change the colours, type and detail to the business. Use with the layout rules in `design.md`.

## Signboard

For workshops, trades, sport, events. Flat saturated colour in whole bands, condensed lettering as large as a shop sign, square corners, thick rules.

```css
:root { color-scheme: light;
  --paper: #fffdf5; --ink: #111318; --field: #1f4bd8; --on-field: #fff; --mark: #ffd21f;
  --display: "Bahnschrift", "Avenir Next Condensed", "Roboto Condensed", "Arial Narrow", sans-serif;
  --body: system-ui, sans-serif; }
h1, h2, h3 { font-family: var(--display); font-stretch: condensed; font-weight: 700; line-height: 0.95; margin: 0 0 0.5em; text-wrap: balance; }
h1 { font-size: clamp(3.5rem, 13vw, 10rem); }
h2 { font-size: clamp(2.25rem, 6vw, 4.5rem); }
.field { background: var(--field); color: var(--on-field); }
.mark { background: var(--mark); color: var(--ink); }
.button { display: inline-block; padding: 1rem 1.75rem; background: var(--mark); color: var(--ink); font: 700 1.25rem var(--display); text-decoration: none; border: 3px solid var(--ink); box-shadow: 6px 6px 0 var(--ink); }
.list > li { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 1rem; padding: 1rem 0; border-bottom: 3px solid var(--ink); font: 700 clamp(1.25rem, 3vw, 2rem) var(--display); }
```

Opening: a `.full.field` band filling most of the screen, the h1 across the wide columns and the subject below or beside it, never squeezing the h1 to one word a line:

```css
.opening > * { grid-column: wide; }
.opening .pair { display: grid; gap: 2rem; grid-template-columns: repeat(auto-fit, minmax(min(26rem, 100%), 1fr)); align-items: end; }
.opening h1 { font-size: clamp(3.5rem, 9vw, 8rem); }
```
 Detail: something the trade prints, such as a job ticket, a plate or a timetable board.

## Window

For cafés, shops, stays, makers: places people look into. Photographs lead; type is quiet and large; deep background behind pictures.

```css
:root { color-scheme: light;
  --paper: #f3f5f2; --ink: #14241d; --field: #12352a; --on-field: #eef5ec; --mark: #e4572e;
  --display: "Iowan Old Style", "Palatino Linotype", Palatino, "Book Antiqua", serif;
  --body: "Avenir Next", "Segoe UI", system-ui, sans-serif; }
h1, h2, h3 { font-family: var(--display); font-weight: 600; line-height: 1.05; margin: 0 0 0.5em; text-wrap: balance; }
h1 { font-size: clamp(3rem, 8vw, 6.5rem); }
h2 { font-size: clamp(2rem, 4.5vw, 3.25rem); }
.field { background: var(--field); color: var(--on-field); }
.frame img { display: block; width: 100%; height: clamp(22rem, 75vh, 48rem); object-fit: cover; }
.button { display: inline-block; padding: 0.9rem 1.6rem; background: var(--mark); color: var(--ink); border-radius: 999px; font-weight: 600; text-decoration: none; }
.menu > li { display: grid; grid-template-columns: 1fr auto; gap: 1rem; padding: 0.75rem 0; border-bottom: 1px solid color-mix(in srgb, currentColor 25%, transparent); }
```

Opening: one photograph edge to edge (`.full.frame`), the name over a solid `.field` strip below it, never text on the busy part of a picture. Without a photograph, use another look.

## Counter

For services, tools and price-led businesses, where people compare and choose. The working thing is the hero: estimate, price table or booking sits in the first screen.

```css
:root { color-scheme: light dark;
  --paper: light-dark(#fff, #0f1113); --ink: light-dark(#0f1113, #f2f3f4);
  --field: light-dark(#e9eef0, #1b2024); --on-field: var(--ink); --mark: light-dark(#0a7d4f, #4fd69c);
  --display: "Segoe UI Variable Display", "Helvetica Neue", system-ui, sans-serif;
  --body: system-ui, sans-serif; }
h1, h2, h3 { font-family: var(--display); font-weight: 800; letter-spacing: -0.03em; line-height: 1; margin: 0 0 0.5em; text-wrap: balance; }
h1 { font-size: clamp(2.75rem, 7vw, 5.5rem); }
h2 { font-size: clamp(1.75rem, 3.5vw, 2.75rem); }
.field { background: var(--field); color: var(--on-field); }
.split { display: grid; gap: clamp(2rem, 5vw, 4rem); grid-template-columns: repeat(auto-fit, minmax(min(22rem, 100%), 1fr)); align-items: start; }
.figure { font: 800 clamp(3rem, 8vw, 6rem)/1 var(--display); font-variant-numeric: tabular-nums; }
.button { display: inline-block; padding: 0.9rem 1.5rem; background: var(--ink); color: var(--paper); font-weight: 700; text-decoration: none; }
table { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }
th, td { text-align: left; padding: 0.85rem 0.5rem; border-bottom: 1px solid color-mix(in srgb, currentColor 20%, transparent); }
```

Opening: `.wide.split` with the claim on one side and the live component on the other, its totals in `.figure` size. Detail: the number that matters, shown very large.
