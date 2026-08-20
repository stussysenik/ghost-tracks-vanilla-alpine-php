<?php
/**
 * POST /api/area/check
 * Check street density for a dropped pin.
 * 
 * Body: { center: {lng, lat}, target_distance_km: number }
 * Returns: { ok: bool, bbox: {...}, way_count: int, message: string }
 */

require_once __DIR__ . '/../includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('Method not allowed', 405);
    return;
}

$body = json_body();
$center = $body['center'] ?? null;

if (!$center) {
    fail('Center is required');
    return;
}

// Use Mapbox Tilequery API to count nearby roads
$lng = $center['lng'];
$lat = $center['lat'];
$radius = (int)(($body['target_distance_km'] ?? 5) * 500); // meters

$url = MAPBOX_BASE . "/v4/mapbox.mapbox-streets-v8/tilequery/{$lng},{$lat}.json"
     . "?access_token=" . MAPBOX_TOKEN
     . "&radius={$radius}&limit=50&layers=road";

$ctx = stream_context_create(['http' => ['timeout' => 10]]);
$resp = @file_get_contents($url, false, $ctx);

$wayCount = 0;
$ok = true;
$message = 'Good street density';

if ($resp !== false) {
    $data = json_decode($resp, true);
    $wayCount = count($data['features'] ?? []);
    $ok = $wayCount >= 10;
    $message = $ok 
        ? "Good street density ({$wayCount} roads nearby)" 
        : "Sparse area — only {$wayCount} roads found. Try a more urban location.";
} else {
    $message = 'Could not verify street density — proceeding anyway';
}

// Compute bbox
$dist = (float)($body['target_distance_km'] ?? 5);
$cosLat = max(0.001, cos(deg2rad($lat)));
$deltaLat = $dist / 111.32;
$deltaLng = $dist / (111.32 * $cosLat);
$bbox = [
    'min_lng' => $lng - $deltaLng,
    'min_lat' => $lat - $deltaLat,
    'max_lng' => $lng + $deltaLng,
    'max_lat' => $lat + $deltaLat,
];

ok([
    'ok' => $ok,
    'bbox' => $bbox,
    'way_count' => $wayCount,
    'message' => $message,
]);
