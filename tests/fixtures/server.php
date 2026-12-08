<?php
// Test server for ClientTest: echoes the request, or answers with the status in the path (/status/500).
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
]);
