<?php
namespace Mortise\Runtime;

/** Keeps the simplest robots and floods away from submit(). */
final class Spam
{
    /** A field people do not see and robots fill. Not a name that a browser fills by itself. */
    public const FIELD = 'mortise_extra';
    /** Posts from one address in ten minutes. Generous: many people can share an address. */
    public const LIMIT = 20;
    private const WINDOW = 600;

    /** Puts the field into each form that posts to this site. */
    public static function trap(string $html): string
    {
        $field = '<input type="text" name="' . self::FIELD . '" tabindex="-1" autocomplete="off" aria-hidden="true" style="position:absolute;left:-999rem">';
        $tag = '<form\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*+>';

        return preg_replace_callback("~(?:<!--.*?-->|<(script|style|template|textarea)\b.*?</\\1\s*>)(*SKIP)(*F)|$tag~is", static function (array $m) use ($field): string {
            $posts = preg_match('~\smethod\s*=\s*["\']?post\b~i', $m[0]);
            // Not another site's form: it did not ask for the field.
            $leaves = preg_match('~\saction\s*=\s*["\']?(?:[a-z][a-z0-9+.-]*:|//)~i', $m[0]);

            return $posts && !$leaves ? $m[0] . $field : $m[0];
        }, $html) ?? $html;
    }

    /** Counts this post, unless the address has had its share. Only a salted hash of it is kept. */
    public static function allows(string $ip, int $limit): bool
    {
        if ($ip === '') {
            return true;
        }
        try {
            $file = \Mortise\root('storage/posts.json');
            is_dir(dirname($file)) || @mkdir(dirname($file), 0700, true) || is_dir(dirname($file));
            $handle = @fopen($file, 'c+') ?: throw new \RuntimeException("Could not open $file");
            flock($handle, LOCK_EX);
            $data = json_decode((string) stream_get_contents($handle), true);
            $salt = $data['salt'] ?? bin2hex(random_bytes(16));
            $since = time() - self::WINDOW;
            $seen = [];
            foreach ($data['seen'] ?? [] as $who => $times) {
                if ($times = array_values(array_filter($times, fn ($time) => $time > $since))) {
                    $seen[$who] = $times;
                }
            }
            // A visitor with IPv6 has a whole /64 of addresses to pick from, so that counts as one.
            $packed = @inet_pton($ip);
            // Not an IPv4 address written as IPv6: those all start alike.
            $v6 = $packed !== false && strlen($packed) === 16 && !str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff");
            $who = hash_hmac('sha256', $v6 ? bin2hex(substr($packed, 0, 8)) : $ip, $salt);
            $allowed = count($seen[$who] ?? []) < $limit;
            if ($allowed) {
                $seen[$who][] = time();
            }
            // A flood from many addresses must not make every post slower without end.
            $seen = array_slice($seen, -5000, null, true);
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, json_encode(['salt' => $salt, 'seen' => $seen]));
            fclose($handle);

            return $allowed;
        } catch (\Throwable $e) {
            // A form that cannot be counted still works: losing a customer is worse than spam.
            error_log("Spam limit: {$e->getMessage()}");

            return true;
        }
    }
}
