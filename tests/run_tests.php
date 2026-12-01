<?php

declare(strict_types=1);

/**
 * Self-contained tests. Run with:  php tests/run_tests.php
 *
 * No real data is needed: the tests build small synthetic Terrain 50 tiles and
 * SRTM-style GeoTIFFs whose heights follow a simple linear formula, so the
 * right answer at any point is known exactly.
 */

require __DIR__ . '/../src/autoload.php';

use Ra\Elevation\ElevationService;
use Ra\Elevation\OsGrid;
use Ra\Elevation\SrtmReader;
use Ra\Elevation\Terrain50Reader;

$failures = 0;
$checks = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if (!$ok) {
        $failures++;
        echo "FAIL  $label" . ($detail !== '' ? "  ($detail)" : '') . "\n";
    }
}

function near(string $label, ?float $actual, float $expected, float $tol): void
{
    check($label, $actual !== null && abs($actual - $expected) <= $tol, 'got ' . var_export($actual, true) . ", expected $expected +/- $tol");
}

$tmp = sys_get_temp_dir() . '/elev_test_' . getmypid();
mkdir($tmp . '/t50', 0777, true);
mkdir($tmp . '/srtm', 0777, true);
mkdir($tmp . '/asc', 0777, true);

// ======================================================================================
// 1. Coordinates: WGS84 -> OS National Grid, and tile names
// ======================================================================================

// Reference values from an independent implementation (PROJ 9 via pyproj, EPSG:4326 -> EPSG:27700,
// using the same Helmert shift). This confirms our maths agrees with PROJ to well under a metre.
// It does NOT measure the Helmert method's own error against the official OSTN15 grid
// transformation (about +/-5 m); that is irrelevant at 50 m resolution.
$reference = [
    // [label, lat, lon, easting, northing]
    ['Norfolk coast', 52 + 39 / 60 + 28.8282 / 3600, 1 + 43 / 60 + 4.5065 / 3600, 651535.9, 313187.0],
    ['Ben Nevis area', 56.79685, -5.00354, 216675.3, 771281.6],
    ['London', 51.5007, -0.1246, 530269.9, 179640.7],
    ['Snowdon area', 53.0685, -4.0763, 260981.0, 354378.2],
];
foreach ($reference as [$label, $rlat, $rlon, $re, $rn]) {
    [$e, $n] = OsGrid::fromLatLon($rlat, $rlon);
    near("$label easting vs PROJ", $e, $re, 0.5);
    near("$label northing vs PROJ", $n, $rn, 0.5);
}

check('tile name Norfolk coast', OsGrid::tileName(651535.9, 313187.0) === 'TG51', (string) OsGrid::tileName(651535.9, 313187.0));
check('tile name Ben Nevis', OsGrid::tileName(216650, 771280) === 'NN17', (string) OsGrid::tileName(216650, 771280));
check('tile name origin', OsGrid::tileName(5000, 5000) === 'SV00', (string) OsGrid::tileName(5000, 5000));
check('tile name outside grid', OsGrid::tileName(-1, 100) === null && OsGrid::tileName(100, 1300000) === null);

// Ben Nevis summit (approx 56.7969 N, 5.0035 W) should land in tile NN17 near 216650 E 771270 N.
[$e, $n] = OsGrid::fromLatLon(56.79685, -5.00354);
near('Ben Nevis easting', $e, 216650, 40.0);
near('Ben Nevis northing', $n, 771270, 40.0);
check('Ben Nevis tile', OsGrid::tileName($e, $n) === 'NN17');

/** Find the lat/lon that maps to a given grid position (Newton iteration on OsGrid::fromLatLon). */
function latLonFor(float $e, float $n): array
{
    $lat = 56.8;
    $lon = -5.0;
    for ($i = 0; $i < 12; $i++) {
        [$ce, $cn] = OsGrid::fromLatLon($lat, $lon);
        $h = 1e-5;
        [$e1, $n1] = OsGrid::fromLatLon($lat, $lon + $h);
        [$e2, $n2] = OsGrid::fromLatLon($lat + $h, $lon);
        $a = ($e1 - $ce) / $h; $b = ($e2 - $ce) / $h;
        $c = ($n1 - $cn) / $h; $d = ($n2 - $cn) / $h;
        $det = $a * $d - $b * $c;
        $de = $e - $ce; $dn = $n - $cn;
        $lon += ($d * $de - $b * $dn) / $det;
        $lat += (-$c * $de + $a * $dn) / $det;
    }
    return [$lat, $lon];
}

