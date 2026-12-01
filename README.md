# Elevation feed v3 (elevation03)

A full guide (how it works, install, data preparation, using the feed, testing and troubleshooting) is in `docs/Elevation_Feed_Guide.docx`. This README is the short version.

Rework of the old `elevation02` feed. Same idea (send a list of locations, get heights back) with:

1. **OS Terrain 50** (50 m, Great Britain) used first where available.
2. **SRTM** (3 arc-second, ~90 m) as the fallback everywhere else: rest of the UK/Ireland, Europe, the Canary Islands.
3. Every point comes back with a **`source`** (`OST50`, `SRTM` or `null`).

Plus fixes to the old reader's accuracy bugs and the request handling (see "What changed").

## API

    index.php?data=[[lat,lon],[lat,lon],...]

GET or POST (POST for long lists; a raw JSON body also works). Optional: `&interpolate=0|1`, `&format=objects`.

Default response (compatible with the old feed; one entry per input point):

    [[55.89, -1.58, 123.4, "OST50"], [48.85, 2.35, 38.0, "SRTM"], [0, -30, -1, null]]

`-1` = no data, `-2` = invalid point. The old feed returned 3 values per point; the 4th (source) is new.

`&format=objects` returns `{"results":[{"lat":..,"lon":..,"elevation":123.4,"source":"OST50"}]}`
with `elevation: null` for no data (no magic numbers). Errors are HTTP 400 (bad request) or 413 (too many points, limit in `config.php`).

## Install

1. Upload this folder (e.g. as `public_html/elevation03`).
2. Put the data **outside the web root** and set the location in `config.php`
   (default: `<one level above public_html>/elevationdata/` with sub-folders `terrain50/` and `srtm/`).
   Or set the `ELEVATION_DATA_DIR` environment variable.
3. `srtm/` : your existing `srtm_XX_YY.tif` files, unchanged.
4. `terrain50/` : converted tiles, see below.
5. Check it works: `index.php?data=[[53.0685,-4.0763]]&format=objects` (Snowdon summit area) should return `source: "OST50"`.

## Preparing Terrain 50 (one-off, on your own computer)

1. Download **OS Terrain 50** from the OS Data Hub (OpenData, free): the "ASCII Grid and GML (Grid)" format for all of Great Britain.
2. Unzip it, then run:

        php tools/convert_terrain50.php <unzipped-folder> <output-folder>

   This reads every `.asc` tile (also looks inside nested `.zip` files) and writes one small binary `NNxx.t50` per 10 km tile (about 80 KB each).
3. Upload the output folder to `elevationdata/terrain50/`.

Tiles you leave out simply fall through to SRTM, so you can start with just the areas you need.

## Run the tests

    php tests/run_tests.php

Uses synthetic data (no downloads needed). 52+ checks covering coordinate conversion, tile reading, tile-edge continuity, no-data handling, big/little-endian SRTM files, tier fallback and the HTTP endpoint.

## Checking the data: compare tool and diagnostics

    php tools/compare.php points.csv [--old-url=https://yoursite/elevation02/index.php] [--out=results.csv]

Reads a CSV (`name,lat,lon,ref_m,old_m`; start from `tools/points_template.csv`; the Database of British and Irish Hills CSV with its `Latitude`, `Longitude`, `Metres` columns also works as it is; use `--sample=N` to test a random subset) and prints, for each point, the old feed's value, new SRTM (nearest and interpolated), Terrain 50 (nearest and interpolated) and what the new feed returns with its source. With `ref_m` supplied (known summit, trig pillar or other trusted heights) it reports each column's bias, mean absolute error, RMSE and worst error; it also reports how far NEW differs from OLD. `--old-url` fetches the old values live from the old feed, so you don't need to type them in.

    php tools/diagnose.php <lat> <lon>

Explains a single failed lookup: grid position, the tile file expected, whether it exists, and what each source returns.

## What changed from elevation02

| Old | New |
|---|---|
| Position scaled by (rows-1)/(cols-1): up to ~one pixel (~90 m) wrong at the far edge of each tile | Pixel-centre maths using the GeoTIFF's own georeferencing |
| Bilinear interpolation read off the end of tiles | Reads neighbouring tiles; falls back to nearest cell next to a void |
| Void test never matched (`0x8000` vs signed -32768) | Correct void detection |
| Dynamic properties (deprecated in PHP 8.2) | Typed classes; works on PHP 8.1+ (uses `readonly`, `match`, `array_is_list`) |
| Header re-read and strip table re-read per point | Parsed once per tile and cached |
| `htmlspecialchars` on JSON input; autoloader `echo`ed into the response | Raw JSON, validated; clean JSON errors |
| No limit on number of points | Limit (default 2000) |
| Data folder inside `public_html` | Data folder outside the web root |

Bilinear interpolation is now the default; use `&interpolate=0` for nearest-cell results like the old feed.

## Known limitations / things to verify

- **Not tested against real data.** The build environment could not download Terrain 50 or SRTM. Tests use synthetic tiles. Before going live, compare a few well-known heights (e.g. trig pillars, summits) against the old feed.
- **Terrain 50 cell convention.** The reader treats each ASCII-grid value as the height at the *centre* of its 50 m cell (standard `xllcorner` meaning). If OS documents the values as heights at the cell's corner/post instead, results shift by up to half a cell (25 m). Check with a few known points; the change is two lines in `Terrain50Reader`.
- **WGS84 to OS grid** uses a Helmert shift. Checked against the OS grid coordinates in the DoBIH hills file at 19,439 points in Great Britain: median horizontal difference 1.7 m, 99% within 4 m. The official OSTN15 would be more exact but is not needed for a 50 m grid.
- **Coastline.** Terrain 50 sea cells are expected to be no-data; points there fall through to SRTM, which may return a void (-1) at sea.
- **SRTM tiles:** uncompressed striped 16-bit GeoTIFFs only (as distributed by CGIAR). Compressed or tiled files give a clear error in the server log and `-2`/no data for the point.
- Northern Ireland is not covered by Terrain 50 (SRTM is used).
- **Licence/attribution:** OS data: "Contains OS data (c) Crown copyright and database right [year]". SRTM: see CGIAR-CSI terms.

## Extending

Add another dataset (e.g. Copernicus GLO-30, EA LiDAR) by writing a class implementing `Ra\Elevation\ElevationSource` and adding it to the list in `index.php` / `config.php`. Sources are tried in order; the first with a value wins.
