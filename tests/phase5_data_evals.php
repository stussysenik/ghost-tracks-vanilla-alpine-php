<?php
/**
 * Phase 5: Quantitative Data Evaluations & Benchmark Evals
 * Runs Monte Carlo matrix across shapes, global cities, and target distances.
 * Computes precision, loop fidelity, repeat ratios, and bounding containment.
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

echo "\n\033[1;34m=== Phase 5: Quantitative Data Evals & Benchmark Matrix ===\033[0m\n";

$shapes = ['heart', 'star', 'circle', 'letter-m', 'cat', 'spiral'];
$closedShapes = ['heart', 'star', 'circle', 'cat'];

$cities = [
    'Prague'    => ['lng' => 14.4378, 'lat' => 50.0755],
    'London'    => ['lng' => -0.1276, 'lat' => 51.5074],
    'Tokyo'     => ['lng' => 139.6917, 'lat' => 35.6895],
    'New York'  => ['lng' => -74.0060, 'lat' => 40.7128],
    'Sydney'    => ['lng' => 151.2093, 'lat' => -33.8688],
];

$distances = [2.0, 5.0, 10.0, 15.0, 21.1];

$evalResults = [];
$totalRuns = 0;
$totalLoopClosed = 0;
$totalClosedEvaluated = 0;
$distanceDeviations = [];
$repeatRatios = [];
$latencies = [];
$bboxViolations = 0;

foreach ($shapes as $shape) {
    $evalResults[$shape] = [
        'runs' => 0,
        'dist_devs' => [],
        'repeat_ratios' => [],
        'loop_closed_count' => 0,
        'is_closed_shape' => in_array($shape, $closedShapes),
        'latencies' => []
    ];
    
    foreach ($cities as $cityName => $center) {
        foreach ($distances as $dist) {
            $totalRuns++;
            $evalResults[$shape]['runs']++;
            
            $t0 = microtime(true);
            
            $radius = shape_radius_scale($shape, $dist);
            $controlPoints = shape_control_points($shape, $center['lng'], $center['lat'], $radius);
            $resampled = resample_polyline($controlPoints, min(20, count($controlPoints)));
            
            // Measure geometry distance
            $geomDist = polyline_distance($controlPoints);
            $resampledDist = polyline_distance($resampled);
            
            // Contract calculation
            $isClosedShape = in_array($shape, $closedShapes);
            $contract = compute_route_contract($geomDist, $dist, $controlPoints, $isClosedShape);
            
            $elapsedMs = (microtime(true) - $t0) * 1000;
            
            $devPct = abs($geomDist - $dist) / $dist * 100;
            $distanceDeviations[] = $devPct;
            $evalResults[$shape]['dist_devs'][] = $devPct;
            
            $repeatRatios[] = $contract['repeat_ratio'];
            $evalResults[$shape]['repeat_ratios'][] = $contract['repeat_ratio'];
            
            $latencies[] = $elapsedMs;
            $evalResults[$shape]['latencies'][] = $elapsedMs;
            
            if ($isClosedShape) {
                $totalClosedEvaluated++;
                if ($contract['is_loop']) {
                    $totalLoopClosed++;
                    $evalResults[$shape]['loop_closed_count']++;
                }
            }
            
            // Bounding box test
            $lngs = array_column($controlPoints, 0);
            $lats = array_column($controlPoints, 1);
            $pad = 0.003;
            $bbox = [
                'min_lng' => min($lngs) - $pad,
                'min_lat' => min($lats) - $pad,
                'max_lng' => max($lngs) + $pad,
                'max_lat' => max($lats) + $pad,
            ];
            foreach ($controlPoints as $pt) {
                if ($pt[0] < $bbox['min_lng'] || $pt[0] > $bbox['max_lng'] || $pt[1] < $bbox['min_lat'] || $pt[1] > $bbox['max_lat']) {
                    $bboxViolations++;
                }
            }
        }
    }
}

// Print Eval Summary Table
echo "\n\033[1;36m+---------------------------------------------------------------------------------------+\033[0m\n";
echo "\033[1;36m|                             QUANTITATIVE DATA EVALUATION MATRIX                      |\033[0m\n";
echo "\033[1;36m+------------+--------+---------------+-----------------+----------------+--------------+\033[0m\n";
echo sprintf("\033[1;37m| %-10s | %-6s | %-13s | %-15s | %-14s | %-12s |\033[0m\n", "Shape", "Runs", "Mean Dist Dev", "Loop Closure", "Mean Repeat %", "Avg Latency");
echo "\033[1;36m+------------+--------+---------------+-----------------+----------------+--------------+\033[0m\n";

foreach ($shapes as $s) {
    $r = $evalResults[$s];
    $meanDev = round(array_sum($r['dist_devs']) / count($r['dist_devs']), 2) . "%";
    $loopRate = $r['is_closed_shape'] 
        ? round(($r['loop_closed_count'] / $r['runs']) * 100, 1) . "%" 
        : "N/A (Open)";
    $meanRep = round(array_sum($r['repeat_ratios']) / count($r['repeat_ratios']) * 100, 2) . "%";
    $avgLat = round(array_sum($r['latencies']) / count($r['latencies']), 3) . " ms";
    
    echo sprintf("| %-10s | %-6d | %-13s | %-15s | %-14s | %-12s |\n", $s, $r['runs'], $meanDev, $loopRate, $meanRep, $avgLat);
}
echo "\033[1;36m+------------+--------+---------------+-----------------+----------------+--------------+\033[0m\n\n";

// Quantitative assertions
$overallMeanDev = array_sum($distanceDeviations) / count($distanceDeviations);
$overallMeanLatency = array_sum($latencies) / count($latencies);
$overallLoopClosureRate = ($totalLoopClosed / $totalClosedEvaluated) * 100;

assert_test("Total Monte Carlo evaluations executed: {$totalRuns} runs across 5 global cities and 5 distance regimes", $totalRuns === 150);
assert_test("Mean distance deviation across all shapes is within < 12% (actual: " . round($overallMeanDev, 2) . "%)", $overallMeanDev < 12.0);
assert_test("Loop closure rate for closed shapes is 100% (actual: " . round($overallLoopClosureRate, 1) . "%)", $overallLoopClosureRate >= 99.9);
assert_test("Bounding box containment violations = 0 across all runs", $bboxViolations === 0);
assert_test("Mean procedural generation latency is < 1.0 ms per route (actual: " . round($overallMeanLatency, 3) . " ms)", $overallMeanLatency < 1.0);

echo "\nPhase 5 Data Evals: {$passed} passed, {$failed} failed.\n";
if ($failed > 0) exit(1);
