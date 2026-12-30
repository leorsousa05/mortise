<?php
// Written by `mortise build`. Edit the sources, not this file.

// Errors go to the log, never to a visitor; traces must not record what a visitor typed.
ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');

// The folder uploaded beside the web root. Change this line if your host puts it elsewhere.
$private = __DIR__ . '/../private';

require "$private/vendor/autoload.php";
(new Mortise\Http\App($private))->serve();
