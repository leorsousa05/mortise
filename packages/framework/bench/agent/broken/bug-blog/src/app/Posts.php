<?php
final class Posts
{
    public static function all(): array
    {
        return [
            'new-oven' => ['title' => 'New oven', 'author' => 'Ana Silva', 'date' => '2026-03-01'],
            'holiday-hours' => ['title' => 'Holiday hours', 'author' => 'Ana Silva'],
        ];
    }

    public static function find(string $slug): ?array
    {
        return self::all()[$slug] ?? null;
    }
}