// ======================================================================================
// 2. Terrain 50: build ASCII tiles, convert with the real converter, read back
// ======================================================================================

/** Height formula used for all synthetic Terrain 50 cells (a plane: exact under bilinear interpolation). */
function plane50(float $e, float $n): float
{
    return 100.0 + ($e - 210000) / 100.0 + ($n - 770000) / 200.0;
}

function writeAsc(string $path, int $xll, int $yll, ?callable $override = null): void
{
    $lines = ["ncols 200", "nrows 200", "xllcorner $xll", "yllcorner $yll", "cellsize 50", "NODATA_value -9999"];
    for ($r = 0; $r < 200; $r++) {
        $northCentre = $yll + (199 - $r) * 50 + 25;
        $row = [];
        for ($c = 0; $c < 200; $c++) {
            $eastCentre = $xll + $c * 50 + 25;
            $v = $override ? $override($eastCentre, $northCentre) : null;
            $row[] = $v === null && $override !== null && $override($eastCentre, $northCentre) === null
                ? '-9999'
                : sprintf('%.1f', plane50($eastCentre, $northCentre));
        }
        $lines[] = implode(' ', $row);
    }
    file_put_contents($path, implode("\n", $lines) . "\n");
}

// Tile NN17 (210000,770000) and its eastern neighbour NN27 (220000,770000).
// In NN17 we blank a small block of cells to test no-data handling.
writeAsc($tmp . '/asc/NN17.asc', 210000, 770000, function (float $e, float $n): ?float {
    return ($e > 215000 && $e < 215200 && $n > 775000 && $n < 775200) ? null : plane50($e, $n);
});
writeAsc($tmp . '/asc/NN27.asc', 220000, 770000, fn(float $e, float $n): float => plane50($e, $n));

$out = [];
exec('php ' . escapeshellarg(__DIR__ . '/../tools/convert_terrain50.php') . ' ' . escapeshellarg($tmp . '/asc') . ' ' . escapeshellarg($tmp . '/t50') . ' 2>&1', $out, $rc);
check('converter exit code', $rc === 0, implode(' | ', $out));
check('converter wrote NN17.t50', is_file($tmp . '/t50/NN17.t50') && filesize($tmp . '/t50/NN17.t50') === 24 + 200 * 200 * 2);
check('converter wrote NN27.t50', is_file($tmp . '/t50/NN27.t50'));

$t50 = new Terrain50Reader($tmp . '/t50');

// A point well inside a tile, bilinear: matches the plane to 0.1 m.
[$lat, $lon] = latLonFor(213333.0, 772222.0);
near('T50 bilinear in tile', $t50->getElevation($lat, $lon, true), plane50(213333, 772222), 0.11);

// Nearest cell: returns the value of the containing cell's centre.
$centreE = floor(213333 / 50) * 50 + 25;
$centreN = floor(772222 / 50) * 50 + 25;
near('T50 nearest in tile', $t50->getElevation($lat, $lon, false), plane50($centreE, $centreN), 0.11);

// A point just either side of the NN17 / NN27 boundary at E=220000 should both read the plane (no seam).
[$latA, $lonA] = latLonFor(219990.0, 774000.0);
[$latB, $lonB] = latLonFor(220010.0, 774000.0);
near('T50 across tile edge (west side)', $t50->getElevation($latA, $lonA, true), plane50(219990, 774000), 0.11);
near('T50 across tile edge (east side)', $t50->getElevation($latB, $lonB, true), plane50(220010, 774000), 0.11);

// No-data block: bilinear touching a void falls back to nearest; inside the void -> null.
[$latV, $lonV] = latLonFor(215100.0, 775100.0);
check('T50 inside no-data block is null', $t50->getElevation($latV, $lonV, true) === null);
[$latN, $lonN] = latLonFor(215230.0, 775100.0); // beside the void: neighbour cells are void, own cell is valid
near('T50 beside no-data falls back to nearest', $t50->getElevation($latN, $lonN, true), plane50(floor(215230 / 50) * 50 + 25, floor(775100 / 50) * 50 + 25), 0.11);

