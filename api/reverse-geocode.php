<?php
/**
 * GET /api/reverse-geocode?lng=...&lat=...
 * Reverse geocoding via Mapbox.
 */

require_once __DIR__ . '/../includes/bootstrap.php';

$lng = (float)($_GET['lng'] ?? 0);
$lat = (float)($_GET['lat'] ?? 0);

if (!$lng || !$lat) {
    fail('lng and lat are required');
    return;
}

$label = mapbox_reverse_geocode($lng, $lat);
ok(['label' => $label]);
