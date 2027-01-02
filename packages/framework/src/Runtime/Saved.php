<?php
namespace Mortise\Runtime;

/** What visitors sent, one JSON object a line, in storage/<name>.jsonl. */
final class Saved
{
    public static function file(string $name): string
    {
        // A name, never a path: it may come from a form.
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/iD', $name)) {
            throw new \InvalidArgumentException('A name of saved data is letters, numbers, "-" and "_", such as "orders"');
        }

        return \Mortise\root("storage/$name.jsonl");
    }

    public static function add(string $name, array $data): void
    {
        $file = self::file($name);
        if (array_key_exists('at', $data)) {
            throw new \InvalidArgumentException("'at' holds the date of the line: give your field another name");
        }
        $line = json_encode(['at' => date('c')] + $data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) . "\n";
        $folder = dirname($file);
        // A line cut short by a full disk must not take this one with it.
        clearstatcache(true, $file);
        if (is_file($file) && filesize($file) > 0 && file_get_contents($file, false, null, filesize($file) - 1) !== "\n") {
            $line = "\n$line";
        }
        if ((!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder))
            || @file_put_contents($file, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new \RuntimeException("Could not save to $file");
        }
    }

    /** @return list<array> */
    public static function lines(string $file): array
    {
        $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];

        return array_values(array_filter(array_map(fn (string $line) => json_decode($line, true), $lines), is_array(...)));
    }

    /** @param resource $out */
    public static function csv(string $file, $out): void
    {
        $lines = self::lines($file);
        $columns = array_keys(array_replace([], ...$lines));
        // A spreadsheet runs a cell that starts like a formula, and a visitor wrote these.
        $cell = static function (mixed $value): string {
            $text = is_string($value) ? $value : ($value === null ? '' : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            // After a ";" or a line break too: a spreadsheet set to another language splits there.
            return preg_replace('/(?:^|[;\t\r\n"])\K(?=[=+\-@])|^(?=[\t\r])/', "'", $text) ?? "'$text";
        };
        fputcsv($out, array_map($cell, $columns), ',', '"', '', "\n");
        foreach ($lines as $line) {
            fputcsv($out, array_map(fn ($column) => $cell($line[$column] ?? null), $columns), ',', '"', '', "\n");
        }
    }
}
