<?php
/**
 * Bootstrap — config, helpers, shared logic.
 */

// Error display during dev
error_reporting(E_ALL);
ini_set('display_errors', '1');

// Config
define('MAPBOX_TOKEN', 'pk.eyJ1IjoiaXRzbXh6b3UiLCJhIjoiY21xNnBqeWZ3MDNxNjJ0cTRvMTI5cDNsayJ9.SsE5jqYiC8n2k5Id5GTlkQ');
define('MAPBOX_BASE', 'https://api.mapbox.com');
define('WALKING_KMH', 5.0);

// CORS for API
if (isset($_SERVER['REQUEST_URI']) && strpos($_SERVER['REQUEST_URI'], '/api/') === 0) {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Content-Type: application/json');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

// Helpers
if (!function_exists('json_body')) {
    function json_body(): array {
        $raw = file_get_contents('php://input');
        return json_decode($raw, true) ?? [];
    }
}

if (!function_exists('ok')) {
    function ok(array $data): void {
        echo json_encode($data);
    }
}

if (!function_exists('fail')) {
    function fail(string|array $msg, int $code = 400): void {
        http_response_code($code);
        if (is_array($msg)) {
            echo json_encode($msg);
        } else {
            echo json_encode(['error' => $msg, 'detail' => $msg]);
        }
    }
}

if (!function_exists('clamp')) {
    function clamp(float $v, float $min, float $max): float {
        return max($min, min($max, $v));
    }
}

/**
 * Haversine distance in km between two [lng, lat] points.
 */
function haversine_km(array $a, array $b): float {
    $R = 6371;
    $dLat = deg2rad($b[1] - $a[1]);
    $dLng = deg2rad($b[0] - $a[0]);
    $lat1 = deg2rad($a[1]);
    $lat2 = deg2rad($b[1]);
    $x = sin($dLat/2)**2 + cos($lat1)*cos($lat2)*sin($dLng/2)**2;
    return $R * 2 * atan2(sqrt($x), sqrt(max(0, 1-$x)));
}

/**
 * Total distance in km along a polyline of [lng, lat] coords.
 */
function polyline_distance(array $coords): float {
    $total = 0;
    for ($i = 1; $i < count($coords); $i++) {
        $total += haversine_km($coords[$i-1], $coords[$i]);
    }
    return $total;
}

/**
 * Resample a polyline to N evenly-spaced points (arc-length parameterization).
 */
function resample_polyline(array $coords, int $n): array {
    if (count($coords) < 2 || $n < 2) return $coords;
    
    // cumulative distances
    $cumul = [0];
    for ($i = 1; $i < count($coords); $i++) {
        $cumul[] = $cumul[$i-1] + haversine_km($coords[$i-1], $coords[$i]);
    }
    $total = end($cumul);
    if ($total <= 0) return array_fill(0, $n, $coords[0]);
    
    $result = [];
    $step = $total / ($n - 1);
    $segIdx = 0;
    
    for ($i = 0; $i < $n; $i++) {
        $target = $i * $step;
        while ($segIdx < count($cumul) - 2 && $cumul[$segIdx + 1] < $target) {
            $segIdx++;
        }
        $segLen = $cumul[$segIdx + 1] - $cumul[$segIdx];
        $t = $segLen > 0 ? ($target - $cumul[$segIdx]) / $segLen : 0;
        $t = max(0.0, min(1.0, $t));
        $result[] = [
            $coords[$segIdx][0] + $t * ($coords[$segIdx + 1][0] - $coords[$segIdx][0]),
            $coords[$segIdx][1] + $t * ($coords[$segIdx + 1][1] - $coords[$segIdx][1]),
        ];
    }
    return $result;
}

/**
 * Calculate geometric radius for a shape given target distance.
 */
function shape_radius_scale(string $shape, float $targetDistanceKm): float {
    // Multipliers map target perimeter distance to base radial scale
    $multipliers = [
        'heart' => 5.6,
        'star' => 6.9,
        'circle' => 2 * M_PI,
        'letter-m' => 4.2,
        'cat' => 7.45,
        'spiral' => 6.28,
    ];
    $factor = $multipliers[$shape] ?? (2 * M_PI);
    return max(0.1, $targetDistanceKm / $factor);
}

/**
 * Generate control points for a named shape centered at (lng, lat) with given radius in km.
 * Returns array of [lng, lat] control points.
 * Correctly accounts for latitude cosine scaling on longitude.
 */
function shape_control_points(string $shape, float $lng, float $lat, float $radiusKm): array {
    $points = [];
    $n = 64;
    $cosLat = cos(deg2rad($lat));
    if (abs($cosLat) < 0.001) $cosLat = 0.001; // Pole guard
    
    $degPerKmLat = 1 / 111.32;
    $degPerKmLng = 1 / (111.32 * $cosLat);
    
    switch ($shape) {
        case 'heart':
            for ($i = 0; $i < $n; $i++) {
                $t = 2 * M_PI * $i / $n;
                $x = 16 * pow(sin($t), 3);
                $y = 13 * cos($t) - 5 * cos(2*$t) - 2 * cos(3*$t) - cos(4*$t);
                $points[] = [
                    $lng + ($x / 17) * $radiusKm * $degPerKmLng,
                    $lat + ($y / 17) * $radiusKm * $degPerKmLat
                ];
            }
            break;
            
        case 'star':
            // 5-point star (10 vertices)
            for ($i = 0; $i < 10; $i++) {
                $angle = M_PI / 2 + $i * M_PI / 5;
                $r = ($i % 2 === 0) ? $radiusKm : $radiusKm * 0.38;
                $points[] = [
                    $lng + $r * cos($angle) * $degPerKmLng,
                    $lat - $r * sin($angle) * $degPerKmLat
                ];
            }
            // Close star loop
            $points[] = $points[0];
            break;
            
        case 'circle':
            for ($i = 0; $i < $n; $i++) {
                $t = 2 * M_PI * $i / $n;
                $points[] = [
                    $lng + $radiusKm * cos($t) * $degPerKmLng,
                    $lat + $radiusKm * sin($t) * $degPerKmLat
                ];
            }
            $points[] = $points[0];
            break;
            
        case 'letter-m':
            $w = $radiusKm * $degPerKmLng;
            $h = $radiusKm * $degPerKmLat;
            $pts = [
                [-0.5, -0.5], [-0.5, 0.5], [-0.25, 0.1], [0, 0.5],
                [0.25, 0.1], [0.5, 0.5], [0.5, -0.5]
            ];
            foreach ($pts as $p) {
                $points[] = [$lng + $p[0] * $w, $lat + $p[1] * $h];
            }
            break;
            
        case 'cat':
            // Cat face silhouette with pointy ears
            for ($i = 0; $i < $n; $i++) {
                $t = 2 * M_PI * $i / $n;
                $r = $radiusKm * (1 + 0.28 * cos(3*$t));
                $points[] = [
                    $lng + $r * cos($t) * $degPerKmLng,
                    $lat + $r * sin($t) * $degPerKmLat
                ];
            }
            $points[] = $points[0];
            break;
            
        case 'spiral':
            for ($i = 0; $i < $n; $i++) {
                $t = 4 * M_PI * $i / $n;
                $r = $radiusKm * ($i / $n);
                $points[] = [
                    $lng + $r * cos($t) * $degPerKmLng,
                    $lat + $r * sin($t) * $degPerKmLat
                ];
            }
            break;
            
        default: // blob / generic
            for ($i = 0; $i < $n; $i++) {
                $t = 2 * M_PI * $i / $n;
                $r = $radiusKm * (1 + 0.2 * sin(5*$t));
                $points[] = [
                    $lng + $r * cos($t) * $degPerKmLng,
                    $lat + $r * sin($t) * $degPerKmLat
                ];
            }
            $points[] = $points[0];
    }
    
    return $points;
}

/**
 * Mapbox Directions API — route through waypoints.
 * Returns array of [lng, lat] coordinates or null on failure.
 */
function mapbox_directions(array $waypoints, string $profile = 'mapbox/walking'): ?array {
    if (count($waypoints) < 2) return null;
    
    $coords = implode(';', array_map(fn($p) => "{$p[0]},{$p[1]}", $waypoints));
    $url = MAPBOX_BASE . "/directions/v5/{$profile}/{$coords}" 
         . "?access_token=" . MAPBOX_TOKEN
         . "&geometries=geojson&overview=full&steps=true";
    
    $ctx = stream_context_create(['http' => ['timeout' => 15]]);
    $resp = @file_get_contents($url, false, $ctx);
    
    if ($resp === false) return null;
    $data = json_decode($resp, true);
    
    if (empty($data['routes'][0]['geometry']['coordinates'])) return null;
    return $data['routes'][0]['geometry']['coordinates'];
}

/**
 * Mapbox Geocoding — forward search.
 */
function mapbox_geocode(string $query, int $limit = 5): array {
    $url = MAPBOX_BASE . "/geocoding/v5/mapbox.places/" . urlencode($query) . ".json"
         . "?access_token=" . MAPBOX_TOKEN
         . "&limit={$limit}&language=en&types=place,locality,neighborhood,district,address";
    
    $ctx = stream_context_create(['http' => ['timeout' => 10]]);
    $resp = @file_get_contents($url, false, $ctx);
    
    if ($resp === false) return [];
    $data = json_decode($resp, true);
    
    $results = [];
    foreach ($data['features'] ?? [] as $f) {
        if (!is_array($f['center'] ?? null)) continue;
        $results[] = [
            'lng' => $f['center'][0],
            'lat' => $f['center'][1],
            'label' => $f['place_name'],
        ];
    }
    return $results;
}

/**
 * Reverse geocode a coordinate.
 */
function mapbox_reverse_geocode(float $lng, float $lat): string {
    $url = MAPBOX_BASE . "/geocoding/v5/mapbox.places/{$lng},{$lat}.json"
         . "?access_token=" . MAPBOX_TOKEN
         . "&limit=1&language=en&types=neighborhood,locality,place,address";
    
    $ctx = stream_context_create(['http' => ['timeout' => 10]]);
    $resp = @file_get_contents($url, false, $ctx);
    
    if ($resp === false) return "Pin (" . round($lat, 3) . ", " . round($lng, 3) . ")";
    $data = json_decode($resp, true);
    return $data['features'][0]['place_name'] ?? "Pin (" . round($lat, 3) . ", " . round($lng, 3) . ")";
}

/**
 * Compute the route contract — the runnable-route grading logic.
 * Ported from route-contract.ts
 */
function compute_route_contract(float $distanceKm, ?float $targetDistanceKm, array $coords, bool $shapeIsClosed): array {
    // Repeat ratio: fraction of segments that retrace prior ground
    $repeatRatio = compute_repeat_ratio($coords);
    
    // Loop closure
    $isLoop = false;
    if ($shapeIsClosed && count($coords) > 2) {
        $first = $coords[0];
        $last = end($coords);
        $gap = haversine_km($first, $last);
        // Closed if gap within 5% of distance or within 100m for short routes
        $tolerance = max(0.1, $distanceKm * 0.05);
        $isLoop = ($gap <= $tolerance);
    }
    
    // Best effort: true if target was specified but actual deviated by >15%
    $bestEffort = false;
    if ($targetDistanceKm !== null && $targetDistanceKm > 0) {
        $delta = abs($distanceKm - $targetDistanceKm);
        if (($delta / $targetDistanceKm) > 0.15) {
            $bestEffort = true;
        }
    }
    
    return [
        'target_distance_km' => $targetDistanceKm,
        'best_effort' => $bestEffort,
        'repeat_ratio' => round($repeatRatio, 4),
        'is_loop' => $isLoop,
        'shape_is_closed' => $shapeIsClosed,
    ];
}

/**
 * Compute repeat ratio — fraction of route retracing ground already covered.
 */
function compute_repeat_ratio(array $coords): float {
    $n = count($coords);
    if ($n < 4) return 0.0;
    
    // Compute cumulative polyline distances
    $cumul = [0.0];
    for ($k = 1; $k < $n; $k++) {
        $cumul[] = $cumul[$k-1] + haversine_km($coords[$k-1], $coords[$k]);
    }
    $totalDist = end($cumul);
    if ($totalDist <= 0) return 0.0;
    
    $threshold = 0.05; // 50m proximity
    $retraceCount = 0;
    
    for ($i = 2; $i < $n; $i++) {
        for ($j = 0; $j < $i - 1; $j++) {
            // Ignore trivial loop closure endpoints
            if ($i === $n - 1 && $j === 0) continue;
            
            // Only count if point is physically close AND path separation along route is > 100m
            $pathSep = $cumul[$i] - $cumul[$j];
            if ($pathSep > 0.10 && haversine_km($coords[$i], $coords[$j]) < $threshold) {
                $retraceCount++;
                break;
            }
        }
    }
    
    return $n > 2 ? round($retraceCount / ($n - 2), 4) : 0.0;
}

/**
 * Generate GPX XML from coordinates.
 */
function generate_gpx(string $name, array $coords): string {
    $xml = new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><gpx version="1.1" creator="Ghost Tracks" xmlns="http://www.topografix.com/GPX/1/1"></gpx>');
    $trk = $xml->addChild('trk');
    $trk->addChild('name', htmlspecialchars($name, ENT_QUOTES | ENT_XML1, 'UTF-8'));
    $seg = $trk->addChild('trkseg');
    
    foreach ($coords as $c) {
        $pt = $seg->addChild('trkpt');
        $pt->addAttribute('lat', (string) round($c[1], 7));
        $pt->addAttribute('lon', (string) round($c[0], 7));
    }
    
    return $xml->asXML();
}
