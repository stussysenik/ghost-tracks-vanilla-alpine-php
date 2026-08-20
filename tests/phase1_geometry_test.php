<?php
/**
 * Phase 1: Shape Geometry & Geodesy Unit Tests
 * Tests parametric coordinate generation, Mercator isotropic scaling, and bounds.
 */

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/shapes.php';

$passed = 0;
$failed = 0;

function assert_test(string $name, bool $condition, ?string $details = null): void {
    global $passed, $failed;
    if ($condition) {
        echo "  \033[32m✔\033[0m {$name}\n";
        $passed++;
    } else {
        echo "  \033[31m✖\033[0m {$name}" . ($details ? " - {$details}" : "") . "\n";
        $failed++;
    }
}

echo "\n\033[1;34m=== Phase 1: Geometry & Parametric Shape Generation ===\033[0m\n";

// 1. Check all shape types produce valid non-empty coordinates
$shapes = ['heart', 'star', 'circle', 'letter-m', 'cat', 'spiral', 'blob'];
$testLng = 14.4378;
$testLat = 50.0755;
$testRadius = 1.0;

foreach ($shapes as $s) {
    $pts = shape_control_points($s, $testLng, $testLat, $testRadius);
    assert_test("Shape '{$s}' produces control points", count($pts) >= 7);
    
    // Check all points are valid numeric [lng, lat]
    $allValid = true;
    foreach ($pts as $pt) {
        if (!is_array($pt) || count($pt) !== 2 || !is_numeric($pt[0]) || !is_numeric($pt[1])) {
            $allValid = false;
            break;
        }
        if (abs($pt[0] - $testLng) > 1.0 || abs($pt[1] - $testLat) > 1.0) {
            $allValid = false;
            break;
        }
    }
    assert_test("Shape '{$s}' coordinates are valid and bounded near center", $allValid);
}

// 2. Test Mercator aspect ratio isotropy across latitudes (Equator vs Mid-latitude vs High-latitude)
// For a circle of radius R, the max delta north-south and east-west in km must equal 2*R
$testLats = [0.0, 30.0, 50.0, 65.0]; // Equator, Cairo, Prague, Reykjavik
foreach ($testLats as $lat) {
    $circlePts = shape_control_points('circle', 0.0, $lat, 2.0); // radius 2km -> diameter 4km
    $lngs = array_column($circlePts, 0);
    $lats = array_column($circlePts, 1);
    
    $widthKm = (max($lngs) - min($lngs)) * 111.32 * cos(deg2rad($lat));
    $heightKm = (max($lats) - min($lats)) * 111.32;
    
    $aspectRatio = $widthKm / $heightKm;
    $isIsotropic = abs($aspectRatio - 1.0) < 0.05;
    assert_test("Circle geometry is isotropic at lat={$lat}° (width=" . round($widthKm, 2) . "km, height=" . round($heightKm, 2) . "km, ratio=" . round($aspectRatio, 3) . ")", $isIsotropic);
}

// 3. Test Keyword Mapping
$keywords = [
    'I want a love route for valentine' => 'heart',
    'draw a five-pointed star' => 'star',
    'a big loop or ring' => 'circle',
    'letter M across the hills' => 'letter-m',
    'a cute kitty cat' => 'cat',
    'a swirl vortex' => 'spiral',
];
foreach ($keywords as $desc => $expectedShape) {
    $mapped = description_to_shape_key($desc);
    assert_test("Description '{$desc}' maps to '{$expectedShape}'", $mapped === $expectedShape);
}

// 4. Test Shape Radius Scaling
foreach (['heart', 'star', 'circle', 'letter-m', 'cat', 'spiral'] as $s) {
    $r5k = shape_radius_scale($s, 5.0);
    $r10k = shape_radius_scale($s, 10.0);
    assert_test("Shape '{$s}' scales linearly with target distance", abs($r10k - 2 * $r5k) < 0.001);
}

echo "Phase 1: {$passed} passed, {$failed} failed.\n";
if ($failed > 0) exit(1);
