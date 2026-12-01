<?php

declare(strict_types=1);

/**
 * Explains why a Terrain 50 lookup does or doesn't work for one location.
 *
 *   php tools/diagnose.php <lat> <lon>      ("lat,lon" as one argument also works)
 *
 * Prints the National Grid position, the tile name the code looks for, the exact
 * file path it expects, whether that file exists (and any similarly named files),
 * and the heights each source returns.
 */

// Works from tools/ or when copied into the project root.
$root = is_file(__DIR__ . '/src/autoload.php') ? __DIR__ : dirname(__DIR__);
require $root . '/src/autoload.php';

use Ra\Elevation\OsGrid;
use Ra\Elevation\SrtmReader;
use Ra\Elevation\Terrain50Reader;

// Accepts "lat lon", "lat,lon" or "lat, lon".
$parts = preg_split('/[\s,]+/', trim(implode(' ', array_slice($argv, 1))), -1, PREG_SPLIT_NO_EMPTY);
if (count($parts) !== 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
    fwrite(STDERR, "Usage: php diagnose.php <lat> <lon>   e.g. php diagnose.php 53.0685 -4.0763\n");
    exit(2);
}
$lat = (float) $parts[0];
$lon = (float) $parts[1];
$config = require $root . '/config.php';

[$e, $n] = OsGrid::fromLatLon($lat, $lon);
$tile = OsGrid::tileName($e, $n);
printf("Input            lat %.6f, lon %.6f\n", $lat, $lon);
printf("National Grid    E %.1f, N %.1f\n", $e, $n);
echo "Tile name        " . ($tile ?? 'none (outside the National Grid: check lat/lon are not swapped)') . "\n";

$dir = $config['terrain50_dir'];
echo "Terrain 50 dir   $dir  " . (is_dir($dir) ? '(exists)' : '(DOES NOT EXIST: check config.php / ELEVATION_DATA_DIR)') . "\n";
if ($tile !== null && is_dir($dir)) {
    $path = "$dir/$tile.t50";
    echo "Expected file    $path  " . (is_file($path) ? '(found)' : '(NOT FOUND)') . "\n";
    if (!is_file($path)) {
        $similar = array_filter(scandir($dir) ?: [], fn($f) => stripos($f, $tile) !== false);
        echo "Similar names    " . ($similar ? implode(', ', $similar) : 'none') . "\n";
        $all = glob("$dir/*.t50") ?: [];
        echo "Total .t50 files " . count($all) . ($all ? ' (e.g. ' . basename($all[0]) . ')' : ' (folder is empty or has the wrong extension)') . "\n";
    }
}

echo "\nHeights (metres):\n";
foreach (['terrain50' => new Terrain50Reader($dir), 'srtm' => new SrtmReader($config['srtm_dir'])] as $label => $src) {
    foreach ([true, false] as $interp) {
        try {
            $v = $src->getElevation($lat, $lon, $interp);
            printf("  %-10s %-12s %s\n", $label, $interp ? 'interpolated' : 'nearest', $v === null ? 'no data' : $v);
        } catch (Throwable $ex) {
            printf("  %-10s %-12s ERROR: %s\n", $label, $interp ? 'interpolated' : 'nearest', $ex->getMessage());
        }
    }
}
