<?php

declare(strict_types=1);

namespace Ra\Elevation;

/**
 * A single source of elevation data (one dataset).
 *
 * Sources are tried in order by ElevationService, so adding another dataset
 * later (for example Copernicus GLO-30 or EA LiDAR) means writing one more
 * class that implements this interface and adding it to the list in config.
 */
interface ElevationSource
{
    /**
     * Short code returned to clients in the "source" field, e.g. "OST50", "SRTM".
     */
    public function name(): string;

    /**
     * Elevation in metres for a WGS84 latitude/longitude, or null when this
     * source has no usable value there (outside coverage, tile not installed,
     * or a void / no-data cell). Null means "try the next source".
     */
    public function getElevation(float $lat, float $lon, bool $interpolate): ?float;
}
