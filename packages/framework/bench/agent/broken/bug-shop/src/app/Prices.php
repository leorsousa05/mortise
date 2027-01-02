<?php
final class Prices
{
    public static function all(): array
    {
        return [['name' => 'Rye', 'price' => 5], ['name' => 'Baguette', 'price' => 3]];
    }

    public static function total(): int
    {
        return array_sum(array_map(fn (array $item) => $item['prize'], self::all()));
    }
}
