<?php
/**
 * POST /api/generate
 * Generate shape route ideas for a selected area.
 * 
 * Body: { center: {lng, lat}, area_name?: string, target_distance_km?: number, count?: number }
 * Returns: { ideas: ShapeIdea[], neighborhood: string, bbox: {...} }
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/shapes.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('Method not allowed', 405);
    return;
}

$body = json_body();
$center = $body['center'] ?? null;

if (!$center || !isset($center['lng'], $center['lat'])) {
    fail('Center {lng, lat} is required');
    return;
}

$areaName = $body['area_name'] ?? "Pin ({$center['lat']}, {$center['lng']})";
$count = (int)($body['count'] ?? 3);
$count = clamp($count, 1, 6);

$ideas = generate_shape_ideas($center['lng'], $center['lat'], $areaName, $count);

// Compute bbox from ideas
$bbox = [
    'min_lng' => $center['lng'] - 0.02,
    'min_lat' => $center['lat'] - 0.015,
    'max_lng' => $center['lng'] + 0.02,
    'max_lat' => $center['lat'] + 0.015,
];

ok([
    'ideas' => $ideas,
    'neighborhood' => $areaName,
    'bbox' => $bbox,
]);
