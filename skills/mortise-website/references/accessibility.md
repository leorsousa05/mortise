# Accessibility checklist

Go through it on each page. `check` finds only part of this.

## Structure
- [ ] One `<h1>`; headings in order, none skipped for its size.
- [ ] `header`, `nav`, `main`, `footer`; a skip link before a long header.
- [ ] `<html lang>` matches `language` in `config/site.php`.

## Keyboard and touch
- [ ] Everything works with Tab, Enter and Space, in reading order.
- [ ] Focus is visible.
- [ ] `<a>` goes somewhere, `<button>` does something. No click handlers on a `div`.
- [ ] Targets at least 44px, with room between them.

## Seeing
- [ ] Contrast 4.5:1 (3:1 for large text and control borders), light and dark.
- [ ] Nothing said by colour alone.
- [ ] Usable at 200% zoom and 360px wide, with no sideways scrolling.
- [ ] Motion only inside `@media (prefers-reduced-motion: no-preference)`.

## Words and media
- [ ] `alt` says what the picture tells here; `""` for decoration.
- [ ] Link text makes sense on its own.
- [ ] Every field has a visible `<label>`; an error says how to fix it, with `role="alert"`.
- [ ] Changes made by an island are announced (`<output>` or `aria-live="polite"`).
