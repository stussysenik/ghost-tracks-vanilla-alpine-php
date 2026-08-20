<?php
/**
 * Phase 4: API Endpoint Integration Tests
 * Runs simulated HTTP requests through front controller / API scripts.
 */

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

/**
 * Execute an API endpoint script with simulated environment.
 */
function call_api(string $file, string $method = 'GET', array $params = [], ?array $body = null): array {
    $uri = '/api/' . basename($file, '.php');
    if ($method === 'GET' && !empty($params)) {
        $uri .= '?' . http_build_query($params);
    }
    
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REQUEST_URI'] = $uri;
    $_GET = $params;
    $_POST = [];
    
    $tmpFile = tempnam(sys_get_temp_dir(), 'php_in_');
    if ($body !== null) {
        file_put_contents($tmpFile, json_encode($body));
    } else {
        file_put_contents($tmpFile, '');
    }
    
    // We run via CLI sub-process for clean isolation
    $cmd = sprintf(
        'php -r %s',
        escapeshellarg(
            sprintf(
                '$_SERVER["REQUEST_METHOD"] = %s; $_SERVER["REQUEST_URI"] = %s; $_GET = %s; $GLOBALS["_MOCK_INPUT"] = %s; require %s;',
                var_export($method, true),
                var_export($uri, true),
                var_export($params, true),
                var_export(json_encode($body ?? []), true),
                var_export(__DIR__ . '/../api/' . basename($file), true)
            )
        )
    );
    
    // Create wrapper that mocks php://input if body provided
    $wrapperCode = '<?php
    $_SERVER["REQUEST_METHOD"] = ' . var_export($method, true) . ';
    $_SERVER["REQUEST_URI"] = ' . var_export($uri, true) . ';
    $_GET = ' . var_export($params, true) . ';
    
    // Override json_body helper
    require_once ' . var_export(__DIR__ . '/../includes/bootstrap.php', true) . ';
    require_once ' . var_export(__DIR__ . '/../includes/shapes.php', true) . ';
    
    $inputBody = ' . var_export($body ?? [], true) . ';
    function json_body(): array {
        global $inputBody;
        return $inputBody;
    }
    
    ob_start();
    require ' . var_export(__DIR__ . '/../api/' . basename($file), true) . ';
    $output = ob_get_clean();
    $code = http_response_code();
    echo json_encode(["status" => $code ?: 200, "headers" => headers_list(), "body" => $output]);
    ';
    
    $wrapperFile = tempnam(sys_get_temp_dir(), 'wrap_') . '.php';
    file_put_contents($wrapperFile, $wrapperCode);
    
    $output = shell_exec("php " . escapeshellarg($wrapperFile));
    @unlink($wrapperFile);
    @unlink($tmpFile);
    
    $res = json_decode($output ?? '', true);
    if (!$res) {
        return ['status' => 500, 'body' => $output, 'json' => null];
    }
    $res['json'] = json_decode($res['body'], true);
    return $res;
}

echo "\n\033[1;34m=== Phase 4: API Endpoint Integration Tests ===\033[0m\n";

// 1. POST /api/describe - Valid Request
$descRes = call_api('describe.php', 'POST', [], [
    'description' => 'heart shape run',
    'center' => ['lng' => 14.4378, 'lat' => 50.0755],
    'area_name' => 'Prague Old Town',
    'target_distance_km' => 5.0
]);
assert_test("POST /api/describe returns HTTP 200", $descRes['status'] === 200);
assert_test("POST /api/describe returns shape object", isset($descRes['json']['shape']['name']) && $descRes['json']['shape']['shape_key'] === 'heart');
assert_test("POST /api/describe returns routed_coordinates array", is_array($descRes['json']['routed_coordinates']) && count($descRes['json']['routed_coordinates']) > 0);
assert_test("POST /api/describe returns route contract fields", isset($descRes['json']['is_loop']) && isset($descRes['json']['repeat_ratio']) && isset($descRes['json']['best_effort']));
assert_test("POST /api/describe returns turn-by-turn waypoints", is_array($descRes['json']['waypoints']) && count($descRes['json']['waypoints']) > 0);

