<?php

declare(strict_types=1);

/**
 * Compare elevation sources on a list of locations, side by side.
 *
 *   php tools/compare.php points.csv [--old-url=https://.../elevation02/index.php] [--out=results.csv]
 *                                    [--sample=N] [--table] [--batch=500]
 *
 *   --sample=N   use a random (repeatable) sample of N points from a big file
 *   --table      print the per-point table even for large files (it is shown automatically up to 60 points)
 *   --batch=N    points per request when fetching from --old-url (default 500)
 *
 * points.csv has a header row and these columns (names are not case sensitive):
 *   lat, lon         required, WGS84 decimal degrees
 *   name             optional label
 *   ref_m            optional "true" height in metres (summit, trig pillar, surveyed point...)
 *   old_m            optional height your OLD feed gave for this point
 * Lines starting with # are ignored. These alternative header names are also understood, so the
 * Database of British and Irish Hills (DoBIH) CSV can be used as it is: Latitude, Longitude, Metres
 * (= ref_m). Rows without a numeric latitude/longitude, such as that file's second "column type" row,
 * are skipped and counted.
 *
 * Columns shown for every point:
 *   OLD          from old_m, or fetched live from --old-url (the old feed's JSON)
 *   SRTM n / i   new SRTM reader, nearest pixel / bilinear
 *   OST50 n / i  Terrain 50, nearest cell / bilinear
 *   NEW          what the new feed itself returns (tiers + interpolation from config.php), with its source
 *
 * Then summary statistics:
 *   - against ref_m (if supplied): mean error (bias), mean absolute error, RMSE, worst case, per column
 *   - the same for NEW and OLD split by the source NEW used (OST50 / SRTM) and by reference-height band
 *   - NEW minus OLD: how much the new feed changes the old answers
 *
 * The data folder comes from config.php / ELEVATION_DATA_DIR, as for the feed itself.
 */

$root = is_file(__DIR__ . '/src/autoload.php') ? __DIR__ : dirname(__DIR__);
require $root . '/src/autoload.php';

use Ra\Elevation\ElevationService;
use Ra\Elevation\SrtmReader;
use Ra\Elevation\Terrain50Reader;

// ---- arguments ---------------------------------------------------------------------
$opts = ['old-url' => null, 'out' => null, 'sample' => null, 'batch' => '500'];
$showTable = false;
$csvPath = null;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--table' || $a === '-table') {
        $showTable = true;
    } elseif (preg_match('/^--?([a-z-]+)=(.*)$/', $a, $m)) { // one or two leading dashes both work
        if (!array_key_exists($m[1], $opts)) {
            fwrite(STDERR, "Unknown option: $a\nOptions: --old-url=URL --out=file.csv --sample=N --batch=N --table\n");
            exit(2);
        }
        $opts[$m[1]] = $m[2];
    } elseif (str_starts_with($a, '-')) {
        fwrite(STDERR, "Unknown option: $a\nOptions: --old-url=URL --out=file.csv --sample=N --batch=N --table\n");
        exit(2);
    } else {
        $csvPath = $a;
    }
}
if ($csvPath === null) {
    fwrite(STDERR, "Usage: php compare.php points.csv [--old-url=URL] [--out=results.csv] [--sample=N] [--table] [--batch=N]\n");
    exit(2);
}
if (!is_file($csvPath)) {
    fwrite(STDERR, "Cannot find the CSV file \"$csvPath\" (looked in the current folder: " . getcwd() . ")\nGive the full path, e.g. D:\\data\\mountains.csv\n");
    exit(2);
}

