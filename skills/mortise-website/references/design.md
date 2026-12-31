# Design

## Pick a direction

Write one sentence before any CSS: "warm and printed, like the shop's paper bags" or "plain and dense, for people comparing specs". Judge every choice against it. Take colour and type from what the business already has: its sign, packaging, photos.

## Base for `public/site.css`

Shared values as custom properties; component details in the component's `<style>`. Change the values, keep the structure.

```css
:root {
  color-scheme: light dark;
  --ink: light-dark(#1c1a17, #ece9e4);
  --muted: light-dark(#5c574f, #aaa49b);
  --paper: light-dark(#fdfcf9, #151412);
  --accent: light-dark(#8a3b12, #f0a36b);
  --space: 1rem;
  font-family: system-ui, sans-serif;
  line-height: 1.6;
}
body { margin: 0; color: var(--ink); background: var(--paper); }
header, main, footer { max-width: 68rem; margin-inline: auto; padding: var(--space) clamp(1rem, 4vw, 2rem); }
h1, h2, h3 { line-height: 1.15; text-wrap: balance; margin-block: calc(var(--space) * 2.5) var(--space); }
h1 { font-size: clamp(2rem, 6vw, 3.25rem); margin-block-start: 0; }
p, li { max-width: 65ch; }
a { color: var(--accent); }
img { max-width: 100%; height: auto; }
:focus-visible { outline: 3px solid var(--accent); outline-offset: 2px; }
```

## Type

One or two families. Body 16px or more. Three or four clearly different sizes beat seven close ones. A font of your own goes in `public/`, with `@font-face` and `font-display: swap`; preload only the one used first.

## Colour

Neutrals for almost everything, one accent for what can be clicked. Text contrast at least 4.5:1, large text 3:1, in both themes. A photo brings its own colour: keep what surrounds it quiet.

## Space and layout

- Multiples of one unit. More space between sections than inside them.
- Align to few edges. Left-align running text.
- Widen with `grid-template-columns: repeat(auto-fit, minmax(16rem, 1fr))` or `flex-wrap`, so fewer breakpoints are needed.
- Vary sections by what they hold: a price list is a table, a process is a numbered list, a gallery is a grid.

## The template look, and what to do

| Habit | Instead |
| --- | --- |
| Centred text everywhere | Left edge, with one deliberate exception |
| Three identical icon cards | The real content, in the shape it has |
| Purple gradient, glass blur | A colour from the business |
| Rounded shadow box around everything | Space and a heading |
| Fade-in on scroll | Show it |
| Stock photo of a handshake | A real photo, or none |
