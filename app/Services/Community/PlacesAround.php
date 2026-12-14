<?php

namespace App\Services\Community;

use App\Models\Site;
use Closure;
use Illuminate\Support\Collection;

/**
 * Sites within some metres of a point, nearest first.
 *
 * The radii here are tens of metres, so the database narrows by a bounding
 * box on the plain latitude/longitude columns and the exact distance is
 * worked out in PHP on the handful of rows left — no SQL trigonometry, and
 * the same answer on every engine.
 *
 * Returns pairs rather than setting a `distance_m` attribute on each Site: a
 * caller that later saves one of these rows would otherwise try to write
 * `distance_m` as a column.
 */
class PlacesAround
{
    private const EARTH_M = 6371000;

    /**
     * @param  Closure|null  $scope  narrows the query (status, kind…)
     * @return Collection<int,array{site:Site,distance_m:float}>
     */
    public function find(float $lat, float $lng, float $radiusM, ?Closure $scope = null, array $with = []): Collection
    {
        $dLat = rad2deg($radiusM / self::EARTH_M);
        $dLng = rad2deg($radiusM / (self::EARTH_M * max(cos(deg2rad($lat)), 0.01)));

        return Site::query()
            ->with($with)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->whereBetween('latitude', [$lat - $dLat, $lat + $dLat])
            ->whereBetween('longitude', [$lng - $dLng, $lng + $dLng])
            ->when($scope, $scope)
            ->get()
            ->map(fn (Site $site) => [
                'site'       => $site,
                'distance_m' => self::metres($lat, $lng, (float) $site->latitude, (float) $site->longitude),
            ])
            ->filter(fn (array $row) => $row['distance_m'] <= $radiusM)
            ->sortBy('distance_m')
            ->values();
    }

    /** Haversine, in metres. */
    public static function metres(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
            * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return self::EARTH_M * 2 * asin(min(1, sqrt($a)));
    }
}
