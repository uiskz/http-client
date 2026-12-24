<?php
// Test server for ClientTest: echoes the request, or answers with the status in the path (/status/500), redirects
// (/redirect) or answers after the seconds in the path (/sleep/2).
if ($_SERVER['REQUEST_URI'] === '/redirect') {
    header('Location: /api/redirected', true, 302);
    return;
}
if (preg_match('~^/sleep/(\d+)~', $_SERVER['REQUEST_URI'], $match) === 1) {
    sleep((int)$match[1]);
}
if (preg_match('~^/status/(\d{3})~', $_SERVER['REQUEST_URI'], $match) === 1) {
    http_response_code((int)$match[1]);
    echo 'failed';
    return;
}
header('Content-Type: application/json');
header('Set-Cookie: session=server-secret');
echo json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH),
    'body' => file_get_contents('php://input'),
    'host' => $_SERVER['HTTP_HOST'] ?? '',
]);
