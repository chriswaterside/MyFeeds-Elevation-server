<?php

declare(strict_types=1);

/**
 * Settings for the elevation feed. Edit this file, or set the environment
 * variable ELEVATION_DATA_DIR, rather than changing the code.
 *
 * IMPORTANT: keep the data folder OUTSIDE the web root (above public_html).
 * The old feed kept ../srtmelevationdata inside public_html, so anyone could
 * download the tiles directly.
 */

// Folder containing the "srtm" and "terrain50" sub-folders.
$dataDir = getenv('ELEVATION_DATA_DIR') ?: dirname(__DIR__, 2) . '/elevationdata';

return [
    // Where the converted Terrain 50 tiles (*.t50) and SRTM GeoTIFFs (srtm_XX_YY.tif) live.
    'terrain50_dir' => $dataDir . '/terrain50',
    'srtm_dir'      => $dataDir . '/srtm',

    // Order matters: first source with a value wins. Remove 'terrain50' to run SRTM-only.
    'sources'       => ['terrain50', 'srtm'],

    // Bilinear interpolation between cells (smoother, more accurate) or nearest cell.
    // Clients can override per request with &interpolate=0 or &interpolate=1.
    'interpolate'   => true,

    // Largest number of points accepted in one request.
    'max_points'    => 2000,

    // Value of the Access-Control-Allow-Origin header, or null to send none.
    'cors_origin'   => '*',
];
