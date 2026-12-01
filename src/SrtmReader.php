<?php

declare(strict_types=1);

namespace Ra\Elevation;

/**
 * Elevation source backed by CGIAR-CSI SRTM v4.x GeoTIFF tiles
 * (files named srtm_XX_YY.tif, 5 x 5 degrees, 3 arc-second pixels).
 *
 * This replaces the old SRTMGeoTIFFReader. What changed, and why:
 *
 *  - Pixel maths. The old code scaled by (rows-1)/(cols-1), which shifts the
 *    position by up to one pixel (~90 m) towards the tile's far edge. Here each
 *    pixel is an area whose value applies at its centre, and positions come
 *    from the file's own GeoTIFF georeferencing tags (with a nominal fallback).
 *  - Bilinear interpolation reads neighbouring pixels across tile edges instead
 *    of running off the end of a tile, and falls back to the nearest pixel when
 *    a neighbour is a void.
 *  - Void test. The old constant 0x8000 never matched the signed value -32768.
 *  - The TIFF header is parsed once per tile (strip offsets cached), honours
 *    the file's byte order, and handles single-strip files.
 *  - Errors are exceptions only for genuinely bad files. A missing tile simply
 *    means "no data here" (returns null), because ocean tiles are not supplied.
 *
 * Supported files: uncompressed, striped, one band of 16-bit signed integers
 * (what CGIAR distributes). Compressed or tiled GeoTIFFs are rejected with a
 * clear message rather than read incorrectly.
 */
final class SrtmReader implements ElevationSource
{
    private const NODATA = -32768;
    private const DEGREES_PER_TILE = 5;
    private const MAX_LAT = 60;

    // TIFF tag numbers
    private const TAG_WIDTH = 256;
    private const TAG_LENGTH = 257;
    private const TAG_BITS = 258;
    private const TAG_COMPRESSION = 259;
    private const TAG_STRIP_OFFSETS = 273;
    private const TAG_SAMPLES = 277;
    private const TAG_ROWS_PER_STRIP = 278;
    private const TAG_TILE_WIDTH = 322;
    private const TAG_SAMPLE_FORMAT = 339;
    private const TAG_PIXEL_SCALE = 33550;
    private const TAG_TIEPOINT = 33922;

    /** @var array<string, array<string, mixed>|false> tile metadata by file name (false = not installed) */
    private array $tiles = [];
    /** @var array<string, resource> */
    private array $handles = [];

    public function __construct(private readonly string $dir, private readonly int $maxOpenFiles = 6)
    {
    }

    public function __destruct()
    {
        foreach ($this->handles as $fp) {
            fclose($fp);
        }
    }

    public function name(): string
    {
        return 'SRTM';
    }

    public function getElevation(float $lat, float $lon, bool $interpolate): ?float
    {
        $tile = $this->tileFor($lat, $lon);
        if ($tile === null) {
            return null;
        }

        if ($interpolate) {
            // Position in pixel units measured from pixel CENTRES, so the four
            // surrounding centres bracket the point.
            $fx = ($lon - $tile['x0']) / $tile['dx'] - 0.5;
            $fy = ($tile['y0'] - $lat) / $tile['dy'] - 0.5;
            $ix = (int) floor($fx);
            $iy = (int) floor($fy);
            $tx = $fx - $ix;
            $ty = $fy - $iy;

            $corner = function (int $i, int $j) use ($tile): ?int {
                // Centre of pixel (i, j) in this tile's grid; the lookup picks the
                // right tile automatically if (i, j) is just outside this one.
                return $this->valueAt(
                    $tile['y0'] - ($j + 0.5) * $tile['dy'],
                    $tile['x0'] + ($i + 0.5) * $tile['dx']
                );
            };
            $v00 = $corner($ix, $iy);
            $v10 = $corner($ix + 1, $iy);
            $v01 = $corner($ix, $iy + 1);
            $v11 = $corner($ix + 1, $iy + 1);
            if ($v00 !== null && $v10 !== null && $v01 !== null && $v11 !== null) {
                $v = $v00 * (1 - $tx) * (1 - $ty)
                    + $v10 * $tx * (1 - $ty)
                    + $v01 * (1 - $tx) * $ty
                    + $v11 * $tx * $ty;
                return round($v, 1);
            }
            // Fall through to the nearest pixel if any neighbour is a void.
        }

        $v = $this->valueAt($lat, $lon);
        return $v === null ? null : (float) $v;
    }

