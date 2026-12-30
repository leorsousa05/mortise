<?php
// The router script of "mortise dev": every request comes here.
require getenv('MORTISE_AUTOLOAD');

$server = new Mortise\Build\DevServer(getenv('MORTISE_ROOT'), getenv('MORTISE_URL'));
$response = $server->handle(Mortise\Http\Request::fromGlobals($_SERVER, $_GET, $_POST));
http_response_code($response->status);
foreach ($response->headers as $name => $value) {
    header("$name: $value");
}
echo $response->body;
