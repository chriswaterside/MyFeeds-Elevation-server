<?php

declare(strict_types=1);

namespace Ra\Elevation;

/**
 * Tiered elevation lookup.
 *
 * Sources are tried in the order given (best first). The first one that has a
 * value for the point wins, and its short name is returned as the "source" so
 * callers can see which dataset a height came from. Typical order:
 * Terrain 50 (Great Britain) -> SRTM (everywhere else, and gaps in GB such as
 * the sea).
 */
final class ElevationService
{
    /** @param list<ElevationSource> $sources */
    public function __construct(private readonly array $sources, private readonly bool $interpolate = true)
    {
    }

    /**
     * @return array{elevation: float|null, source: string|null}
     */
    public function lookup(float $lat, float $lon, ?bool $interpolate = null): array
    {
        $interpolate ??= $this->interpolate;
        foreach ($this->sources as $source) {
            $value = $source->getElevation($lat, $lon, $interpolate);
            if ($value !== null) {
                return ['elevation' => $value, 'source' => $source->name()];
            }
        }
        return ['elevation' => null, 'source' => null];
    }
}
