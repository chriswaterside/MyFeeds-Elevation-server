<?php

declare(strict_types=1);

/**
 * One-off converter: OS Terrain 50 ASCII grid tiles -> compact binary .t50 tiles.
 *
 * Run it from the command line on your own computer (it does not need to run on
 * the web host), then upload the output folder:
 *
 *   php tools/convert_terrain50.php <input> <output-dir>
 *
 * <input> is the folder you unzipped the OS download into. It is searched
 * recursively for *.asc files, and for *.zip files that contain *.asc files
 * (the OS download nests zips inside the main zip), so you can point it at the
 * unzipped download as it is. Needs PHP's zip extension only if there are
 * nested zips.
 *
 * Output: one <TILE>.t50 per 10 km tile (e.g. NN17.t50), about 80 KB each. See
 * Terrain50Reader for the file layout. Heights are stored to 0.1 m.
 */

require __DIR__ . '/../src/autoload.php';

use Ra\Elevation\OsGrid;

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php convert_terrain50.php <input-dir> <output-dir>\n");
    exit(2);
}
[, $in, $out] = $argv;
if (!is_dir($in)) {
    fwrite(STDERR, "Input folder not found: $in\n");
    exit(2);
}
if (!is_dir($out) && !mkdir($out, 0775, true)) {
    fwrite(STDERR, "Cannot create output folder: $out\n");
    exit(2);
}

/**
 * Convert the text of one .asc file. Returns the tile name, or throws.
 */
function convertAsc(string $text, string $label, string $out): string
{
    $lines = preg_split('/\R/', trim($text));
    $hdr = [];
    $i = 0;
    // The header is six "key value" lines.
    for (; $i < count($lines) && preg_match('/^\s*([A-Za-z_]+)\s+(-?[0-9.]+)\s*$/', $lines[$i], $m); $i++) {
        $hdr[strtolower($m[1])] = (float) $m[2];
    }
    foreach (['ncols', 'nrows', 'cellsize'] as $k) {
        if (!isset($hdr[$k])) {
            throw new RuntimeException("$label: header is missing $k");
        }
    }
    $cell = $hdr['cellsize'];
    // Lower-left corner of the grid, whichever convention the header uses.
    $xll = $hdr['xllcorner'] ?? (isset($hdr['xllcenter']) ? $hdr['xllcenter'] - $cell / 2 : null);
    $yll = $hdr['yllcorner'] ?? (isset($hdr['yllcenter']) ? $hdr['yllcenter'] - $cell / 2 : null);
    if ($xll === null || $yll === null) {
        throw new RuntimeException("$label: header has no lower-left corner");
    }
    $ncols = (int) $hdr['ncols'];
    $nrows = (int) $hdr['nrows'];
    $nodata = $hdr['nodata_value'] ?? -9999.0;

    if ((int) $cell !== 50 || fmod($xll, 10000) !== 0.0 || fmod($yll, 10000) !== 0.0 || $ncols !== 200 || $nrows !== 200) {
        throw new RuntimeException("$label: not a standard 10 km / 50 m Terrain 50 tile");
    }
    $name = OsGrid::tileName($xll + 1, $yll + 1);
    if ($name === null) {
        throw new RuntimeException("$label: tile is outside the National Grid");
    }

    $rows = array_slice($lines, $i);
    if (count($rows) < $nrows) {
        throw new RuntimeException("$label: expected $nrows rows, found " . count($rows));
    }
    $bin = "T50\x01" . pack('V5', $ncols, $nrows, (int) $xll, (int) $yll, (int) $cell);
    for ($r = 0; $r < $nrows; $r++) {
        $vals = preg_split('/\s+/', trim($rows[$r]));
        if (count($vals) !== $ncols) {
            throw new RuntimeException("$label: row $r has " . count($vals) . " values, expected $ncols");
        }
        foreach ($vals as $v) {
            $f = (float) $v;
            if ($f == $nodata) {
                $dm = -32768; // reserved "no data" marker
            } else {
                $dm = (int) round($f * 10);
                if ($dm < -32767 || $dm > 32767) {
                    throw new RuntimeException("$label: height $f m is out of range for 16-bit storage");
                }
            }
            $bin .= pack('v', $dm & 0xFFFF);
        }
    }
    file_put_contents("$out/$name.t50", $bin);
    return $name;
}

$done = 0;
$failed = 0;
$handle = function (string $text, string $label) use ($out, &$done, &$failed): void {
    try {
        convertAsc($text, $label, $out);
        $done++;
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, 'SKIPPED ' . $e->getMessage() . "\n");
    }
};

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($in, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $path = $file->getPathname();
    $ext = strtolower($file->getExtension());
    if ($ext === 'asc') {
        $handle((string) file_get_contents($path), $path);
    } elseif ($ext === 'zip') {
        if (!class_exists('ZipArchive')) {
            fwrite(STDERR, "SKIPPED $path: PHP zip extension not available; unzip it first\n");
            continue;
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            fwrite(STDERR, "SKIPPED $path: cannot open zip\n");
            continue;
        }
        for ($k = 0; $k < $zip->numFiles; $k++) {
            $entry = $zip->getNameIndex($k);
            if (strtolower(pathinfo($entry, PATHINFO_EXTENSION)) === 'asc') {
                $handle((string) $zip->getFromIndex($k), "$path:$entry");
            }
        }
        $zip->close();
    }
}

echo "Converted $done tiles into $out" . ($failed ? " ($failed skipped, see messages above)" : '') . "\n";
exit($failed ? 1 : 0);
