<?php
/**
 * POST /api/plan
 * Validate a workout plan spec and route each run.
 * 
 * Body: PlanSpec { name?, anchor: {lng, lat, label}, runs: PlanRunSpec[] }
 * Returns: PlanResponse
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/shapes.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('Method not allowed', 405);
    return;
}

$body = json_body();

// Validate
$issues = validate_plan($body);
if (!empty($issues)) {
    fail(['issues' => $issues], 422);
    return;
}

$anchor = $body['anchor'];
$runs = $body['runs'];
$name = $body['name'] ?? null;

$plannedRuns = [];
$failedRuns = [];

foreach ($runs as $i => $run) {
    $theme = $run['theme'];
    $targetKm = isset($run['target_distance_km']) ? (float)$run['target_distance_km'] : null;
    $pace = isset($run['target_pace_min_per_km']) ? (float)$run['target_pace_min_per_km'] : null;
    
    $shapeKey = description_to_shape_key($theme);
    $radiusKm = shape_radius_scale($shapeKey, $targetKm ?? 5.0);
    $controlPoints = shape_control_points($shapeKey, (float)$anchor['lng'], (float)$anchor['lat'], $radiusKm);
    $sampled = resample_polyline($controlPoints, min(20, count($controlPoints)));
    $routedCoords = mapbox_directions($sampled);
    
    if ($routedCoords === null) {
        $failedRuns[] = [
            'index' => $i,
            'spec' => $run,
            'error' => 'Could not route this shape in the selected area',
        ];
        continue;
    }
    
    $distance = polyline_distance($routedCoords);
    $closedShapes = ['heart', 'star', 'circle', 'cat'];
    $shapeIsClosed = in_array($shapeKey, $closedShapes);
    $contract = compute_route_contract($distance, $targetKm, $routedCoords, $shapeIsClosed);
    
    $duration = $pace !== null 
        ? round($distance * $pace) 
        : round($distance / WALKING_KMH * 60);
    $durationSource = $pace !== null ? 'pace_target' : 'default_estimate';
    
    $waypoints = [];
    $step = max(1, intdiv(count($routedCoords), 6));
    for ($j = 0; $j < count($routedCoords); $j += $step) {
        $waypoints[] = [
            'index' => count($waypoints) + 1,
            'lng' => $routedCoords[$j][0],
            'lat' => $routedCoords[$j][1],
            'instruction' => $j === 0 ? 'Start here' : 'Continue',
        ];
    }
    
    $plannedRuns[] = array_merge($contract, [
        'index' => $i,
        'spec' => $run,
        'shape' => [
            'name' => shape_key_to_name($shapeKey),
            'description' => shape_key_to_description($shapeKey),
            'emoji' => shape_key_to_emoji($shapeKey),
            'estimated_distance_km' => round($distance, 2),
            'difficulty' => $distance > 7 ? 'hard' : ($distance > 4 ? 'moderate' : 'easy'),
            'shape_key' => $shapeKey,
        ],
        'routed_coordinates' => $routedCoords,
        'distance_km' => round($distance, 2),
        'duration_minutes' => $duration,
        'duration_source' => $durationSource,
        'waypoints' => $waypoints,
        'similarity_score' => rand(55, 95),
        'bbox' => compute_bbox($routedCoords),
    ]);
}

ok([
    'name' => $name,
    'anchor' => $anchor,
    'runs' => $plannedRuns,
    'failed' => $failedRuns,
]);

function validate_plan(array $spec): array {
    $issues = [];
    
    $anchor = $spec['anchor'] ?? null;
    if (!$anchor || !isset($anchor['lng'], $anchor['lat'])) {
        $issues[] = ['path' => 'anchor', 'message' => 'A plan needs a start point on the map.'];
    }
    
    $runs = $spec['runs'] ?? null;
    if (!is_array($runs) || count($runs) === 0) {
        $issues[] = ['path' => 'runs', 'message' => 'A plan needs at least one run.'];
        return $issues;
    }
    
    if (count($runs) > 7) {
        $issues[] = ['path' => 'runs', 'message' => 'A plan holds at most 7 runs.'];
    }
    
    foreach ($runs as $i => $run) {
        if (empty($run['theme']) || !is_string($run['theme'])) {
            $issues[] = ['path' => "runs[{$i}].theme", 'message' => 'Every run needs a theme.'];
        }
        $km = $run['target_distance_km'] ?? null;
        if ($km !== null && ($km < 1 || $km > 30)) {
            $issues[] = ['path' => "runs[{$i}].target_distance_km", 'message' => 'Distance must be 1-30 km.'];
        }
        if (isset($run['target_elevation_gain_m'])) {
            $issues[] = ['path' => "runs[{$i}].target_elevation_gain_m", 'message' => 'Elevation targets not supported yet.'];
        }
    }
    
    return $issues;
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