// No tile installed (a point in tile NN19): null, not an exception.
[$latM, $lonM] = latLonFor(215000.0, 791000.0);
check('T50 missing tile is null', $t50->getElevation($latM, $lonM, true) === null);
// Outside the grid entirely (Paris).
check('T50 outside GB is null', $t50->getElevation(48.8566, 2.3522, true) === null);

// ======================================================================================
// 3. SRTM: write small synthetic GeoTIFFs and read them back
// ======================================================================================

/**
 * Write a minimal classic TIFF: one 16-bit signed band, uncompressed, striped,
 * optionally with GeoTIFF scale/tiepoint tags. $value(col,row) gives each pixel.
 */
function writeTiff(string $path, int $w, int $h, callable $value, bool $le, int $rowsPerStrip, ?array $geo): void
{
    $p16 = fn(int $v): string => pack($le ? 'v' : 'n', $v & 0xFFFF);
    $p32 = fn(int $v): string => pack($le ? 'V' : 'N', $v);
    $pd = fn(float $v): string => pack($le ? 'e' : 'E', $v);

    $nstrips = intdiv($h + $rowsPerStrip - 1, $rowsPerStrip);
    $entries = [ // tag => [type, count, values]
        256 => [3, 1, [$w]], 257 => [3, 1, [$h]], 258 => [3, 1, [16]], 259 => [3, 1, [1]], 262 => [3, 1, [1]],
        273 => [4, $nstrips, null], 277 => [3, 1, [1]], 278 => [3, 1, [$rowsPerStrip]],
        279 => [4, $nstrips, null], 339 => [3, 1, [2]],
    ];
    if ($geo !== null) {
        $entries[33550] = [12, 3, [$geo['dx'], $geo['dy'], 0.0]];
        $entries[33922] = [12, 6, [0.0, 0.0, 0.0, $geo['x0'], $geo['y0'], 0.0]];
    }
    ksort($entries);

    $n = count($entries);
    $extraStart = 8 + 2 + 12 * $n + 4;
    // Lay out out-of-line values after the IFD, then the image data.
    $extra = '';
    $fields = [];
    $dataLen = $w * $h * 2;
    $extraLens = [];
    foreach ($entries as $tag => [$type, $count]) {
        $size = [3 => 2, 4 => 4, 12 => 8][$type] * $count;
        $extraLens[$tag] = $size > 4 ? $size : 0;
    }
    $dataStart = $extraStart + array_sum($extraLens);

    $cursor = $extraStart;
    foreach ($entries as $tag => [$type, $count, $vals]) {
        if ($tag === 273) {
            $vals = array_map(fn($s) => $dataStart + $s * $rowsPerStrip * $w * 2, range(0, $nstrips - 1));
        } elseif ($tag === 279) {
            $vals = array_map(fn($s) => min($rowsPerStrip, $h - $s * $rowsPerStrip) * $w * 2, range(0, $nstrips - 1));
        }
        $raw = '';
        foreach ($vals as $v) {
            $raw .= match ($type) { 3 => $p16((int) $v), 4 => $p32((int) $v), default => $pd((float) $v) };
        }
        if (strlen($raw) <= 4) {
            $fields[$tag] = str_pad($raw, 4, "\0");
        } else {
            $fields[$tag] = $p32($cursor);
            $extra .= $raw;
            $cursor += strlen($raw);
        }
    }

    $bin = ($le ? 'II' : 'MM') . $p16(42) . $p32(8) . $p16($n);
    foreach ($entries as $tag => [$type, $count]) {
        $bin .= $p16($tag) . $p16($type) . $p32($count) . $fields[$tag];
    }
    $bin .= $p32(0) . $extra;
    for ($r = 0; $r < $h; $r++) {
        for ($c = 0; $c < $w; $c++) {
            $bin .= $p16($value($c, $r));
        }
    }
    file_put_contents($path, $bin);
}

