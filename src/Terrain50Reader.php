<?php

declare(strict_types=1);

namespace Ra\Elevation;

/**
 * Elevation source backed by OS Terrain 50 (Great Britain, 50 m grid, OGL).
 *
 * The OS download is a set of 10 km ASCII grid tiles. Parsing text on every
 * request would be slow, so tools/convert_terrain50.php converts each tile
 * once into a compact binary ".t50" file that this class reads directly:
 *
 *   bytes 0-3    magic "T50" + version byte (1)
 *   bytes 4-7    ncols            (uint32 little-endian)
 *   bytes 8-11   nrows            (uint32)
 *   bytes 12-15  xll, easting of the tile's lower-left corner   (uint32)
 *   bytes 16-19  yll, northing of the tile's lower-left corner  (uint32)
 *   bytes 20-23  cell size in metres (uint32, 50)
 *   bytes 24-    ncols*nrows signed 16-bit heights in DECIMETRES, little-endian,
 *                row-major, northernmost row first. -32768 means no data.
 *
 * Each tile is 200 x 200 cells = 80 KB, so a whole tile is read in one go and
 * kept in memory; a small cache avoids re-reading tiles for routes that stay
 * inside a few tiles.
 *
 * Grid convention: cell (col,row) covers a 50 m square and its value is taken
 * as the height at the cell centre (ASCII-grid "xllcorner" semantics).
 */
final class Terrain50Reader implements ElevationSource
{
    private const HEADER_BYTES = 24;
    private const NODATA = -32768;
    private const CELL = 50;
    private const TILE_SIZE = 10000; // metres

    /** @var array<string, array{data: string, ncols: int, nrows: int}|false> */
    private array $tiles = [];

    public function __construct(private readonly string $dir, private readonly int $maxCachedTiles = 24)
    {
    }

    public function name(): string
    {
        return 'OST50';
    }

    public function getElevation(float $lat, float $lon, bool $interpolate): ?float
    {
        [$e, $n] = OsGrid::fromLatLon($lat, $lon);
        if (OsGrid::tileName($e, $n) === null) {
            return null; // outside the National Grid
        }

        if ($interpolate) {
            // Bilinear between the four nearest cell CENTRES.
            $fx = $e / self::CELL - 0.5;
            $fy = $n / self::CELL - 0.5;
            $ix = (int) floor($fx);
            $iy = (int) floor($fy);
            $tx = $fx - $ix;
            $ty = $fy - $iy;

            $v00 = $this->cell($ix, $iy);
            $v10 = $this->cell($ix + 1, $iy);
            $v01 = $this->cell($ix, $iy + 1);
            $v11 = $this->cell($ix + 1, $iy + 1);
            if ($v00 !== null && $v10 !== null && $v01 !== null && $v11 !== null) {
                $dm = $v00 * (1 - $tx) * (1 - $ty)
                    + $v10 * $tx * (1 - $ty)
                    + $v01 * (1 - $tx) * $ty
                    + $v11 * $tx * $ty;
                return round($dm / 10, 1);
            }
            // A neighbour has no data (coast, missing tile): use the cell the point is in.
        }

        $dm = $this->cell((int) floor($e / self::CELL), (int) floor($n / self::CELL));
        return $dm === null ? null : round($dm / 10, 1);
    }

    /**
     * Height in decimetres of the cell with global index (ix, iy), where
     * ix = floor(easting/50) and iy = floor(northing/50). Because both the
     * cells and the 10 km tiles are aligned to the National Grid, global
     * indexing also works across tile boundaries.
     */
    private function cell(int $ix, int $iy): ?int
    {
        $perTile = intdiv(self::TILE_SIZE, self::CELL); // 200
        $tx = (int) floor($ix / $perTile);
        $ty = (int) floor($iy / $perTile);
        if ($tx < 0 || $ty < 0) {
            return null;
        }

        $name = OsGrid::tileName($tx * self::TILE_SIZE, $ty * self::TILE_SIZE);
        if ($name === null) {
            return null;
        }
        $tile = $this->loadTile($name);
        if ($tile === null) {
            return null;
        }

        $col = $ix - $tx * $perTile;
        $rowFromSouth = $iy - $ty * $perTile;
        if ($col >= $tile['ncols'] || $rowFromSouth >= $tile['nrows']) {
            return null;
        }
        $row = $tile['nrows'] - 1 - $rowFromSouth; // file stores the north row first

        $offset = self::HEADER_BYTES + ($row * $tile['ncols'] + $col) * 2;
        $value = unpack('v', $tile['data'], $offset)[1];
        if ($value >= 0x8000) {
            $value -= 0x10000; // sign-extend
        }
        return $value === self::NODATA ? null : $value;
    }

    /**
     * @return array{data: string, ncols: int, nrows: int}|null null if the tile is not installed
     */
    private function loadTile(string $name): ?array
    {
        if (isset($this->tiles[$name])) {
            return $this->tiles[$name] ?: null;
        }

        $path = $this->dir . '/' . $name . '.t50';
        $tile = false;
        if (is_file($path)) {
            $data = file_get_contents($path);
            if ($data === false || strlen($data) < self::HEADER_BYTES || substr($data, 0, 4) !== "T50\x01") {
                throw new \RuntimeException("Terrain 50 tile $name is not a valid .t50 file");
            }
            $h = unpack('Vncols/Vnrows', $data, 4);
            if (strlen($data) < self::HEADER_BYTES + $h['ncols'] * $h['nrows'] * 2) {
                throw new \RuntimeException("Terrain 50 tile $name is truncated");
            }
            $tile = ['data' => $data, 'ncols' => $h['ncols'], 'nrows' => $h['nrows']];
        }

        // Simple bounded cache: drop the oldest tile when full.
        if (count($this->tiles) >= $this->maxCachedTiles) {
            array_shift($this->tiles);
        }
        $this->tiles[$name] = $tile;
        return $tile ?: null;
    }
}