// 2. POST /api/describe - Validation Error (Empty Description)
$descEmpty = call_api('describe.php', 'POST', [], ['description' => '']);
assert_test("POST /api/describe with empty description returns HTTP 400", $descEmpty['status'] === 400);

// 3. POST /api/generate - Valid Ideas Request
$genRes = call_api('generate.php', 'POST', [], [
    'center' => ['lng' => 14.4378, 'lat' => 50.0755],
    'area_name' => 'Vinohrady',
    'count' => 4
]);
assert_test("POST /api/generate returns HTTP 200", $genRes['status'] === 200);
assert_test("POST /api/generate returns requested count of ideas", count($genRes['json']['ideas'] ?? []) === 4);
assert_test("POST /api/generate returns bounding box", isset($genRes['json']['bbox']['min_lng']));

// 4. POST /api/generate - Clamping Count
$genClamp = call_api('generate.php', 'POST', [], [
    'center' => ['lng' => 14.4378, 'lat' => 50.0755],
    'count' => 99
]);
assert_test("POST /api/generate clamps max count to 6", count($genClamp['json']['ideas'] ?? []) <= 6);

// 5. POST /api/area-check
$areaRes = call_api('area-check.php', 'POST', [], [
    'center' => ['lng' => 14.4378, 'lat' => 50.0755],
    'target_distance_km' => 5
]);
assert_test("POST /api/area/check returns HTTP 200", $areaRes['status'] === 200);
assert_test("POST /api/area/check returns ok boolean", isset($areaRes['json']['ok']));
assert_test("POST /api/area/check returns bbox", isset($areaRes['json']['bbox']['min_lat']));

// 6. POST /api/plan - Valid Plan
$planRes = call_api('plan.php', 'POST', [], [
    'name' => 'Weekly Training Plan',
    'anchor' => ['lng' => 14.4378, 'lat' => 50.0755, 'label' => 'Home'],
    'runs' => [
        ['theme' => 'heart', 'target_distance_km' => 5.0, 'target_pace_min_per_km' => 5.5],
        ['theme' => 'letter-m', 'target_distance_km' => 7.0]
    ]
]);
assert_test("POST /api/plan returns HTTP 200", $planRes['status'] === 200);
assert_test("POST /api/plan returns planned runs", count($planRes['json']['runs'] ?? []) === 2);
assert_test("POST /api/plan computes pace-based duration for run 1", ($planRes['json']['runs'][0]['duration_source'] ?? '') === 'pace_target');
assert_test("POST /api/plan computes default duration for run 2", ($planRes['json']['runs'][1]['duration_source'] ?? '') === 'default_estimate');

// 7. POST /api/plan - Invalid Plan (Validation Error 422)
$planInvalid = call_api('plan.php', 'POST', [], [
    'anchor' => null,
    'runs' => []
]);
assert_test("POST /api/plan with invalid spec returns HTTP 422", $planInvalid['status'] === 422);
assert_test("POST /api/plan returns structured issues array", is_array($planInvalid['json']['issues'] ?? null) && count($planInvalid['json']['issues']) > 0);

// 8. POST /api/export-gpx
$gpxRes = call_api('export-gpx.php', 'POST', [], [
    'name' => 'Heart Run Test',
    'coordinates' => [[14.4, 50.0], [14.41, 50.01], [14.4, 50.0]]
]);
assert_test("POST /api/export-gpx returns HTTP 200", $gpxRes['status'] === 200);
assert_test("POST /api/export-gpx returns valid GPX payload", str_contains($gpxRes['body'], '<gpx') && str_contains($gpxRes['body'], 'Heart Run Test'));

// 9. GET /api/billing
$billRes = call_api('billing.php', 'GET');
assert_test("GET /api/billing returns licensed=true", ($billRes['json']['licensed'] ?? false) === true);

echo "Phase 4: {$passed} passed, {$failed} failed.\n";
if ($failed > 0) exit(1);
