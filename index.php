<?php
/**
 * Ghost Tracks — Vanilla PHP + Alpine.js + UnoCSS/Tachyons + jQuery
 * 
 * Front controller. Routes all requests through here.
 * API endpoints live in /api/*.php
 * Everything else renders the SPA shell.
 */

require_once __DIR__ . '/includes/bootstrap.php';

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

// API routing
if (preg_match('#^/api/(.+)$#', $path, $m)) {
    $endpoint = $m[1];
    $file = __DIR__ . "/api/{$endpoint}.php";
    if (file_exists($file)) {
        require $file;
        exit;
    }
    http_response_code(404);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Not found', 'path' => $path]);
    exit;
}

// SPA shell — everything else renders the app
require __DIR__ . '/templates/app.php';
