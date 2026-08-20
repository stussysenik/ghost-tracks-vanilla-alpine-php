<?php
/**
 * Master Test Runner — Ghost Tracks Test & Data Evaluation Suite
 * Executes Phase 1 to Phase 6 and reports aggregate pass/fail statistics.
 */

$start = microtime(true);

echo "\n\033[1;35m========================================================================\033[0m\n";
echo "\033[1;35m      GHOST TRACKS — COMPREHENSIVE PHASED TEST & EVALUATION SUITE       \033[0m\n";
echo "\033[1;35m========================================================================\033[0m\n";

$phases = [
    ['name' => 'Phase 1: Shape Geometry & Geodesy', 'cmd' => 'php ' . escapeshellarg(__DIR__ . '/phase1_geometry_test.php')],
    ['name' => 'Phase 2: Polyline & Resampling',   'cmd' => 'php ' . escapeshellarg(__DIR__ . '/phase2_resampling_test.php')],
    ['name' => 'Phase 3: Route Contract & GPX',   'cmd' => 'php ' . escapeshellarg(__DIR__ . '/phase3_contract_test.php')],
    ['name' => 'Phase 4: API Endpoint Simulation', 'cmd' => 'php ' . escapeshellarg(__DIR__ . '/phase4_api_test.php')],
    ['name' => 'Phase 5: Quantitative Data Evals', 'cmd' => 'php ' . escapeshellarg(__DIR__ . '/phase5_data_evals.php')],
    ['name' => 'Phase 6: Frontend Alpine & Badges', 'cmd' => 'node ' . escapeshellarg(__DIR__ . '/phase6_frontend_test.js')],
];

$allPassed = true;
$totalPhases = count($phases);
$passedPhases = 0;

foreach ($phases as $p) {
    passthru($p['cmd'], $returnCode);
    if ($returnCode === 0) {
        $passedPhases++;
    } else {
        $allPassed = false;
        echo "\n\033[31m[FAILED] {$p['name']} failed with exit code {$returnCode}\033[0m\n";
    }
}

$elapsed = round((microtime(true) - $start), 2);

echo "\n\033[1;35m========================================================================\033[0m\n";
if ($allPassed) {
    echo "\033[1;32m       ALL {$totalPhases}/{$totalPhases} TEST PHASES & DATA EVALS PASSED PERFECTLY ({$elapsed}s)       \033[0m\n";
} else {
    echo "\033[1;31m       TEST SUITE FAILED: {$passedPhases}/{$totalPhases} PHASES PASSED ({$elapsed}s)                   \033[0m\n";
}
echo "\033[1;35m========================================================================\033[0m\n\n";

exit($allPassed ? 0 : 1);
