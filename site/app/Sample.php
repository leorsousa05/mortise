<?php
/** The source shown beside the running component. It must stay the same as components/Hello.mor. */
final class Sample
{
    public static function hello(): string
    {
        return file_get_contents(__DIR__ . '/hello.txt');
    }
}