    /**
     * Raw value of the pixel containing (lat, lon), or null for no tile / void.
     */
    private function valueAt(float $lat, float $lon): ?int
    {
        $tile = $this->tileFor($lat, $lon);
        if ($tile === null) {
            return null;
        }
        $col = (int) floor(($lon - $tile['x0']) / $tile['dx']);
        $row = (int) floor(($tile['y0'] - $lat) / $tile['dy']);
        if ($col < 0 || $row < 0 || $col >= $tile['width'] || $row >= $tile['height']) {
            return null;
        }

        $strip = intdiv($row, $tile['rowsPerStrip']);
        $rowInStrip = $row - $strip * $tile['rowsPerStrip'];
        $offset = $tile['stripOffsets'][$strip] + ($rowInStrip * $tile['width'] + $col) * 2;

        $fp = $this->handles[$tile['file']];
        fseek($fp, $offset);
        $bytes = fread($fp, 2);
        if ($bytes === false || strlen($bytes) !== 2) {
            throw new \RuntimeException("Unexpected end of file reading {$tile['file']}");
        }
        $v = unpack($tile['littleEndian'] ? 'v' : 'n', $bytes)[1];
        if ($v >= 0x8000) {
            $v -= 0x10000;
        }
        return $v === self::NODATA ? null : $v;
    }

    /**
     * Metadata for the tile covering a position (opening and parsing it if needed),
     * or null when there is no such tile on disk.
     *
     * @return array<string, mixed>|null
     */
    private function tileFor(float $lat, float $lon): ?array
    {
        // CGIAR tiling: columns 01-72 eastwards from 180W, rows 01-24 southwards from 60N.
        if ($lat <= -self::MAX_LAT || $lat > self::MAX_LAT || $lon < -180 || $lon >= 180) {
            return null;
        }
        $h = (int) floor(($lon + 180) / self::DEGREES_PER_TILE) + 1;
        $v = (int) floor((self::MAX_LAT - $lat) / self::DEGREES_PER_TILE) + 1;
        $file = sprintf('srtm_%02d_%02d.tif', $h, $v);

        if (isset($this->tiles[$file])) {
            $t = $this->tiles[$file];
            if ($t === false) {
                return null;
            }
            if (!isset($this->handles[$file])) {
                $this->open($file); // handle was recycled; reopen using cached metadata
            }
            return $t;
        }

        $path = $this->dir . '/' . $file;
        if (!is_file($path)) {
            $this->tiles[$file] = false;
            return null;
        }
        $this->open($file);
        $this->tiles[$file] = $this->parseHeader($file, $h, $v);
        return $this->tiles[$file];
    }

    private function open(string $file): void
    {
        // Close the oldest handle when too many are open (shared hosts limit descriptors).
        while (count($this->handles) >= $this->maxOpenFiles) {
            $oldest = array_key_first($this->handles);
            fclose($this->handles[$oldest]);
            unset($this->handles[$oldest]);
        }
        $fp = fopen($this->dir . '/' . $file, 'rb');
        if ($fp === false) {
            throw new \RuntimeException("Could not open SRTM tile $file");
        }
        $this->handles[$file] = $fp;
    }

