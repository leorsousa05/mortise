<?php
final class Orders
{
    public static function save(string $name): void
    {
        file_put_contents(\Mortise\root('storage/orders.txt'), "$name\n", FILE_APPEND);
    }
}
