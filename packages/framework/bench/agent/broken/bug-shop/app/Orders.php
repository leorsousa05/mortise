<?php
final class Orders
{
    public static function save(string $name): void
    {
        file_put_contents(dirname(__DIR__) . '/storage/orders.txt', "$name\n", FILE_APPEND);
    }
}