// Synthetic world: each tile is 100 x 100 pixels (0.05 degrees per pixel) so tests are tiny.
// Tile srtm_37_02 covers lon 0..5, lat 50..55; srtm_38_02 is its eastern neighbour (lon 5..10).
// Heights follow one plane across both tiles: 2*globalCol + globalRow.
$W = 100;
writeTiff($tmp . '/srtm/srtm_37_02.tif', $W, $W, fn($c, $r) => 2 * $c + $r, true, 10, ['dx' => 0.05, 'dy' => 0.05, 'x0' => 0.0, 'y0' => 55.0]);
// The neighbour is big-endian, single strip and has NO georeferencing tags (tests the nominal fallback),
// with one void pixel and one void column edge for testing.
writeTiff($tmp . '/srtm/srtm_38_02.tif', $W, $W, function ($c, $r) {
    return ($c === 50 && $r === 50) ? -32768 : 2 * ($c + 100) + $r;
}, false, $W, null);

$srtm = new SrtmReader($tmp . '/srtm');

// Pixel (col 10,row 20) centre: lon = 0 + 10.5*0.05, lat = 55 - 20.5*0.05
$lonC = 10.5 * 0.05;
$latC = 55 - 20.5 * 0.05;
near('SRTM nearest at pixel centre', $srtm->getElevation($latC, $lonC, false), 2 * 10 + 20, 0.001);
near('SRTM bilinear at pixel centre', $srtm->getElevation($latC, $lonC, true), 2 * 10 + 20, 0.11);

// Halfway between two pixel centres horizontally/vertically: the plane value at that point.
// plane value at fractional pixel position (x,y) in centre units: 2*x + y  (x,y measured from pixel centres)
near('SRTM bilinear between pixels', $srtm->getElevation($latC - 0.025, $lonC + 0.025, true), 2 * 10.5 + 20.5, 0.11);

// Position error regression: the old code was off by up to a pixel towards the far edge. At the last
// pixel of the tile the nearest lookup must return that pixel, not its neighbour.
near('SRTM last pixel (far corner)', $srtm->getElevation(50.0 + 0.025, 5.0 - 0.025, false), 2 * 99 + 99, 0.001);
near('SRTM first pixel (near corner)', $srtm->getElevation(55.0 - 0.025, 0.0 + 0.025, false), 0, 0.001);

// Interpolation across the tile boundary at lon = 5.0 (between the big-endian neighbour and this tile).
// The plane continues across: lon 5.0 is half-way between the last pixel centre of this tile
// (col 99, value 2*99+30 = 228) and the first of the next (value 2*100+30 = 230), so 229.
$latX = 55 - 30.5 * 0.05;                       // row 30 centre
near('SRTM bilinear across tile edge', $srtm->getElevation($latX, 5.0, true), 229.0, 0.11);
near('SRTM big-endian, no geo tags, nearest', $srtm->getElevation($latX, 5.0 + 0.025, false), 2 * 100 + 30, 0.001);

// Void pixel: nearest -> null; bilinear touching it falls back to nearest, which is also void -> null
// for the void pixel centre, but a point just outside a void's own pixel falls back to its own value.
$lonVoid = 5.0 + 50.5 * 0.05;
$latVoid = 55 - 50.5 * 0.05;
check('SRTM void pixel nearest is null', $srtm->getElevation($latVoid, $lonVoid, false) === null);
check('SRTM void pixel bilinear is null', $srtm->getElevation($latVoid, $lonVoid, true) === null);
near('SRTM beside void uses own pixel', $srtm->getElevation($latVoid, $lonVoid + 0.04, true), 2 * (100 + 51) + 50, 0.001);

// Missing tile / outside range: null and no exception.
check('SRTM missing tile is null', $srtm->getElevation(52.0, -30.0, false) === null);
check('SRTM above 60N is null', $srtm->getElevation(61.0, 2.0, false) === null);

// ======================================================================================
// 4. Tiered service
// ======================================================================================
$service = new ElevationService([$t50, $srtm], true);

// GB point covered by Terrain 50: source OST50.
[$lat, $lon] = latLonFor(213333.0, 772222.0);
$r = $service->lookup($lat, $lon);
check('service uses OST50 in GB', $r['source'] === 'OST50' && abs($r['elevation'] - plane50(213333, 772222)) < 0.11, json_encode($r));

// Point in the Terrain 50 void block: falls through (SRTM has no tile there) -> null/null.
$r = $service->lookup($latV, $lonV);
check('service gives null when no source has data', $r['elevation'] === null && $r['source'] === null, json_encode($r));

