<?php
// CI unified router for PHP built-in server:
// Serves /tourcompanion/api/*.php -> backend/api/*.php
// Serves /tourcompanion/*        -> web-app/dist/*
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if (preg_match('#^/tourcompanion/api/([a-zA-Z0-9_-]+\.php)$#', $uri, $m)) {
    $target = __DIR__ . '/../backend/api/' . $m[1];
    if (is_file($target)) {
        require $target;
        return true;
    }
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['status' => 'error', 'message' => 'API endpoint not found']);
    return true;
}

if (strpos($uri, '/tourcompanion') === 0) {
    $rel = substr($uri, strlen('/tourcompanion'));
    if ($rel === '' || $rel === '/') {
        $rel = '/index.html';
    }
    $distFile = realpath(__DIR__ . '/../web-app/dist' . $rel);
    $distRoot = realpath(__DIR__ . '/../web-app/dist');
    if ($distFile && $distRoot && strpos($distFile, $distRoot) === 0 && is_file($distFile)) {
        $ext = pathinfo($distFile, PATHINFO_EXTENSION);
        $mime = [
            'html' => 'text/html; charset=utf-8',
            'js' => 'application/javascript; charset=utf-8',
            'css' => 'text/css; charset=utf-8',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'svg' => 'image/svg+xml',
            'json' => 'application/json',
        ][$ext] ?? 'application/octet-stream';
        header("Content-Type: $mime");
        readfile($distFile);
        return true;
    }
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/../web-app/dist/index.html');
    return true;
}

http_response_code(404);
echo 'Not Found';
return true;
