<?php
/**
 * GET /api/geocode?q=...&limit=5
 * Forward geocoding via Mapbox.
 */

require_once __DIR__ . '/../includes/bootstrap.php';

$query = $_GET['q'] ?? '';
$limit = (int)($_GET['limit'] ?? 5);

if (strlen($query) < 2) {
    ok(['results' => []]);
    return;
}

$results = mapbox_geocode($query, $limit);
ok(['results' => $results]);