// Outside GB: SRTM answers.
$r = $service->lookup($latC, $lonC);
check('service falls back to SRTM', $r['source'] === 'SRTM' && abs($r['elevation'] - 40) < 0.11, json_encode($r));

// Per-request interpolation override.
// A point inside pixel (10,20) but off its centre: nearest = the pixel's own value (40);
// bilinear blends towards the neighbours (plane: 2*10.2 + 20 = 40.4).
$r = $service->lookup($latC, $lonC + 0.01, false);
check('service interpolate=false gives nearest pixel', $r['source'] === 'SRTM' && $r['elevation'] === 40.0, json_encode($r));
$r = $service->lookup($latC, $lonC + 0.01, true);
check('service interpolate=true blends', $r['source'] === 'SRTM' && abs($r['elevation'] - 40.4) < 0.11, json_encode($r));

// ======================================================================================
// 5. The HTTP endpoint (index.php) through PHP's built-in server
// ======================================================================================
$port = 18000 + getmypid() % 1000;
$env = 'ELEVATION_DATA_DIR=' . escapeshellarg($tmp . '/data');
mkdir($tmp . '/data');
symlink($tmp . '/t50', $tmp . '/data/terrain50');
symlink($tmp . '/srtm', $tmp . '/data/srtm');
$cmd = "$env php -S 127.0.0.1:$port -t " . escapeshellarg(dirname(__DIR__)) . ' > /dev/null 2>&1 & echo $!';
$pid = (int) trim((string) shell_exec($cmd));
usleep(600000);

function http(int $port, string $query = '', ?string $post = null): array
{
    $ctx = stream_context_create(['http' => [
        'method' => $post === null ? 'GET' : 'POST',
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => $post ?? '',
        'ignore_errors' => true,
        'timeout' => 10,
    ]]);
    $body = @file_get_contents("http://127.0.0.1:$port/index.php$query", false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, $body === false ? null : json_decode($body, true), $body];
}

[$lat, $lon] = latLonFor(213333.0, 772222.0);
[$st, $json] = http($port, '?data=' . urlencode(json_encode([[$lat, $lon], [$latC, $lonC], [0.5, -30.0], ['x', 1]])));
check('HTTP GET status 200', $st === 200, (string) $st);
check('HTTP returns 4 results', is_array($json) && count($json) === 4);
if (is_array($json) && count($json) === 4) {
    check('HTTP point 1 is Terrain 50', $json[0][3] === 'OST50' && abs($json[0][2] - plane50(213333, 772222)) < 0.11, json_encode($json[0]));
    check('HTTP point 2 is SRTM', $json[1][3] === 'SRTM', json_encode($json[1]));
    check('HTTP no-data point is -1', $json[2][2] === -1 && $json[2][3] === null, json_encode($json[2]));
    check('HTTP invalid point is -2', $json[3][2] === -2, json_encode($json[3]));
}
[$st, $json] = http($port, '', 'data=' . urlencode(json_encode([[$lat, $lon]])) . '&format=objects');
check('HTTP POST objects format', $st === 200 && isset($json['results'][0]['source']) && $json['results'][0]['source'] === 'OST50', json_encode($json));
[$st, $json] = http($port, '?data=notjson');
check('HTTP bad JSON -> 400', $st === 400 && isset($json['error']), "$st");
[$st, $json] = http($port, '');
check('HTTP missing data -> 400', $st === 400, "$st");
[$st] = http($port, '?data=' . urlencode(json_encode(array_fill(0, 2001, [51.0, 0.0]))));
check('HTTP too many points -> 413', $st === 413, "$st");

// ---- tools/compare.php: CSV in, comparison table and CSV out --------------------------------
[$lat, $lon] = latLonFor(213333.0, 772222.0);
$csv = $tmp . '/points.csv';
file_put_contents($csv, "name,lat,lon,ref_m,old_m\n"
    . "gb point,$lat,$lon," . round(plane50(213333, 772222), 1) . ",100\n"
    . "srtm point,$latC,$lonC,40,\n");
