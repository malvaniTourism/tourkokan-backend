<?php

namespace App\Services\Trip;

use App\Models\SavedTrip;
use App\Models\Site;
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
 * A DAY NO CAR CAN DRIVE ALL OF
 *
 * A fort on an island (Sindhudurg, Suvarnadurg) has no road to it, and Google
 * then has no route for the whole day. The day is asked again leg by leg, and
 * a leg into or out of the island from a little way along it, so the map draws
 * the roads on land and a dashed line over the water (see legByLeg). At most
 * MAX_ASKS_PER_DAY requests, once per arrangement of the day.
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
     * How far along a leg (km) to try again from when Google cannot reach
     * one end of it — an island fort is about a kilometre off the jetty.
     */
    private const REACH_KM = [0.6, 1.2, 2.0];

    /** Requests one day may spend, whole and leg by leg, before it settles. */
    public const MAX_ASKS_PER_DAY = 12;

    /** A day Google could not drive anywhere is not asked again for this long. */
    private const NO_ROAD_DAYS = 7;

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

        $road = Cache::get("trip-road:{$key}") ?? $this->ask($points, $key, true);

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
        $now    = $this->positionsNow($stops);

        foreach ($stops as $stop) {
            $id  = (int) ($stop['site']['id'] ?? 0);
            $lat = $now[$id]['latitude'] ?? $stop['site']['latitude'] ?? null;
            $lng = $now[$id]['longitude'] ?? $stop['site']['longitude'] ?? null;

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

    /**
     * The places' positions now, by site id: a plan keeps the position each
     * place had when planned, and the road is drawn between where the places
     * are (see ItineraryAssembler::position).
     *
     * @return array<int, array{latitude?: string, longitude?: string}>
     */
    private function positionsNow(array $stops): array
    {
        $ids = array_values(array_filter(array_map(fn ($s) => (int) ($s['site']['id'] ?? 0), $stops)));

        if ($ids === []) {
            return [];
        }

        return Site::whereIn('id', $ids)
            ->get(['id', 'latitude', 'longitude'])
            ->mapWithKeys(fn (Site $site) => [$site->id => ItineraryAssembler::position($site)])
            ->all();
    }

    /** Same places in the same order, same key — whichever trip they are on. */
    public function keyFor(array $points): string
    {
        return sha1(implode('|', array_map(fn ($p) => $p['lat'] . ',' . $p['lng'], $points)));
    }

    /**
     * The road through the points, asked of Google once, or null.
     *
     * With `$legByLeg`, a day Google has no road through as a whole is asked
     * again leg by leg (see legByLeg). An answer of "no road anywhere" is
     * remembered for a while, so a day that cannot be driven does not ask
     * again on every look; a failure — no key, the cap, Google down — is not,
     * so the next look tries again.
     *
     * @param  array<int,array{site_id:int,lat:float,lng:float}>  $points
     * @return array<string,mixed>|null
     */
    private function ask(array $points, string $key, bool $legByLeg = false): ?array
    {
        if (Cache::has("trip-road-none:{$key}")) {
            return null;
        }

        $route = $this->route($points);

        if (is_array($route)) {
            return $this->wholeRoad($route, $points, $key);
        }
        if ($route === false) {
            return null;
        }

        $road = $legByLeg ? $this->legByLeg($points, $key) : null;

        if ($road === false) {
            return null;
        }
        if ($road === null) {
            Cache::put("trip-road-none:{$key}", true, now()->addDays(self::NO_ROAD_DAYS));
        }

        return $road;
    }

    /**
     * Google's driving route through the points, in order: the route, null
     * when Google answered that there is none (a fort on an island no car
     * reaches), or false when it was not asked or did not answer (no key,
     * the month's cap, a failure).
     *
     * @param  array<int,array{site_id:int,lat:float,lng:float}>  $points
     * @return array<string,mixed>|false|null
     */
    private function route(array $points): array|false|null
    {
        $apiKey = config('services.google_routes.key');

        if (!$apiKey || !$this->withinCap()) {
            return false;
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

            return false;
        }

        if (!$res->successful()) {
            Log::warning('Trip road route: Google failed', [
                'status' => $res->status(),
                'body'   => mb_substr($res->body(), 0, 300),
            ]);

            return false;
        }

        // Google answers an unreachable place with an empty body, not an error.
        $route = $res->json('routes.0');

        return is_array($route) && !empty($route['polyline']['encodedPolyline']) ? $route : null;
    }

    /**
     * @param  array<string,mixed>  $route
     * @param  array<int,array{site_id:int,lat:float,lng:float}>  $points
     * @return array<string,mixed>
     */
    private function wholeRoad(array $route, array $points, string $key): array
    {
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

    /**
     * The day leg by leg, when Google has no road through all of it — most
     * often a fort on an island, reached by boat from a jetty.
     *
     * Each leg is asked on its own. One that still has no road is asked again
     * from a little way along it (REACH_KM) — first leaving the place it
     * starts at, then arriving at the one it ends at — so the road on the
     * mainland is drawn and only the water is left to a dashed line. A leg
     * with no road at all (inside a fort, from one bastion to the next) is a
     * dashed line from place to place.
     *
     * The answer is in pieces, in order — `{by_road, polyline}` — with
     * `polyline` null at the top, so an app that only knows the whole-day
     * shape keeps its straight lines. A leg driven end to end keeps its road
     * distance; one partly by boat keeps the plan's own straight-line figure.
     *
     * Null when no leg has a road; false when Google stopped answering part
     * way, so the next look asks again instead of keeping half an answer.
     *
     * @param  array<int,array{site_id:int,lat:float,lng:float}>  $points
     * @return array<string,mixed>|false|null
     */
    private function legByLeg(array $points, string $key): array|false|null
    {
        // The whole day was the first request.
        $asks    = self::MAX_ASKS_PER_DAY - 1;
        $pieces  = [];
        $legs    = [];
        $metres  = 0;
        $seconds = 0;

        for ($i = 0; $i + 1 < count($points); $i++) {
            [$from, $to] = [$points[$i], $points[$i + 1]];

            $leg = $this->oneLeg($from, $to, $asks);
            if ($leg === false) {
                return false;
            }

            [$legPieces, $route] = $leg;
            array_push($pieces, ...$legPieces);

            $driven = $route !== null && count($legPieces) === 1;
            $legs[] = [
                'from_site_id' => $from['site_id'],
                'to_site_id'   => $to['site_id'],
                'distance_km'  => $driven ? round(((int) ($route['distanceMeters'] ?? 0)) / 1000, 1) : null,
                'minutes'      => $driven ? $this->minutes($route['duration'] ?? null) : null,
            ];

            if ($route !== null) {
                $metres  += (int) ($route['distanceMeters'] ?? 0);
                $seconds += $this->seconds($route['duration'] ?? null);
            }
        }

        if (!in_array(true, array_column($pieces, 'by_road'), true)) {
            return null;
        }

        return [
            'key'         => $key,
            'source'      => 'google',
            'polyline'    => null,
            'distance_km' => round($metres / 1000, 1),
            'minutes'     => (int) ceil($seconds / 60),
            'legs'        => $legs,
            'pieces'      => $pieces,
        ];
    }

    /**
     * One leg as pieces of line, with the Google route drawn in it (null
     * when it has none), or false when Google stopped answering. `$asks` is
     * what the day has left to spend; once it is gone, legs are straight.
     *
     * @param  array{site_id:int,lat:float,lng:float}  $from
     * @param  array{site_id:int,lat:float,lng:float}  $to
     * @return array{0:array<int,array{by_road:bool,polyline:string}>,1:array<string,mixed>|null}|false
     */
    private function oneLeg(array $from, array $to, int &$asks): array|false
    {
        $straight = [[$this->piece(false, [$from, $to])], null];

        if ($asks <= 0) {
            return $straight;
        }

        $asks--;
        $route = $this->route([$from, $to]);

        if ($route === false) {
            return false;
        }
        if ($route !== null) {
            return [[$this->piece(true, $route)], $route];
        }

        $km = $this->km($from['lat'], $from['lng'], $to['lat'], $to['lng']);

        foreach ([true, false] as $leaving) {
            foreach (self::REACH_KM as $out) {
                // Not so far along that the leg is mostly guessed.
                if ($out > $km * 0.7 || $asks <= 0) {
                    break;
                }

                $near = $leaving
                    ? $this->along($from, $to, $out / $km)
                    : $this->along($to, $from, $out / $km);

                $asks--;
                $route = $this->route($leaving ? [$near, $to] : [$from, $near]);

                if ($route === false) {
                    return false;
                }
                if ($route === null) {
                    continue;
                }

                // The dashed line meets the road where Google's road begins
                // (or ends), not at the point it was asked from.
                $line = Polyline::decode($route['polyline']['encodedPolyline']);
                $road = $this->piece(true, $route);

                return $leaving
                    ? [[$this->piece(false, [$from, $line[0]]), $road], $route]
                    : [[$road, $this->piece(false, [$line[count($line) - 1], $to])], $route];
            }
        }

        return $straight;
    }

    /**
     * A piece of the day's line: a Google route, or a straight dashed line
     * between points.
     *
     * @param  array<string,mixed>|array<int,array{lat:float,lng:float}>  $line
     * @return array{by_road:bool,polyline:string}
     */
    private function piece(bool $byRoad, array $line): array
    {
        return [
            'by_road'  => $byRoad,
            'polyline' => $byRoad ? (string) $line['polyline']['encodedPolyline'] : Polyline::encode($line),
        ];
    }

    /**
     * The point a fraction of the way from one place to another. Straight
     * across, which is near enough over the few kilometres it is used for.
     *
     * @param  array{lat:float,lng:float}  $from
     * @param  array{lat:float,lng:float}  $to
     * @return array{site_id:int,lat:float,lng:float}
     */
    private function along(array $from, array $to, float $fraction): array
    {
        return [
            'site_id' => 0,
            'lat'     => round($from['lat'] + ($to['lat'] - $from['lat']) * $fraction, 6),
            'lng'     => round($from['lng'] + ($to['lng'] - $from['lng']) * $fraction, 6),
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
    private function seconds(?string $duration): int
    {
        return (int) rtrim((string) $duration, 's');
    }

    private function minutes(?string $duration): int
    {
        return (int) ceil($this->seconds($duration) / 60);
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
