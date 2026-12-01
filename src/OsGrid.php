<?php

declare(strict_types=1);

namespace Ra\Elevation;

/**
 * Converts WGS84 latitude/longitude to Ordnance Survey National Grid
 * eastings/northings (EPSG:27700), and names the 10 km tiles used by
 * OS Terrain 50.
 *
 * Accuracy: this uses the standard 7-parameter Helmert datum shift, which is
 * good to about +/-5 m across Great Britain. The official OSTN15 grid
 * transformation is accurate to centimetres but needs a ~15 MB data file.
 * Terrain 50 cells are 50 m wide, so a few metres of positional error is
 * well inside one cell and is not worth the extra data.
 */
final class OsGrid
{
    /** Approximate extent of the National Grid over Great Britain (metres). */
    public const MAX_EASTING = 700000;
    public const MAX_NORTHING = 1300000;

    /**
     * @return array{0: float, 1: float} [easting, northing] in metres
     */
    public static function fromLatLon(float $lat, float $lon): array
    {
        // --- WGS84 geodetic -> WGS84 cartesian
        $a = 6378137.0;
        $f = 1 / 298.257223563;
        $e2 = 2 * $f - $f * $f;
        $phi = deg2rad($lat);
        $lam = deg2rad($lon);
        $nu = $a / sqrt(1 - $e2 * sin($phi) ** 2);
        $x = $nu * cos($phi) * cos($lam);
        $y = $nu * cos($phi) * sin($lam);
        $z = $nu * (1 - $e2) * sin($phi);

        // --- Helmert shift WGS84 -> OSGB36 (parameters from OS "A guide to coordinate systems in Great Britain")
        $tx = -446.448;
        $ty = 125.157;
        $tz = -542.060;
        $s = 20.4894e-6;
        $arcsec = M_PI / (180 * 3600);
        $rx = -0.1502 * $arcsec;
        $ry = -0.2470 * $arcsec;
        $rz = -0.8421 * $arcsec;
        $x2 = $tx + $x * (1 + $s) - $y * $rz + $z * $ry;
        $y2 = $ty + $x * $rz + $y * (1 + $s) - $z * $rx;
        $z2 = $tz - $x * $ry + $y * $rx + $z * (1 + $s);

        // --- OSGB36 cartesian -> geodetic on the Airy 1830 ellipsoid
        $a = 6377563.396;
        $b = 6356256.909;
        $e2 = 1 - ($b * $b) / ($a * $a);
        $p = sqrt($x2 * $x2 + $y2 * $y2);
        $phi = atan2($z2, $p * (1 - $e2));
        for ($i = 0; $i < 10; $i++) {
            $nu = $a / sqrt(1 - $e2 * sin($phi) ** 2);
            $next = atan2($z2 + $e2 * $nu * sin($phi), $p);
            $done = abs($next - $phi) < 1e-12;
            $phi = $next;
            if ($done) {
                break;
            }
        }
        $lam = atan2($y2, $x2);

        // --- Transverse Mercator projection (National Grid parameters)
        $F0 = 0.9996012717;
        $phi0 = deg2rad(49.0);
        $lam0 = deg2rad(-2.0);
        $N0 = -100000.0;
        $E0 = 400000.0;
        $n = ($a - $b) / ($a + $b);

        $sin = sin($phi);
        $cos = cos($phi);
        $tan = tan($phi);
        $nu = $a * $F0 / sqrt(1 - $e2 * $sin * $sin);
        $rho = $a * $F0 * (1 - $e2) / (1 - $e2 * $sin * $sin) ** 1.5;
        $eta2 = $nu / $rho - 1;

        $dphi = $phi - $phi0;
        $sphi = $phi + $phi0;
        $Ma = (1 + $n + (5 / 4) * $n ** 2 + (5 / 4) * $n ** 3) * $dphi;
        $Mb = (3 * $n + 3 * $n ** 2 + (21 / 8) * $n ** 3) * sin($dphi) * cos($sphi);
        $Mc = ((15 / 8) * $n ** 2 + (15 / 8) * $n ** 3) * sin(2 * $dphi) * cos(2 * $sphi);
        $Md = (35 / 24) * $n ** 3 * sin(3 * $dphi) * cos(3 * $sphi);
        $M = $b * $F0 * ($Ma - $Mb + $Mc - $Md);

        $I = $M + $N0;
        $II = ($nu / 2) * $sin * $cos;
        $III = ($nu / 24) * $sin * $cos ** 3 * (5 - $tan ** 2 + 9 * $eta2);
        $IIIA = ($nu / 720) * $sin * $cos ** 5 * (61 - 58 * $tan ** 2 + $tan ** 4);
        $IV = $nu * $cos;
        $V = ($nu / 6) * $cos ** 3 * ($nu / $rho - $tan ** 2);
        $VI = ($nu / 120) * $cos ** 5 * (5 - 18 * $tan ** 2 + $tan ** 4 + 14 * $eta2 - 58 * $tan ** 2 * $eta2);

        $dl = $lam - $lam0;
        $north = $I + $II * $dl ** 2 + $III * $dl ** 4 + $IIIA * $dl ** 6;
        $east = $E0 + $IV * $dl + $V * $dl ** 3 + $VI * $dl ** 5;

        return [$east, $north];
    }

    /**
     * Name of the 10 km Terrain 50 tile containing a grid position, e.g. "NN17"
     * for Ben Nevis. Returns null outside the grid.
     */
    public static function tileName(float $easting, float $northing): ?string
    {
        if ($easting < 0 || $northing < 0 || $easting >= self::MAX_EASTING || $northing >= self::MAX_NORTHING) {
            return null;
        }
        $e = (int) floor($easting);
        $n = (int) floor($northing);
        $e100 = intdiv($e, 100000);
        $n100 = intdiv($n, 100000);

        // 100 km square letters (the letter I is not used)
        $l1 = (19 - $n100) - (19 - $n100) % 5 + intdiv($e100 + 10, 5);
        $l2 = ((19 - $n100) * 5) % 25 + $e100 % 5;
        if ($l1 > 7) {
            $l1++;
        }
        if ($l2 > 7) {
            $l2++;
        }

        return chr(65 + $l1) . chr(65 + $l2)
            . intdiv($e % 100000, 10000)
            . intdiv($n % 100000, 10000);
    }
}
