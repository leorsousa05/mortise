# Design

A page that passes `check` can still be dull. The usual dull page: a small heading, a paragraph, two buttons, then boxes, all in one column, with no picture. Follow the five steps in order.

## 1. Brief, in four lines

Who visits, the one thing they should do, the thing the business can be recognised by, and what it already has (logo, colours, photos, lettering). Ask for photos first: a real picture beats any styling.

## 2. Pick a look

Open `looks.md`, pick one and say why it fits this business. Copy its CSS into `public/site.css`, then change colour, type and the signature detail until it could not belong to another business. Do not mix looks.

## 3. Plan the page before writing it

One line per section: what it answers, its shape, its width.

- **The first screen has one subject** that takes at least 40% of it: a photo, a drawing at real size, a working part of the site (an estimate, a menu, a booking), or the name set enormous. A headline with an icon beside it is not a subject.
- **Neighbours differ in shape:** full-width band, split, table, large list, single large statement, gallery, form. At least three shapes on a home page.
- **Widths change:** `.full` (edge to edge), `.wide`, and the text column.
- One signature detail, drawn from the business, used two or three times. Not more.
- The main action is in the header, in the first screen and at the end, in the same words.

## 4. Build

**Layout.** `main` must not cap the width, or no section can ever be wide. Replace the starter's `header, main, footer` rule with this, and style bands as `<section class="full">`:

```css
body { margin: 0; color: var(--ink); background: var(--paper); font: 1.0625rem/1.6 var(--body); }
header, main, footer, .full { display: grid; grid-template-columns:
  [full-start] minmax(1rem, 1fr) [wide-start] minmax(0, 12rem) [text-start] min(46rem, 100% - 2rem) [text-end] minmax(0, 12rem) [wide-end] minmax(1rem, 1fr) [full-end];
  align-content: start; }
header > *, main > *, footer > *, .full > * { grid-column: text; min-width: 0; }
main > .wide, .full > .wide, header > .wide, footer > .wide { grid-column: wide; }
main > .full { grid-column: full; padding-block: clamp(3rem, 8vw, 7rem); }
```

Margins do not collapse between grid items, so set the space on one side only. Cap line length with `main p { max-width: 65ch }`, not a bare `p` that also narrows form rows.

**Phones first.** At 390px the subject is in the first screen: put it before the paragraph and buttons in the markup. The header fits in two rows at most.

A component that should be wide gets the class on the element around it: `<div class="wide"><Gallery /></div>`.

**Type.** Make the jump between sizes large: body 1.0625rem, h2 `clamp(1.75rem, 4vw, 3rem)`, h1 `clamp(3rem, 10vw, 7.5rem)` with `line-height: 0.95`. A long headline gets fewer words, not a smaller size. A font of your own makes the most difference: ask, then put a licensed `.woff2` in `public/`, add `@font-face` with `font-display: swap`, and preload it with `$head->link('preload', '/name.woff2')`. Without one, use the look's system stack and check it on a phone too.

**Pictures.** `<Image>` for files in `public/`, with `loading="eager"` for the first one. With no photos, draw the subject in SVG large and detailed (several parts, two or three tones, filling its frame), or build the real thing in HTML: the price board, the ticket, the timetable with today marked. Never invent a photo, a face or a customer.

**Every part gets the look,** not only the home page: header, footer, inner page titles, forms, the 404. Style what a component shows when empty, loading, failed and full. Style inputs, checkboxes and selects to belong to the look, at 44px or more.

## 5. Look at it, twice

Run `vendor/bin/mortise dev`, screenshot every page at 1440px and 390px, and fail it if:

- shrunk to a quarter size, you cannot tell what the business does;
- the first screen is mostly empty space or text of one size;
- two sections in a row have the same shape, or everything sits in one column with the right half empty;
- boxes with borders are doing the work that size, colour and space should;
- it would suit a dentist as well as this business.

Look at filled and failed states too: use the page as a visitor would, then reload. Fix the weakest screen, screenshot again, and do it once more. If you cannot see the page, say so; do not call it designed.

## Guard rules

- Text contrast 4.5:1, large text 3:1. Visible focus. Nothing scrolls sideways at 360px.
- One background family and one or two strong colours. Colour comes from the business.
- No purple gradients, glass blur, three identical icon cards, fade-in on scroll, or small capital labels above headings.
- Motion only when it answers what the visitor did.
