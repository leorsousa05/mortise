<?php
namespace Mortise\Build;

/** The few folder operations the build needs. */
final class Files
{
    /** Not part of a package installed as a link to its own working folder. */
    private const NOT_SHIPPED = ['vendor', 'tests', 'node_modules', '.git', '.claude', 'docker'];

    /** With "/" on every system, so that paths can be compared. */
    public static function slashes(string $path): string
    {
        return str_replace(DIRECTORY_SEPARATOR, '/', $path);
    }

    /** realpath() with "/", or false when nothing is there. */
    public static function real(string $path): string|false
    {
        $real = realpath($path);
        // Windows gives a link's target as it was written, with short names such as RUNNER~1: once more expands them.
        $real = $real === false ? false : realpath($real);

        return $real === false ? false : self::slashes($real);
    }

    /** rename(), tried again: Windows refuses while a virus scanner still reads a new file. */
    public static function move(string $from, string $to): void
    {
        // shortcut: two seconds in all, raise it if a slower scanner still gets in the way.
        for ($tries = 0; $tries < 20; $tries++) {
            if (@rename($from, $to)) {
                return;
            }
            usleep(100_000);
        }
        // Once more, to report why.
        rename($from, $to);
    }

    /** @return array<string, string> path by name relative to the folder, sorted; linked folders are followed */
    public static function all(string $folder, bool $packages = false, array $skip = []): array
    {
        $found = [];
        foreach (is_dir($folder) ? scandir($folder) : [] as $name) {
            // A linked package's own hidden files (.env, .git) are not part of it either.
            if ($name === '.' || $name === '..' || in_array($name, $skip, true) || ($skip && $name[0] === '.')) {
                continue;
            }
            $path = "$folder/$name";
            if (!is_dir($path)) {
                $found[$name] = $path;
                continue;
            }
            // A link back to a folder that holds it would never end.
            if (is_link($path) && str_starts_with(self::real($folder) . '/', self::real($path) . '/')) {
                continue;
            }
            foreach (self::all($path, $packages, $packages && is_link($path) ? self::NOT_SHIPPED : []) as $inner => $file) {
                $found["$name/$inner"] = $file;
            }
        }
        ksort($found);

        return $found;
    }

    /** Copies a file, or a folder with real copies of whatever it links to. */
    public static function copy(string $from, string $to, bool $packages = false): void
    {
        foreach (is_file($from) ? ['' => $from] : self::all($from, $packages) as $name => $path) {
            $target = rtrim("$to/$name", '/');
            is_dir(dirname($target)) || mkdir(dirname($target), 0755, true);
            if (!copy($path, $target)) {
                throw new \RuntimeException("Could not copy $path");
            }
        }
    }

    /** Removes a folder; a link inside it is removed, not what it points to. */
    public static function delete(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        foreach (is_dir($path) ? scandir($path) : [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::delete("$path/$name");
            }
        }
        is_dir($path) && rmdir($path);
    }
}
