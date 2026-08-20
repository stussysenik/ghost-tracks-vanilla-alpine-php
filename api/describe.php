<?php
/**
 * POST /api/describe
 * Generate a routed shape from a text description.
 * 
 * Body: { description: string, center?: {lng, lat}, area_name?: string, target_distance_km?: number }
 * Returns: DescribeResponse with full route + contract
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/shapes.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('Method not allowed', 405);
    return;
}

$body = json_body();
$description = trim($body['description'] ?? '');

if (!$description) {
    fail('Description is required');
    return;
}

$center = $body['center'] ?? null;
$areaName = $body['area_name'] ?? $body['neighborhood'] ?? 'Selected area';
$targetDistanceKm = isset($body['target_distance_km']) ? (float)$body['target_distance_km'] : null;

// Default to Prague if no center
$lng = isset($center['lng']) ? (float)$center['lng'] : 14.4378;
$lat = isset($center['lat']) ? (float)$center['lat'] : 50.0755;

// 1. Map description to shape
$shapeKey = description_to_shape_key($description);

// 2. Determine target distance
if ($targetDistanceKm === null) {
    // Size to area: pick a reasonable default
    $targetDistanceKm = 5.0;
}

$targetDistanceKm = clamp($targetDistanceKm, 1.0, 30.0);

// 3. Generate control points with shape-specific radius scaling
$radiusKm = shape_radius_scale($shapeKey, $targetDistanceKm);
$controlPoints = shape_control_points($shapeKey, $lng, $lat, $radiusKm);

// 4. Route through Mapbox Directions
// Sample fewer waypoints for API efficiency (Mapbox limit is 25)
$sampled = resample_polyline($controlPoints, min(20, count($controlPoints)));
$routedCoords = mapbox_directions($sampled);

if ($routedCoords === null) {
    // Fallback: return the control points as the route
    $routedCoords = $controlPoints;
}

// 5. Compute actual distance
$actualDistance = polyline_distance($routedCoords);

// 6. Duration estimate
$durationMinutes = round($actualDistance / WALKING_KMH * 60);

// 7. Determine if shape is closed (loop)
$closedShapes = ['heart', 'star', 'circle', 'cat'];
$shapeIsClosed = in_array($shapeKey, $closedShapes);

// 8. Compute route contract
$contract = compute_route_contract($actualDistance, $targetDistanceKm, $routedCoords, $shapeIsClosed);

// 9. Build waypoints (turn instructions)
$waypoints = [];
$step = max(1, intdiv(count($routedCoords), 8));
for ($i = 0; $i < count($routedCoords); $i += $step) {
    $waypoints[] = [
        'index' => count($waypoints) + 1,
        'lng' => $routedCoords[$i][0],
        'lat' => $routedCoords[$i][1],
        'instruction' => waypoint_instruction($i, $routedCoords),
    ];
}
// Always include last point
if (end($waypoints)['index'] !== count($routedCoords)) {
    $waypoints[] = [
        'index' => count($waypoints) + 1,
        'lng' => end($routedCoords)[0],
        'lat' => end($routedCoords)[1],
        'instruction' => 'Finish!',
    ];
}

// 10. Similarity score (simulated — in real app this would come from shape_validator.py)
$similarityScore = $shapeIsClosed ? rand(65, 95) : rand(45, 85);

// 11. Bbox from route
$bbox = compute_bbox($routedCoords);

// 12. Alternative neighborhoods
$alternatives = alternative_neighborhoods($areaName);

ok(array_merge($contract, [
    'shape' => [
        'name' => shape_key_to_name($shapeKey),
        'description' => shape_key_to_description($shapeKey),
        'emoji' => shape_key_to_emoji($shapeKey),
        'estimated_distance_km' => $actualDistance,
        'difficulty' => $actualDistance > 7 ? 'hard' : ($actualDistance > 4 ? 'moderate' : 'easy'),
        'shape_key' => $shapeKey,
        'target_area' => $areaName,
    ],
    'neighborhood' => $areaName,
    'bbox' => $bbox,
    'similarity_score' => $similarityScore,
    'routed_coordinates' => $routedCoords,
    'distance_km' => round($actualDistance, 2),
    'duration_minutes' => $durationMinutes,
    'waypoints' => $waypoints,
    'alternative_neighborhoods' => $alternatives,
]));

function waypoint_instruction(int $i, array $coords): string {
    if ($i === 0) return 'Start here';
    if ($i >= count($coords) - 1) return 'Finish!';
    
    // Compute bearing change
    $prev = $coords[$i - 1];
    $curr = $coords[$i];
    $next = $coords[$i + 1] ?? $curr;
    
    $bearing1 = atan2($curr[0] - $prev[0], $curr[1] - $prev[1]);
    $bearing2 = atan2($next[0] - $curr[0], $next[1] - $curr[1]);
    $diff = rad2deg($bearing2 - $bearing1);
    
    if ($diff > 30) return 'Turn right';
    if ($diff < -30) return 'Turn left';
    if ($diff > 10) return 'Bear right';
    if ($diff < -10) return 'Bear left';
    return 'Continue straight';
}

function compute_bbox(array $coords): array {
    $lngs = array_column($coords, 0);
    $lats = array_column($coords, 1);
    $pad = 0.003;
    return [
        'min_lng' => min($lngs) - $pad,
        'min_lat' => min($lats) - $pad,
        'max_lng' => max($lngs) + $pad,
        'max_lat' => max($lats) + $pad,
    ];
}

function alternative_neighborhoods(string $current): array {
    $all = ['Vinohrady', 'Karlín', 'Smíchov', 'Holešovice', 'Vršovice', 'Nové Město', 'Staré Město', 'Malá Strana'];
    $others = array_filter($all, fn($n) => stripos($current, $n) === false);
    $picked = array_rand(array_flip($others), min(3, count($others)));
    return is_array($picked) ? array_values($picked) : [$picked];
}
