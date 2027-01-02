# Publishing

Publish only when the user asks.

## Before

- [ ] `url`, `name` and `language` in `config/site.php` are real. `url` also tells form posts from this site from others, so a wrong one refuses every form.
- [ ] A share picture is set (`image`), from the user. Without it `check` reports W003.
- [ ] No marked gaps or sample text left.
- [ ] `check` is clean, and every form was tried.

## A host with PHP

Needs PHP 8.3+ and Apache 2.4 with `mod_rewrite` and `.htaccess` allowed.

1. `vendor/bin/mortise build`
2. Upload the content of `dist/public/` to the web root, and put `dist/private/` beside it, not inside.
3. If the site sends mail, check that `config/mail.php` went up inside `private/` and send one real message.
4. On later uploads, keep `private/storage/` on the host: it holds what visitors sent.

## A host without PHP

For a site with no `dynamic;` and no `submit()`: `vendor/bin/mortise build --static`, then upload the content of `dist/public/`.

`<Image>` needs the PHP GD extension where you build.

## After

Open the home page, one inner page, an address that does not exist, and send each form once.
