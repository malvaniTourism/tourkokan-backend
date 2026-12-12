<?php

namespace App\Services\Trip;

use App\Models\SavedTrip;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * One day of a plan as a road route, for the trip map.
 *
 * The legs in a plan are straight-line kilometres — honest enough to order a
 * day, but a map that drew them would send a line across the creek at
 * Tarkarli. This asks Google's Routes API for the driving route through the
 * day's stops, in the plan's order, and keeps the answer.
 *
 * ASKED ONCE
 *
 * A day's route is stored on the plan (`days[i].road`) with a key made from
 * its stops' coordinates. Opening the map again reads it back; an edit that
 * changes the day rebuilds the day without it (ItineraryAssembler::rehydrate
 * does not carry it), so the next look asks again. The same answer is also
 * cached by that key for a month, so two trips through the same places — the
 * sample trip, a regenerated one — cost one request between them.
 *
 * WITHOUT A KEY, OR WHEN GOOGLE FAILS
 *
 * Returns null and the app draws straight lines between the stops. Nothing on
 * the map depends on this succeeding; it only makes the line follow the road.
 *
 * WHAT IT COSTS
 *
 * At most 12 stops a day (TripEditor::MAX_STOPS_PER_DAY) means at most ten
 * intermediate points, traffic-unaware, and only distance, duration and the
 * overview polyline asked for — the cheapest Compute Routes tier. A monthly
 * cap (`services.google_routes.monthly_cap`) stops asking past that count.
 */
class DayRoute
{
    private const ENDPOINT = 'https://routes.googleapis.com/directions/v2:computeRoutes';

    /** Origin, destination and ten in between: the cheapest tier's ceiling. */
    public const MAX_POINTS = 12;

    private const CACHE_DAYS = 30;

    /** Further than this from a stop, the traveller is not on the trip yet. */
    public const NAV_MAX_KM = 150;

    /**
     * The road route for one day of a saved plan, or null when there is none
     * to give (fewer than two places on the map, no key, Google failed).
     *
     * @return array<string,mixed>|null
     */
    public function forDay(SavedTrip $trip, int $dayNumber): ?array
    {
        $itinerary = (array) $trip->itinerary;
        $index     = $this->dayIndex($itinerary, $dayNumber);

        if ($index === null) {
            return null;
        }

        $points = $this->points((array) ($itinerary['days'][$index]['stops'] ?? []));

        if (count($points) < 2) {
            return null;
        }

        $key    = $this->keyFor($points);
        $stored = $itinerary['days'][$index]['road'] ?? null;

        if (is_array($stored) && ($stored['key'] ?? null) === $key) {
            return $stored;
        }

        $road = Cache::get("trip-road:{$key}") ?? $this->ask($points, $key);

        if ($road === null) {
            return null;
        }

        Cache::put("trip-road:{$key}", $road, now()->addDays(self::CACHE_DAYS));

        $itinerary['days'][$index]['road'] = $road;
        $trip->itinerary = $itinerary;
        // Drawing a map is not a change to the trip; My Trips sorts by
        // updated_at, and opening a map should not move a trip to the top.
        $trip->timestamps = false;
        $trip->save();
        $trip->timestamps = true;

        return $road;
    }

    /**
     * The road from where the traveller is now to one place in their plan,
     * for in-app navigation. Null when there is nothing to draw along the
     * roads: no key, Google failed, the place is not in this trip or has no
     * position, or the traveller is further than NAV_MAX_KM from it (they
     * are not on this trip's roads yet, and Google would be asked for a
     * route across the state).
     *
     * The position is rounded to about 100 m before it is asked about, so a
     * traveller standing still — or the app asking again — is answered from
     * the cache instead of a new request.
     *
     * @return array<string,mixed>|null
     */
    public function toPlace(SavedTrip $trip, float $lat, float $lng, int $siteId): ?array
    {
        $target = null;
        foreach ((array) ($trip->itinerary['days'] ?? []) as $day) {
            foreach ($this->points((array) ($day['stops'] ?? [])) as $point) {
                if ($point['site_id'] === $siteId) {
                    $target = $point;
                    break 2;
                }
            }
        }

        if ($target === null || $this->km($lat, $lng, $target['lat'], $target['lng']) > self::NAV_MAX_KM) {
            return null;
        }

        $points = [
            ['site_id' => 0, 'lat' => round($lat, 3), 'lng' => round($lng, 3)],
            $target,
        ];
        $key = 'nav:' . $this->keyFor($points);

        $road = Cache::get("trip-road:{$key}") ?? $this->ask($points, $key);

        if ($road !== null) {
            Cache::put("trip-road:{$key}", $road, now()->addDay());
        }

        return $road;
    }

