<?php

declare(strict_types=1);

use Symfony\Component\HttpFoundation\Request;

assert(isset(
    $_SERVER['REQUEST_METHOD'],
    $_SERVER['REQUEST_URI'],
    $_SERVER['HTTP_HOST'],
    $_SERVER['HTTPS'],
    $_SERVER['HTTP_X_MAX_BOT_API_SECRET'],
    $_SERVER['CONTENT_LENGTH'],
));

header('Content-Type: text/plain');
if ($_SERVER['REQUEST_URI'] === '/fail/100') {
    echo "CGI failure output.\n\n";
    file_put_contents('php://stderr', "CGI error detail.\n\n \t\r\n");

    exit(7);
}

if ($_SERVER['REQUEST_URI'] === '/settings/100') {
    echo htmlspecialchars(json_encode([
        'memory_limit' => ini_get('memory_limit'),
        'include_path' => ini_get('include_path'),
    ], JSON_THROW_ON_ERROR));

    return;
}

if ($_SERVER['REQUEST_URI'] === '/reject/100') {
    http_response_code(403);
}

if ($_SERVER['REQUEST_URI'] === '/sub/max/webhook/100') {
    require dirname(__DIR__, 3) . '/vendor/autoload.php';

    $request = Request::createFromGlobals();
    echo $request->getPathInfo() . "\n\n";

    return;
}

echo htmlspecialchars(json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
    'host' => $_SERVER['HTTP_HOST'],
    'https' => $_SERVER['HTTPS'],
    'secret' => $_SERVER['HTTP_X_MAX_BOT_API_SECRET'],
    'length' => $_SERVER['CONTENT_LENGTH'],
    'body' => file_get_contents('php://input'),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
