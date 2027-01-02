# Recipes

Each passes `check`. Take the part you need and change names, words and look to fit the site. Blocks are labelled with their file.

## Navigation that marks the current page

A page says which section it is with `layoutProps()`. No JavaScript: on a narrow screen the links wrap.

```mor src/layouts/main.mor
<Server>
  prop string $section = '';
</Server>

<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link rel="stylesheet" href="/site.css">
</head>
<body>
  <a class="skip" href="#content">Skip to content</a>
  <header>
    <nav aria-label="Main">
      <a href="/">Home</a>
      <a href="/blog" aria-current={$section === 'blog' ? 'page' : null}>Blog</a>
      <a href="/contact" aria-current={$section === 'contact' ? 'page' : null}>Contact</a>
    </nav>
  </header>
  <main id="content"><slot /></main>
</body>
</html>

<style>
.skip { position: absolute; left: -999rem; }
.skip:focus { position: static; }
nav { display: flex; flex-wrap: wrap; gap: 1.5rem; }
nav a { padding-block: 0.75rem; }
[aria-current] { font-weight: 700; }
</style>
```

## A list and its pages, from one class

Here the posts are in the class. They can come from files in `data/` instead.

```php src/app/Articles.php
<?php

final class Articles
{
    /** @return array<string, array{title: string, summary: string}> by slug */
    public static function all(): array
    {
        return ['first-post' => ['title' => 'First post', 'summary' => 'What this blog is for.']];
    }
}
```

```mor src/pages/blog/index.mor
<Server>
  function head(Head $head): void
  {
      $head->title('Blog');
      $head->description('News and notes.');
  }

  function layoutProps(): array
  {
      return ['section' => 'blog'];
  }
</Server>

<h1>Blog</h1>
<ul>
  {#each \Articles::all() as $slug => $article}
    <li><a href="/blog/{$slug}">{$article['title']}</a>: {$article['summary']}</li>
  {/each}
</ul>
```

```mor src/pages/blog/[slug].mor
<Server>
  prop string $slug;
  state array $article;

  static function paths(): array
  {
      return array_map(fn ($slug) => ['slug' => $slug], array_keys(\Articles::all()));
  }

  function load(): void
  {
      $this->article = \Articles::all()[$this->slug];
  }

  function head(Head $head): void
  {
      $head->title($this->article['title']);
      $head->description($this->article['summary']);
  }

  function layoutProps(): array
  {
      return ['section' => 'blog'];
  }
</Server>

<h1>{$article['title']}</h1>
<p>{$article['summary']}</p>
```

## Contact form that keeps the message

It saves to `storage/`, refuses oversized input, and drops robots that fill the hidden field. It does not send mail or limit how often one visitor posts: add those in `src/app/` if the site needs them. Messages are personal data: say on the page what happens to them.

```php src/app/Messages.php
<?php

final class Messages
{
    public static function save(string $email, string $text): void
    {
        $folder = \Mortise\root('storage');
        is_dir($folder) || mkdir($folder, 0700, true);
        $line = json_encode(['at' => date('c'), 'email' => $email, 'text' => $text], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if (file_put_contents("$folder/messages.jsonl", "$line\n", FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException('The message was not saved');
        }
    }
}
```

```mor src/pages/contact.mor
<Server>
  function submit(Request $request)
  {
      if ($request->input('website') !== '') {
          redirect('/thanks');
      }
      $email = trim($request->input('email'));
      $text = trim($request->input('message'));
      $errors = [];
      if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
          $errors['email'] = 'Enter an email address like name@example.com.';
      }
      if ($text === '' || strlen($text) > 5000) {
          $errors['message'] = 'Write a message of up to 5000 characters.';
      }
      if ($errors) {
          invalid($errors);
      }
      \Messages::save($email, $text);
      redirect('/thanks');
  }

  function head(Head $head): void
  {
      $head->title('Contact us');
      $head->description('Send us a message.');
  }

  function layoutProps(): array
  {
      return ['section' => 'contact'];
  }
</Server>

<h1>Contact us</h1>
<form method="post">
  <p>
    <label for="email">Email</label>
    <input id="email" type="email" name="email" value={$old['email'] ?? ''} autocomplete="email" required>
  </p>
  {#if isset($errors['email'])}<p role="alert">{$errors['email']}</p>{/if}
  <p>
    <label for="message">Message</label>
    <textarea id="message" name="message" rows="6" maxlength="5000" required>{$old['message'] ?? ''}</textarea>
  </p>
  {#if isset($errors['message'])}<p role="alert">{$errors['message']}</p>{/if}
  <p class="trap" aria-hidden="true"><label>Leave empty <input name="website" tabindex="-1" autocomplete="off"></label></p>
  <button>Send message</button>
</form>
<CopyText text="name@example.com" client="visible" />

<style>
label { display: block; }
input, textarea, button { font: inherit; padding: 0.6rem; }
input, textarea { width: min(100%, 32rem); box-sizing: border-box; }
.trap { position: absolute; left: -999rem; }
</style>
```

```mor src/pages/thanks.mor
<Server>
  function head(Head $head): void
  {
      $head->title('Thank you');
      $head->meta('robots', 'noindex');
  }
</Server>

<h1>Thank you</h1>
<p><a href="/">Back to the home page</a></p>
```

## An island that only adds

The text is readable without JavaScript; the button appears once it works. `name@example.com` above is a placeholder: use the real address.

```mor src/components/CopyText.mor
<Server>
  prop string $text;
</Server>

<p><span>{$text}</span> <button type="button" hidden>Copy</button> <output></output></p>

<Client>
export function mount(el, { on }) {
  el.querySelector('button').hidden = false;
  on('click', 'button', async () => {
    let said = 'Copied';
    try {
      await navigator.clipboard.writeText(el.querySelector('span').textContent);
    } catch {
      said = 'Select the text and copy it';
    }
    el.querySelector('output').textContent = said;
  });
}
</Client>
```