    /**
     * Parse the TIFF header and first IFD of an open tile.
     *
     * @return array<string, mixed>
     */
    private function parseHeader(string $file, int $h, int $v): array
    {
        $fp = $this->handles[$file];
        fseek($fp, 0);
        $head = fread($fp, 8);
        if ($head === false || strlen($head) < 8) {
            throw new \RuntimeException("$file is not a TIFF file");
        }
        $order = substr($head, 0, 2);
        if ($order !== 'II' && $order !== 'MM') {
            throw new \RuntimeException("$file is not a TIFF file");
        }
        $le = $order === 'II';
        $u16 = fn(string $b, int $o = 0): int => unpack($le ? 'v' : 'n', $b, $o)[1];
        $u32 = fn(string $b, int $o = 0): int => unpack($le ? 'V' : 'N', $b, $o)[1];
        $f64 = fn(string $b, int $o = 0): float => unpack($le ? 'e' : 'E', $b, $o)[1];

        if ($u16($head, 2) !== 42) {
            throw new \RuntimeException("$file: only classic TIFF (not BigTIFF) is supported");
        }

        fseek($fp, $u32($head, 4));
        $count = $u16((string) fread($fp, 2));
        $ifd = (string) fread($fp, $count * 12);

        // Read a tag's values (SHORT, LONG or DOUBLE) from its 12-byte IFD entry.
        $values = function (array $entry) use ($fp, $le, $u16, $u32, $f64): array {
            $sizes = [3 => 2, 4 => 4, 12 => 8, 16 => 8];
            if (!isset($sizes[$entry['type']])) {
                return [];
            }
            $size = $sizes[$entry['type']];
            $len = $size * $entry['count'];
            if ($len <= 4) {
                $raw = substr($entry['field'], 0, $len);
            } else {
                fseek($fp, $u32($entry['field']));
                $raw = (string) fread($fp, $len);
            }
            $out = [];
            for ($i = 0; $i < $entry['count']; $i++) {
                $out[] = match ($entry['type']) {
                    3 => $u16($raw, $i * 2),
                    4 => $u32($raw, $i * 4),
                    default => $f64($raw, $i * 8),
                };
            }
            return $out;
        };

        $tags = [];
        for ($i = 0; $i < $count; $i++) {
            $e = substr($ifd, $i * 12, 12);
            $tags[$u16($e, 0)] = ['type' => $u16($e, 2), 'count' => $u32($e, 4), 'field' => substr($e, 8, 4)];
        }

        $get = fn(int $tag, $default = null) => isset($tags[$tag]) ? ($values($tags[$tag])[0] ?? $default) : $default;

        $width = (int) $get(self::TAG_WIDTH);
        $height = (int) $get(self::TAG_LENGTH);
        if ($width < 1 || $height < 1) {
            throw new \RuntimeException("$file: missing image dimensions");
        }
        if (isset($tags[self::TAG_TILE_WIDTH])) {
            throw new \RuntimeException("$file: tiled GeoTIFFs are not supported (use stripped, uncompressed)");
        }
        if ((int) $get(self::TAG_COMPRESSION, 1) !== 1) {
            throw new \RuntimeException("$file: compressed GeoTIFFs are not supported");
        }
        if ((int) $get(self::TAG_BITS, 16) !== 16 || (int) $get(self::TAG_SAMPLES, 1) !== 1) {
            throw new \RuntimeException("$file: expected one 16-bit band");
        }
        if ((int) $get(self::TAG_SAMPLE_FORMAT, 2) !== 2) {
            throw new \RuntimeException("$file: expected signed 16-bit integers");
        }

        $rowsPerStrip = (int) $get(self::TAG_ROWS_PER_STRIP, $height);
        if ($rowsPerStrip < 1 || $rowsPerStrip > $height) {
            $rowsPerStrip = $height; // 2^32-1 is the TIFF way of saying "whole image"
        }
        if (!isset($tags[self::TAG_STRIP_OFFSETS])) {
            throw new \RuntimeException("$file: no strip offsets");
        }
        $stripOffsets = $values($tags[self::TAG_STRIP_OFFSETS]);
        if (count($stripOffsets) < intdiv($height + $rowsPerStrip - 1, $rowsPerStrip)) {
            throw new \RuntimeException("$file: strip offset table is too short");
        }

        // Georeferencing: ModelPixelScale (dx, dy, dz) and ModelTiepoint (i, j, k, X, Y, Z).
        $scale = isset($tags[self::TAG_PIXEL_SCALE]) ? $values($tags[self::TAG_PIXEL_SCALE]) : [];
        $tie = isset($tags[self::TAG_TIEPOINT]) ? $values($tags[self::TAG_TIEPOINT]) : [];
        if (count($scale) >= 2 && count($tie) >= 6) {
            $dx = (float) $scale[0];
            $dy = (float) $scale[1];
            $x0 = $tie[3] - $tie[0] * $dx;
            $y0 = $tie[4] + $tie[1] * $dy;
        } else {
            // Nominal CGIAR grid
            $dx = self::DEGREES_PER_TILE / $width;
            $dy = self::DEGREES_PER_TILE / $height;
            $x0 = -180 + ($h - 1) * self::DEGREES_PER_TILE;
            $y0 = self::MAX_LAT - ($v - 1) * self::DEGREES_PER_TILE;
        }

        return [
            'file' => $file,
            'littleEndian' => $le,
            'width' => $width,
            'height' => $height,
            'rowsPerStrip' => $rowsPerStrip,
            'stripOffsets' => $stripOffsets,
            'x0' => (float) $x0,
            'y0' => (float) $y0,
            'dx' => $dx,
            'dy' => $dy,
        ];
    }
}
