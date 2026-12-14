<?php

namespace App\Services\Geo;

use RuntimeException;

/**
 * Named areas (Sindhudurg's talukas and the district itself) as polygons,
 * and the questions the location audit asks of them: which area a point is
 * in, how far it is from an area's edge, and whether it lies west of the
 * coast.
 *
 * The boundaries are OpenStreetMap's, in database/data/geo. They follow the
 * coastline, so a point inside no taluka is in the sea or outside the
 * district; island forts (Sindhudurg, Padmagad) are inside Malvan.
 *
 * Plain planar maths on degrees, with distances worked out in kilometres
 * along the way. At Sindhudurg's latitude and over a few kilometres that is
 * well within what a map pin needs.
 */
class BoundaryMap
{
    /** @var array<string, array<int, array<int, array<int, array{0: float, 1: float}>>>> name => polygons => rings => [lng, lat] */
    private array $areas = [];

    public function __construct(array $featureCollection)
    {
        foreach ($featureCollection['features'] ?? [] as $feature) {
            $name     = $feature['properties']['name'] ?? null;
            $geometry = $feature['geometry'] ?? null;

            if (! $name || ! $geometry) {
                continue;
            }

            $this->areas[$name] = match ($geometry['type']) {
                'Polygon'      => [$geometry['coordinates']],
                'MultiPolygon' => $geometry['coordinates'],
                default        => [],
            };
        }
    }

    public static function fromFile(string $path): self
    {
        $json = json_decode((string) @file_get_contents($path), true);

        if (! is_array($json)) {
            throw new RuntimeException("Cannot read boundaries from {$path}");
        }

        return new self($json);
    }

    /** @return string[] */
    public function names(): array
    {
        return array_keys($this->areas);
    }

    public function contains(string $area, float $lat, float $lng): bool
    {
        foreach ($this->areas[$area] ?? [] as $polygon) {
            if ($this->inPolygon($polygon, $lat, $lng)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first of `$candidates` that holds the point, or null.
     *
     * @param string[] $candidates
     */
    public function areaAt(float $lat, float $lng, array $candidates): ?string
    {
        foreach ($candidates as $name) {
            if ($this->contains($name, $lat, $lng)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The rectangle around an area, widened by `$margin` degrees on every
     * side, for asking a search to look only there.
     *
     * @return array{south: float, west: float, north: float, east: float}|null
     */
    public function box(string $area, float $margin = 0.0): ?array
    {
        $lats = [];
        $lngs = [];

        foreach ($this->areas[$area] ?? [] as $polygon) {
            foreach ($polygon[0] ?? [] as [$lng, $lat]) {
                $lats[] = $lat;
                $lngs[] = $lng;
            }
        }

        if ($lats === []) {
            return null;
        }

        return [
            'south' => min($lats) - $margin,
            'west'  => min($lngs) - $margin,
            'north' => max($lats) + $margin,
            'east'  => max($lngs) + $margin,
        ];
    }

    /** Kilometres from the point to the nearest edge of an area. */
    public function kmToEdge(string $area, float $lat, float $lng): ?float
    {
        if (! isset($this->areas[$area])) {
            return null;
        }

        $best = INF;

        foreach ($this->areas[$area] as $polygon) {
            foreach ($polygon as $ring) {
                $count = count($ring);
                for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
                    $best = min($best, $this->kmToSegment($lat, $lng, $ring[$j], $ring[$i]));
                }
            }
        }

        return is_finite($best) ? $best : null;
    }

    /**
     * Whether the point is west of an area at its own latitude: further west
     * than any of the area's edges along that line. For a coastal district
     * that means out to sea; a point to the north, east or south is not.
     */
    public function westOf(string $area, float $lat, float $lng): bool
    {
        $westmost = null;

        foreach ($this->areas[$area] ?? [] as $polygon) {
            foreach ($polygon as $ring) {
                $count = count($ring);
                for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
                    [$xi, $yi] = $ring[$i];
                    [$xj, $yj] = $ring[$j];
                    if (($yi > $lat) !== ($yj > $lat)) {
                        $x        = ($xj - $xi) * ($lat - $yi) / ($yj - $yi) + $xi;
                        $westmost = $westmost === null ? $x : min($westmost, $x);
                    }
                }
            }
        }

        return $westmost !== null && $lng < $westmost;
    }

    /** Great-circle kilometres between two points. */
    public static function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r    = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a    = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($a)));
    }

    /** @param array<int, array<int, array{0: float, 1: float}>> $polygon outer ring, then holes */
    private function inPolygon(array $polygon, float $lat, float $lng): bool
    {
        if (! $this->inRing($polygon[0] ?? [], $lat, $lng)) {
            return false;
        }

        foreach (array_slice($polygon, 1) as $hole) {
            if ($this->inRing($hole, $lat, $lng)) {
                return false;
            }
        }

        return true;
    }

    private function inRing(array $ring, float $lat, float $lng): bool
    {
        $inside = false;
        $count  = count($ring);

        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            [$xi, $yi] = $ring[$i];
            [$xj, $yj] = $ring[$j];
            if (($yi > $lat) !== ($yj > $lat)
                && $lng < ($xj - $xi) * ($lat - $yi) / ($yj - $yi) + $xi) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    /** Kilometres from a point to a segment, on a local flat projection. */
    private function kmToSegment(float $lat, float $lng, array $a, array $b): float
    {
        $kx = 111.32 * cos(deg2rad($lat));
        $ky = 110.57;

        $ax = ($a[0] - $lng) * $kx;
        $ay = ($a[1] - $lat) * $ky;
        $bx = ($b[0] - $lng) * $kx;
        $by = ($b[1] - $lat) * $ky;

        $dx  = $bx - $ax;
        $dy  = $by - $ay;
        $len = $dx * $dx + $dy * $dy;
        $t   = $len > 0 ? max(0.0, min(1.0, -($ax * $dx + $ay * $dy) / $len)) : 0.0;

        return sqrt(($ax + $t * $dx) ** 2 + ($ay + $t * $dy) ** 2);
    }
}