    /**
     * The day's places that have a position, in order, as the route visits
     * them. A place with no coordinates is left out rather than guessed at;
     * two consecutive stops at the same spot (a stay at the place you ended
     * at) count once.
     *
     * @param  array<int,array<string,mixed>>  $stops
     * @return array<int,array{site_id:int,lat:float,lng:float}>
     */
    public function points(array $stops): array
    {
        $points = [];

        foreach ($stops as $stop) {
            $lat = $stop['site']['latitude'] ?? null;
            $lng = $stop['site']['longitude'] ?? null;

            if (!is_numeric($lat) || !is_numeric($lng) || ((float) $lat == 0.0 && (float) $lng == 0.0)) {
                continue;
            }

            $point = [
                'site_id' => (int) ($stop['site']['id'] ?? 0),
                'lat'     => round((float) $lat, 6),
                'lng'     => round((float) $lng, 6),
            ];

            $last = end($points);
            if ($last && $last['lat'] === $point['lat'] && $last['lng'] === $point['lng']) {
                continue;
            }

            $points[] = $point;
        }

        return array_slice($points, 0, self::MAX_POINTS);
    }

    /** Same places in the same order, same key — whichever trip they are on. */
    public function keyFor(array $points): string
    {
        return sha1(implode('|', array_map(fn ($p) => $p['lat'] . ',' . $p['lng'], $points)));
    }

    /**
     * @param  array<int,array{site_id:int,lat:float,lng:float}>  $points
     * @return array<string,mixed>|null
     */
    private function ask(array $points, string $key): ?array
    {
        $apiKey = config('services.google_routes.key');

        if (!$apiKey || !$this->withinCap()) {
            return null;
        }

        $at = fn (array $p) => ['location' => ['latLng' => ['latitude' => $p['lat'], 'longitude' => $p['lng']]]];

        try {
            $res = Http::timeout(10)
                ->withHeaders([
                    'X-Goog-Api-Key'   => $apiKey,
                    'X-Goog-FieldMask' => 'routes.distanceMeters,routes.duration,'
                        . 'routes.polyline.encodedPolyline,routes.legs.distanceMeters,routes.legs.duration',
                ])
                ->post(self::ENDPOINT, [
                    'origin'                   => $at($points[0]),
                    'destination'              => $at($points[count($points) - 1]),
                    'intermediates'            => array_map($at, array_slice($points, 1, -1)),
                    'travelMode'               => 'DRIVE',
                    'routingPreference'        => 'TRAFFIC_UNAWARE',
                    'polylineQuality'          => 'OVERVIEW',
                    'computeAlternativeRoutes' => false,
                    'units'                    => 'METRIC',
                ]);
        } catch (\Throwable $e) {
            Log::warning('Trip road route: request failed', ['error' => $e->getMessage()]);

            return null;
        }

        $route = $res->successful() ? ($res->json('routes.0') ?? null) : null;

        if (!is_array($route) || empty($route['polyline']['encodedPolyline'])) {
            Log::warning('Trip road route: no route', [
                'status' => $res->status(),
                'body'   => mb_substr($res->body(), 0, 300),
            ]);

            return null;
        }

        $legs = [];
        foreach ((array) ($route['legs'] ?? []) as $i => $leg) {
            if (!isset($points[$i + 1])) {
                break;
            }
            $legs[] = [
                'from_site_id' => $points[$i]['site_id'],
                'to_site_id'   => $points[$i + 1]['site_id'],
                'distance_km'  => round(((int) ($leg['distanceMeters'] ?? 0)) / 1000, 1),
                'minutes'      => $this->minutes($leg['duration'] ?? null),
            ];
        }

        return [
            'key'         => $key,
            'source'      => 'google',
            'polyline'    => (string) $route['polyline']['encodedPolyline'],
            'distance_km' => round(((int) ($route['distanceMeters'] ?? 0)) / 1000, 1),
            'minutes'     => $this->minutes($route['duration'] ?? null),
            'legs'        => $legs,
        ];
    }

    /** Counts this request against the month, and says whether it may go. */
    private function withinCap(): bool
    {
        $cap     = (int) config('services.google_routes.monthly_cap', 0);
        $counter = 'trip-road-count:' . now()->format('Y-m');

        Cache::add($counter, 0, now()->addDays(40));

        if ((int) Cache::get($counter, 0) >= $cap) {
            Log::warning('Trip road route: monthly cap reached', ['cap' => $cap]);

            return false;
        }

        Cache::increment($counter);

        return true;
    }

    private function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a    = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 6371 * 2 * asin(min(1, sqrt($a)));
    }

    /** Google sends durations as "1234s". */
    private function minutes(?string $duration): int
    {
        return (int) ceil(((int) rtrim((string) $duration, 's')) / 60);
    }

    private function dayIndex(array $itinerary, int $dayNumber): ?int
    {
        foreach ((array) ($itinerary['days'] ?? []) as $i => $day) {
            if ((int) ($day['day'] ?? 0) === $dayNumber) {
                return $i;
            }
        }

        return null;
    }
}
