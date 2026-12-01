<?php

declare(strict_types=1);

/**
 * Elevation feed.
 *
 *   index.php?data=[[lat,lon],[lat,lon],...]      (GET or POST; POST is preferred
 *                                                  for long lists; a raw JSON body
 *                                                  is also accepted)
 *   optional: &interpolate=0|1   nearest cell or bilinear (default set in config.php)
 *   optional: &format=objects    object-style response (see below)
 *
 * Default (backwards compatible) response: a JSON array with one entry per
 * input point:  [lat, lon, elevation_m, source]
 *   elevation_m  height in metres, or -1 if no data is available, or -2 if the
 *                point itself was invalid. (Same sentinels as the old feed.)
 *   source       "OST50" (OS Terrain 50), "SRTM", or null.
 * The old feed returned three values per point; existing clients that read
 * indexes 0-2 are unaffected by the extra fourth value.
 *
 * format=objects: {"results":[{"lat":..,"lon":..,"elevation":null|metres,"source":null|".."}]}
 * where null elevation means no data (no magic numbers).
 */

require __DIR__ . '/src/autoload.php';

use Ra\Elevation\ElevationService;
use Ra\Elevation\SrtmReader;
use Ra\Elevation\Terrain50Reader;

$config = require __DIR__ . '/config.php';

function respond(int $status, mixed $body, ?string $cors): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    if ($cors !== null) {
        header('Access-Control-Allow-Origin: ' . $cors);
    }
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

$cors = $config['cors_origin'];

// Preflight for browsers calling from another site.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
    respond(204, null, $cors);
}

// ---- read and validate the request -------------------------------------------------
$raw = $_POST['data'] ?? $_GET['data'] ?? null;
if ($raw === null) {
    $body = file_get_contents('php://input');
    $raw = ($body !== false && $body !== '') ? $body : null;
}
if (!is_string($raw)) {
    respond(400, ['error' => 'Missing "data": expected a JSON array of [lat,lon] pairs'], $cors);
}

$points = json_decode($raw, true);
if (!is_array($points) || !array_is_list($points) || $points === []) {
    respond(400, ['error' => '"data" must be a non-empty JSON array of [lat,lon] pairs'], $cors);
}
if (count($points) > $config['max_points']) {
    respond(413, ['error' => 'Too many points; the limit is ' . $config['max_points'] . ' per request'], $cors);
}

$interpolate = isset($_REQUEST['interpolate']) ? ($_REQUEST['interpolate'] !== '0') : null;
$asObjects = ($_REQUEST['format'] ?? '') === 'objects';

// ---- build the tiered sources ------------------------------------------------------
$sources = [];
foreach ($config['sources'] as $name) {
    if ($name === 'terrain50') {
        $sources[] = new Terrain50Reader($config['terrain50_dir']);
    } elseif ($name === 'srtm') {
        $sources[] = new SrtmReader($config['srtm_dir']);
    }
}
$service = new ElevationService($sources, $config['interpolate']);

// ---- look up each point ------------------------------------------------------------
$results = [];
foreach ($points as $point) {
    $valid = is_array($point) && count($point) >= 2
        && is_numeric($point[0]) && is_numeric($point[1])
        && abs((float) $point[0]) <= 90 && abs((float) $point[1]) <= 180;

    if (!$valid) {
        // Echo back whatever was sent so the client can see which entry was rejected.
        $results[] = [
            'lat' => is_array($point) ? ($point[0] ?? null) : null,
            'lon' => is_array($point) ? ($point[1] ?? null) : null,
            'elevation' => null, 'source' => null, 'invalid' => true,
        ];
        continue;
    }

    $lat = (float) $point[0];
    $lon = (float) $point[1];
    try {
        $r = $service->lookup($lat, $lon, $interpolate);
    } catch (\Throwable $e) {
        // A corrupt or unreadable data file: log it for the admin, tell the client "no data".
        error_log('elevation feed: ' . $e->getMessage());
        $r = ['elevation' => null, 'source' => null, 'invalid' => true];
    }
    $results[] = ['lat' => $lat, 'lon' => $lon] + $r;
}

// ---- format the response -------------------------------------------------------------
if ($asObjects) {
    respond(200, ['results' => array_map(
        static fn(array $r): array => [
            'lat' => $r['lat'], 'lon' => $r['lon'], 'elevation' => $r['elevation'], 'source' => $r['source'],
        ],
        $results
    )], $cors);
}

respond(200, array_map(
    static function (array $r): array {
        if (!empty($r['invalid'])) {
            return [$r['lat'], $r['lon'], -2, null];
        }
        return [$r['lat'], $r['lon'], $r['elevation'] ?? -1, $r['source']];
    },
    $results
), $cors);
