<?php
/**
 * Phase 3: Route Contract & Validation Tests
 * Tests repeat ratio, loop closure, best_effort thresholds, and GPX generation.
 */

require_once __DIR__ . '/../includes/bootstrap.php';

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

echo "\n\033[1;34m=== Phase 3: Route Contract & GPX Export ===\033[0m\n";

// 1. Clean loop (circle): repeat_ratio should be ~0.0 and is_loop should be true
$circle = shape_control_points('circle', 14.4, 50.0, 1.0);
$circleDist = polyline_distance($circle);
$contractCircle = compute_route_contract($circleDist, 6.0, $circle, true);

assert_test("Circle loop closure is_loop is true", $contractCircle['is_loop'] === true);
assert_test("Circle repeat ratio is clean (< 5%)", $contractCircle['repeat_ratio'] < 0.05);
assert_test("Circle distance within 15% is best_effort=false", $contractCircle['best_effort'] === false);

// 2. Open shape (Letter M): shape_is_closed=false, is_loop should be false
$letterM = shape_control_points('letter-m', 14.4, 50.0, 1.0);
$mDist = polyline_distance($letterM);
$contractM = compute_route_contract($mDist, 4.0, $letterM, false);

assert_test("Open shape Letter-M has shape_is_closed=false", $contractM['shape_is_closed'] === false);
assert_test("Open shape Letter-M is_loop is false", $contractM['is_loop'] === false);

// 3. Out-and-back route: walks 1km East then turns around and walks 1km West along exact same line
$outAndBack = [];
$dLng = 1.0 / (111.32 * cos(deg2rad(50.0)));
for ($i = 0; $i <= 10; $i++) {
    $outAndBack[] = [14.4 + ($i / 10) * $dLng, 50.0];
}
for ($i = 9; $i >= 0; $i--) {
    $outAndBack[] = [14.4 + ($i / 10) * $dLng, 50.0];
}
$outAndBackDist = polyline_distance($outAndBack);
$contractOutAndBack = compute_route_contract($outAndBackDist, 2.0, $outAndBack, false);

assert_test("Out-and-back route detects high repeat ratio (>= 40%) (actual: " . round($contractOutAndBack['repeat_ratio'] * 100, 1) . "%)", $contractOutAndBack['repeat_ratio'] >= 0.40);

// 4. Best effort flag when distance deviates by >15%
$contractBestEffort = compute_route_contract(10.0, 5.0, $circle, true); // Actual 10km, target 5km (100% off)
assert_test("Distance mismatch >15% triggers best_effort=true", $contractBestEffort['best_effort'] === true);

$contractOnTarget = compute_route_contract(5.2, 5.0, $circle, true); // Actual 5.2km, target 5.0km (4% off)
assert_test("Distance match within 15% has best_effort=false", $contractOnTarget['best_effort'] === false);

// 5. GPX Export Generation
$gpxXml = generate_gpx('My Morning Heart Run', $circle);
assert_test("GPX output starts with valid XML declaration", str_contains($gpxXml, '<?xml version="1.0"'));
assert_test("GPX output includes track name", str_contains($gpxXml, '<name>My Morning Heart Run</name>'));
assert_test("GPX output includes trkpt coordinates", str_contains($gpxXml, '<trkpt lat=') && str_contains($gpxXml, 'lon='));

// Validate GPX can be parsed by SimpleXMLElement without errors
$parsedGpx = simplexml_load_string($gpxXml);
assert_test("GPX XML is well-formed and parseable", $parsedGpx !== false);
assert_test("GPX contains track segment with matching point count", count($parsedGpx->trk->trkseg->trkpt) === count($circle));

echo "Phase 3: {$passed} passed, {$failed} failed.\n";
if ($failed > 0) exit(1);
