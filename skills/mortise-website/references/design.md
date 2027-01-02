# Design

There is no template here, on purpose. You design every site from nothing: structure, type, colour, controls, pictures. Your first idea is the one you would have for any business, so the work below is mostly getting past it.

## 1. Learn the business

Who visits, what they came to do, and what this trade looks like in the real world: its objects, papers, tools, signs, rooms, the words it uses. Ask what the business already has (logo, lettering, photos, colours). If you can browse, study three real sites or printed pieces from the trade and note one thing each does that you would not have thought of.

## 2. Write down the default, then drop it

In a few lines, describe the site you would make without thinking: its header, first screen, sections, typeface, colours, buttons. You may not build that. Typical of it: a top bar with the name left and links right, a big headline with a picture or widget beside it, horizontal bands stacked down the page, cards or ruled rows, square or pill buttons.

## 3. Three directions that share nothing

Sketch three, each one paragraph, that differ in **all** of these:

- **Organisation.** What the site *is*: a document, a counter, a wall, a timetable, a map, a catalogue, a conversation, one working screen, or something from the trade itself. Not "sections down a page" three times.
- **Where navigation lives** and what it looks like.
- **Type.** The letterforms, and how big, tight, loose or mixed they are.
- **Colour and surface.** How much of the screen is colour, and what it feels like.
- **Controls.** What a button, a field and a choice look like here.
- **Pictures.** What is drawn, photographed or set in type.

Pick the one that could belong to no other business, and say why. Do not blend them back together.

## 4. Decide the rest yourself

- **Type.** Choose faces for this business and say why. A site needs its own: a licensed `.woff2` in `public/` with `@font-face` and `font-display: swap`. Ask the user before downloading one. Installed system fonts differ between devices, so they are a fallback.
- **Every page** belongs to the direction, including inner pages, forms, empty and error states and the 404. Each is designed for what it holds, not as a title over text.
- **Controls** are drawn for this site. No browser defaults, and not the shapes you used last.
- **Pictures.** With no photos, make something with real detail in the direction's own manner. A flat icon-style drawing is the default; choose another way on purpose. Never invent a photo, a face or a customer.

Write the CSS from an empty file: replace the starter's `public/site.css` and change `src/layouts/main.mor` freely. The starter's single centred column is not a decision you made.

## 5. Look at it, then push it

Run `vendor/bin/mortise dev` and screenshot every page, wide and at 390px. Use filled, empty and failed states. Ask of each screenshot:

- Would someone mistake it for the default you wrote down? Then that part is not designed yet.
- Change the name and the words: does it now suit a dentist? Then it is not this business.
- Is anything squeezed, cut off, overlapping or lost on the phone?
- Can the visitor do the thing they came for without hunting?

Fix the weakest screen and look again, at least twice. If you cannot see the page, say so; do not call it designed.

## Limits

These are for the visitor, and any direction can meet them: text contrast 4.5:1 (3:1 for large text), visible keyboard focus, targets of 44px, real links and buttons and labels, no sideways scrolling at 360px, motion that respects `prefers-reduced-motion`.