// ---- read the points ---------------------------------------------------------------
$fh = fopen($csvPath, 'rb');
$header = null;
$points = [];
$skipped = 0;
while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    if ($row === [null] || ($row[0] !== null && str_starts_with(ltrim((string) $row[0]), '#'))) {
        continue;
    }
    if ($header === null) {
        $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $row[0]); // Excel's byte-order mark
        $header = array_map(fn($h) => strtolower(trim((string) $h)), $row);
        // Accept the DoBIH column names.
        foreach (['latitude' => 'lat', 'longitude' => 'lon'] as $from => $to) {
            if (!in_array($to, $header, true) && ($k = array_search($from, $header, true)) !== false) {
                $header[$k] = $to;
            }
        }
        if (!in_array('ref_m', $header, true) && ($k = array_search('metres', $header, true)) !== false) {
            $header[$k] = 'ref_m';
        }
        if (!in_array('lat', $header, true) || !in_array('lon', $header, true)) {
            fwrite(STDERR, "The first row must be a header containing at least: lat, lon\n");
            exit(2);
        }
        continue;
    }
    $rec = [];
    foreach ($header as $i => $h) {
        $rec[$h] = isset($row[$i]) ? trim((string) $row[$i]) : '';
    }
    if (!is_numeric($rec['lat']) || !is_numeric($rec['lon'])) {
        $skipped++;
        continue;
    }
    $num = fn(string $k): ?float => (isset($rec[$k]) && is_numeric($rec[$k])) ? (float) $rec[$k] : null;
    $points[] = [
        'name' => $rec['name'] ?? '',
        'lat' => (float) $rec['lat'],
        'lon' => (float) $rec['lon'],
        'ref' => $num('ref_m'),
        'old' => $num('old_m'),
    ];
}
fclose($fh);
if (!$points) {
    fwrite(STDERR, "No usable points in $csvPath\n");
    exit(2);
}
if ($skipped > 0) {
    fwrite(STDERR, "Skipped $skipped row(s) without a numeric lat/lon.\n");
}
if ($opts['sample'] !== null && ctype_digit($opts['sample']) && (int) $opts['sample'] < count($points)) {
    mt_srand(12345); // fixed seed so the same sample is chosen every run
    $keys = array_keys($points);
    shuffle($keys);
    $points = array_values(array_intersect_key($points, array_flip(array_slice($keys, 0, (int) $opts['sample']))));
    fwrite(STDERR, 'Using a random sample of ' . count($points) . " points.\n");
}
$showTable = $showTable || count($points) <= 60;

// ---- optionally ask the old feed (in batches, so big files do not hit its request limit) --------
if ($opts['old-url'] !== null) {
    $batch = max(1, (int) $opts['batch']);
    $failedBatches = 0;
    foreach (array_chunk(array_keys($points), $batch) as $chunk) {
        $body = http_build_query(['data' => json_encode(array_map(fn($i) => [$points[$i]['lat'], $points[$i]['lon']], $chunk))]);
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => $body,
            'timeout' => 120,
            'ignore_errors' => true,
        ]]);
        $resp = @file_get_contents($opts['old-url'], false, $ctx);
        $json = $resp === false ? null : json_decode($resp, true);
        if (!is_array($json) || count($json) !== count($chunk)) {
            $failedBatches++;
            continue;
        }
        foreach ($chunk as $k => $i) {
            $v = $json[$k][2] ?? null;
            // The old feed used -1 / -2 for "no data" / "error".
            if (is_numeric($v) && $v > -100) {
                $points[$i]['old'] = (float) $v;
            }
        }
    }
    if ($failedBatches > 0) {
        fwrite(STDERR, "$failedBatches batch(es) of up to $batch points got no usable answer from {$opts['old-url']}; those old values are blank.\n");
    }
}

// ---- run the new readers -------------------------------------------------------------
$config = require $root . '/config.php';
$t50 = new Terrain50Reader($config['terrain50_dir']);
$srtm = new SrtmReader($config['srtm_dir']);
$sources = [];
foreach ($config['sources'] as $s) {
    $sources[] = $s === 'terrain50' ? $t50 : $srtm;
}
$service = new ElevationService($sources, $config['interpolate']);

$safe = static function (callable $f): ?float {
    try {
        return $f();
    } catch (Throwable $e) {
        fwrite(STDERR, 'Reader error: ' . $e->getMessage() . "\n");
        return null;
    }
};

$colNames = ['OLD', 'SRTM n', 'SRTM i', 'OST50 n', 'OST50 i', 'NEW'];
$results = [];
// Process in geographic order so each data tile is read once rather than repeatedly.
$order = array_keys($points);
usort($order, fn($a, $b) => [(int) floor($points[$a]['lat'] * 10), $points[$a]['lon']] <=> [(int) floor($points[$b]['lat'] * 10), $points[$b]['lon']]);
$done = 0;
foreach ($order as $idx) {
    $p = $points[$idx];
    if (++$done % 2000 === 0) {
        fwrite(STDERR, "  ... $done of " . count($points) . "\n");
    }
    $new = ['elevation' => null, 'source' => null];
    try {
        $new = $service->lookup($p['lat'], $p['lon']);
    } catch (Throwable $e) {
        fwrite(STDERR, 'Reader error: ' . $e->getMessage() . "\n");
    }
    $results[$idx] = [
        'OLD' => $p['old'],
        'SRTM n' => $safe(fn() => $srtm->getElevation($p['lat'], $p['lon'], false)),
        'SRTM i' => $safe(fn() => $srtm->getElevation($p['lat'], $p['lon'], true)),
        'OST50 n' => $safe(fn() => $t50->getElevation($p['lat'], $p['lon'], false)),
        'OST50 i' => $safe(fn() => $t50->getElevation($p['lat'], $p['lon'], true)),
        'NEW' => $new['elevation'],
        'source' => $new['source'],
    ];
}
ksort($results);