$res = $tmp . '/results.csv';
$o = [];
exec("ELEVATION_DATA_DIR=" . escapeshellarg($tmp . '/data') . ' php ' . escapeshellarg(__DIR__ . '/../tools/compare.php')
    . ' ' . escapeshellarg($csv) . ' --old-url=' . escapeshellarg("http://127.0.0.1:$port/index.php") . ' --out=' . escapeshellarg($res) . ' 2>&1', $o, $rc);
check('compare.php exit code', $rc === 0, implode(' | ', $o));
check('compare.php prints error statistics', str_contains(implode("\n", $o), 'Error against ref_m') && str_contains(implode("\n", $o), 'NEW minus OLD'), implode(' | ', $o));
$rows = is_file($res) ? array_map('str_getcsv', file($res, FILE_IGNORE_NEW_LINES)) : [];
check('compare.php CSV has header + 2 rows', count($rows) === 3, (string) count($rows));
if (count($rows) === 3) {
    $h = array_flip($rows[0]);
    check('compare.php: GB row NEW from OST50', $rows[1][$h['source']] === 'OST50' && abs((float) $rows[1][$h['NEW']] - plane50(213333, 772222)) < 0.11);
    check('compare.php: SRTM row NEW from SRTM', $rows[2][$h['source']] === 'SRTM' && abs((float) $rows[2][$h['NEW']] - 40) < 0.11);
    // --old-url pointed at this same feed, so OLD should equal what the feed returned.
    check('compare.php: OLD fetched from URL', abs((float) $rows[1][$h['OLD']] - plane50(213333, 772222)) < 0.11, (string) $rows[1][$h['OLD']]);
}

// ---- compare.php with a DoBIH-style file: different header names, a "column types" row, extra columns ----
$dobih = $tmp . '/dobih.csv';
file_put_contents($dobih, "Name,County,Metres,Feet,Latitude,Longitude,Survey\n"
    . "table sort popup,table sort,table int sort,table int,latitude table popup,longitude table popup,x\n"
    . "Test Hill,Somewhere," . round(plane50(213333, 772222), 1) . ",1000,$lat,$lon,\n"
    . "Other Hill,Elsewhere,40,131,$latC,$lonC,Abney level\n");
$res2 = $tmp . '/results2.csv';
$o = [];
exec("ELEVATION_DATA_DIR=" . escapeshellarg($tmp . '/data') . ' php ' . escapeshellarg(__DIR__ . '/../tools/compare.php')
    . ' ' . escapeshellarg($dobih) . ' --out=' . escapeshellarg($res2) . ' 2>&1', $o, $rc);
$text = implode("\n", $o);
check('compare.php reads DoBIH headers (exit code)', $rc === 0, $text);
check('compare.php reports the skipped types row', str_contains($text, 'Skipped 1 row'), $text);
check('compare.php stats by source and height band', str_contains($text, 'By the source the NEW feed used') && str_contains($text, 'OST50 (1 points)') && str_contains($text, 'SRTM (1 points)'), $text);
$rows2 = is_file($res2) ? array_map('str_getcsv', file($res2, FILE_IGNORE_NEW_LINES)) : [];
check('compare.php DoBIH CSV has 2 data rows', count($rows2) === 3, (string) count($rows2));

// ---- compare.php --sample keeps the requested number of points ----
$many = $tmp . '/many.csv';
$lines = "lat,lon,ref_m\n";
for ($k = 0; $k < 50; $k++) {
    $lines .= sprintf("%.5f,%.5f,40\n", $latC, $lonC + $k * 0.0001);
}
file_put_contents($many, $lines);
$res3 = $tmp . '/results3.csv';
$o = [];
exec("ELEVATION_DATA_DIR=" . escapeshellarg($tmp . '/data') . ' php ' . escapeshellarg(__DIR__ . '/../tools/compare.php')
    . ' ' . escapeshellarg($many) . ' --sample=10 --out=' . escapeshellarg($res3) . ' 2>&1', $o, $rc);
check('compare.php --sample=10', $rc === 0 && is_file($res3) && count(file($res3)) === 11, implode(' | ', $o));

if ($pid > 0) {
    posix_kill($pid, SIGTERM);
}

// ---- tidy up -----------------------------------------------------------------------------
exec('rm -rf ' . escapeshellarg($tmp));

echo "\n$checks checks, $failures failed\n";
exit($failures === 0 ? 0 : 1);
