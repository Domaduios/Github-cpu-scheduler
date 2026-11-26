<?php
$root = dirname(__DIR__);
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$clean = ltrim($uri, '/');
if ($clean === '' || $clean === 'index.php') {
    header('Content-Type: text/html; charset=utf-8');
    $entry = $root . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'index.php';
    chdir(dirname($entry));
    require $entry;
    exit;
}

$target = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean);
if (is_file($target) && str_starts_with(realpath($target), realpath($root))) {
    if (str_ends_with($target, '.css')) {
        header('Content-Type: text/css; charset=utf-8');
        readfile($target);
        exit;
    }
    if (str_ends_with($target, '.js')) {
        header('Content-Type: application/javascript; charset=utf-8');
        readfile($target);
        exit;
    }
    if (str_ends_with($target, '.php')) {
        chdir(dirname($target));
        require $target;
        exit;
    }
}

http_response_code(404);
echo '404 Not Found';