// ---- print the table -----------------------------------------------------------------
$fmt = fn(?float $v): string => $v === null ? '-' : number_format($v, 1, '.', '');
if ($showTable) {
    printf("\n%-24s %8s", 'Point', 'Ref');
    foreach ($colNames as $c) {
        printf(' %8s', $c);
    }
    echo "  Source\n" . str_repeat('-', 24 + 9 + 9 * count($colNames) + 8) . "\n";
}
foreach ($showTable ? $points : [] as $i => $p) {
    $label = $p['name'] !== '' ? $p['name'] : sprintf('%.4f,%.4f', $p['lat'], $p['lon']);
    printf("%-24s %8s", mb_substr($label, 0, 24), $fmt($p['ref']));
    foreach ($colNames as $c) {
        printf(' %8s', $fmt($results[$i][$c]));
    }
    echo '  ' . ($results[$i]['source'] ?? '-') . "\n";
}

// ---- summary statistics --------------------------------------------------------------
/** @param list<float> $d differences */
function stats(array $d): string
{
    $n = count($d);
    if ($n === 0) {
        return 'no data';
    }
    $abs = array_map('abs', $d);
    $worst = max($abs);
    return sprintf(
        'n=%-3d bias %+7.1f   MAE %6.1f   RMSE %6.1f   worst %6.1f',
        $n,
        array_sum($d) / $n,
        array_sum($abs) / $n,
        sqrt(array_sum(array_map(fn($x) => $x * $x, $d)) / $n),
        $worst
    );
}

$hasRef = array_filter($points, fn($p) => $p['ref'] !== null) !== [];

/**
 * Print error statistics (column minus reference) for the given columns over the given point indexes.
 *
 * @param list<int>    $indexes
 * @param list<string> $cols
 */
$printRefStats = function (array $indexes, array $cols) use ($points, $results): void {
    foreach ($cols as $c) {
        $d = [];
        foreach ($indexes as $i) {
            if ($points[$i]['ref'] !== null && $results[$i][$c] !== null) {
                $d[] = $results[$i][$c] - $points[$i]['ref'];
            }
        }
        printf("  %-8s %s\n", $c, stats($d));
    }
};

if ($hasRef) {
    echo "\nError against ref_m (column minus reference, metres; bias > 0 means reads high):\n";
    $printRefStats(array_keys($points), $colNames);

    // Split by which source the new feed used, e.g. Terrain 50 in Great Britain, SRTM elsewhere.
    $bySource = [];
    foreach ($results as $i => $r) {
        $bySource[$r['source'] ?? 'no data'][] = $i;
    }
    ksort($bySource);
    echo "\nBy the source the NEW feed used:\n";
    foreach ($bySource as $src => $idx) {
        echo "  $src (" . count($idx) . " points)\n";
        $printRefStats($idx, ['OLD', 'NEW']);
    }

    // Split by reference height: sharp tops are where a coarse grid under-reads.
    $bands = ['under 300 m' => [-1e9, 300], '300 to 600 m' => [300, 600], '600 to 900 m' => [600, 900], '900 m and over' => [900, 1e9]];
    echo "\nBy reference height:\n";
    foreach ($bands as $label => [$lo, $hi]) {
        $idx = array_keys(array_filter($points, fn($p) => $p['ref'] !== null && $p['ref'] >= $lo && $p['ref'] < $hi));
        if (count($idx) >= 5) {
            echo "  $label (" . count($idx) . " points)\n";
            $printRefStats($idx, ['OLD', 'NEW']);
        }
    }
}
$d = [];
foreach ($points as $i => $p) {
    if ($p['old'] !== null && $results[$i]['NEW'] !== null) {
        $d[] = $results[$i]['NEW'] - $p['old'];
    }
}
if ($d) {
    echo "\nNEW minus OLD (how much the new feed changes the old answers):\n  " . stats($d) . "\n";
}
echo "\n'-' / 'no data' means that source has no data for the point.\n";

// ---- optional CSV output ---------------------------------------------------------------
if ($opts['out'] !== null) {
    $out = fopen($opts['out'], 'wb');
    fputcsv($out, array_merge(['name', 'lat', 'lon', 'ref_m'], array_map(fn($c) => str_replace(' ', '_', $c), $colNames), ['source']), ',', '"', '');
    foreach ($points as $i => $p) {
        fputcsv($out, array_merge(
            [$p['name'], $p['lat'], $p['lon'], $p['ref']],
            array_map(fn($c) => $results[$i][$c], $colNames),
            [$results[$i]['source']]
        ), ',', '"', '');
    }
    fclose($out);
    echo "Wrote {$opts['out']}\n";
}
