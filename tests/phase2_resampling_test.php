<?php
/**
 * Phase 2: Polyline & Arc-Length Resampling Tests
 * Tests geodesic distance, polyline interpolation, and arc-length uniformity.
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

echo "\n\033[1;34m=== Phase 2: Geodesic Math & Polyline Resampling ===\033[0m\n";

// 1. Known ground-truth haversine distance
// London Big Ben (-0.1246, 51.5007) to Paris Eiffel Tower (2.2945, 48.8584) ~ 340.5 km
$bigBen = [-0.1246, 51.5007];
$eiffelTower = [2.2945, 48.8584];
$distLondonParis = haversine_km($bigBen, $eiffelTower);
assert_test("Haversine distance London -> Paris is ~340-345 km (actual: " . round($distLondonParis, 1) . " km)", abs($distLondonParis - 342.5) < 3.0);

// Same point distance is 0
$distSelf = haversine_km($bigBen, $bigBen);
assert_test("Haversine distance to self is 0.0", $distSelf === 0.0 || $distSelf < 0.0001);

// 2. Polyline distance along a known square: 1km East, 1km North, 1km West, 1km South = 4km
$lat = 50.0;
$lng = 14.0;
$dLat = 1.0 / 111.32;
$dLng = 1.0 / (111.32 * cos(deg2rad($lat)));
$square = [
    [$lng, $lat],
    [$lng + $dLng, $lat],
    [$lng + $dLng, $lat + $dLat],
    [$lng, $lat + $dLat],
    [$lng, $lat]
];
$squareDist = polyline_distance($square);
assert_test("Polyline distance along 1km x 1km square is ~4.0 km (actual: " . round($squareDist, 3) . " km)", abs($squareDist - 4.0) < 0.05);

// 3. Resample polyline to N points and verify arc-length uniformity on a smooth circle
$circle64 = shape_control_points('circle', 14.0, 50.0, 1.0); // 1km radius -> ~6.28km perimeter
$circleDist = polyline_distance($circle64);
$resampled20 = resample_polyline($circle64, 20);
assert_test("Resampling circle to 20 points produces exactly 20 points", count($resampled20) === 20);

// Verify segment lengths in resampled smooth circle are uniform
$segmentLengths = [];
for ($i = 1; $i < count($resampled20); $i++) {
    $segmentLengths[] = haversine_km($resampled20[$i-1], $resampled20[$i]);
}
$meanLen = array_sum($segmentLengths) / count($segmentLengths);
$maxDev = 0;
foreach ($segmentLengths as $len) {
    $maxDev = max($maxDev, abs($len - $meanLen));
}
assert_test("Arc-length parameterization on smooth curve is uniform (mean step=" . round($meanLen, 4) . " km, max deviation=" . round($maxDev, 6) . " km)", $maxDev < 0.005);

// 4. Verify start and end points match exactly when resampling
assert_test("Resampled start point matches original start point", abs($resampled20[0][0] - $circle64[0][0]) < 0.0001 && abs($resampled20[0][1] - $circle64[0][1]) < 0.0001);
assert_test("Resampled end point matches original end point", abs(end($resampled20)[0] - end($circle64)[0]) < 0.0001 && abs(end($resampled20)[1] - end($circle64)[1]) < 0.0001);

// 5. Edge cases
$singlePt = [[14.0, 50.0]];
$resSingle = resample_polyline($singlePt, 10);
assert_test("Resampling single point returns input gracefully", count($resSingle) === 1);

$zeroDist = [[14.0, 50.0], [14.0, 50.0]];
$resZero = resample_polyline($zeroDist, 5);
assert_test("Resampling zero-distance points returns 5 valid points", count($resZero) === 5);

echo "Phase 2: {$passed} passed, {$failed} failed.\n";
if ($failed > 0) exit(1);
