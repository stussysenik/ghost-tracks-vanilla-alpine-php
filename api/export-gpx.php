<?php
/**
 * POST /api/export-gpx
 * Generate and return a GPX file download.
 * 
 * Body: { name: string, coordinates: [[lng, lat], ...] }
 */

require_once __DIR__ . '/../includes/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('Method not allowed', 405);
    return;
}

$body = json_body();
$name = $body['name'] ?? 'ghost-track';
$coords = $body['coordinates'] ?? [];

if (empty($coords)) {
    fail('No coordinates provided');
    return;
}

$gpx = generate_gpx($name, $coords);

$safeName = strtolower(preg_replace('/[^a-z0-9]+/', '-', $name));
$safeName = substr($safeName, 0, 50);

header('Content-Type: application/gpx+xml');
header('Content-Disposition: attachment; filename="ghost-tracks-' . $safeName . '.gpx"');
echo $gpx;
