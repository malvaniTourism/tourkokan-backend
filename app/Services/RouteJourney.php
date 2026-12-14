<?php

namespace App\Services;

use App\Models\RouteStops;
use App\Models\Site;
use Illuminate\Support\Collection;

/**
 * The part of a bus route the traveller actually rides.
 *
 * The bus search returns whole routes, and the route list showed each one from
 * its own origin to its terminus, with the origin's departure time — so someone
 * boarding mid-route at Kankavli for Malvan saw "Kolhapur → Vengurla, 06:00",
 * not when the bus is at Kankavli or when it reaches Malvan. This works out,
 * for each route found, the stop they board at, the stop they get off at, the
 * times there, and the distance, time and number of stops between.
 */
final class RouteJourney
{
    /**
     * Sets `journey` on each route:
     *
     *   from / to   the stop boarded at and the stop alighted at: site_id, name, mr_name,
     *               time (departure / arrival there; null when the timetable has none)
     *   minutes     time on the bus, null unless both times are known
     *   distance    km between the two stops, from the route's cumulative distances
     *   stops       how many stops along, the last one included
     *
     * The boarding stop is the route's first stop among `$sourceIds` (a locality can have
     * several: "Are", "Are School") — the same stop the search orders by — and the alighting
     * stop the first of `$destIds` after it. A route the two do not fit gets `journey` null.
     *
     * @param  iterable<\App\Models\Route>  $routes
     * @param  array<int>  $sourceIds
     * @param  array<int>  $destIds
     */
    public function attach(iterable $routes, array $sourceIds, array $destIds): void
    {
        $routes = collect($routes);
        if ($routes->isEmpty() || !$sourceIds || !$destIds) {
            return;
        }

        $stops = RouteStops::query()
            ->whereIn('route_id', $routes->pluck('id'))
            ->whereIn('site_id', array_merge($sourceIds, $destIds))
            ->orderBy('route_id')
            ->orderBy('serial_no')
            ->get(['route_id', 'site_id', 'serial_no', 'arr_time', 'dept_time', 'distance'])
            ->groupBy('route_id');

        $sites = Site::whereIn('id', $stops->flatten()->pluck('site_id')->unique())
            ->get(['id', 'name', 'mr_name'])
            ->keyBy('id');

        foreach ($routes as $route) {
            $route->setAttribute('journey', $this->journey($stops->get($route->id, collect()), $sourceIds, $destIds, $sites));
        }
    }

    private function journey(Collection $stops, array $sourceIds, array $destIds, Collection $sites): ?array
    {
        $board = $stops->first(fn ($s) => in_array((int) $s->site_id, $sourceIds, true));
        if (!$board) {
            return null;
        }

        $alight = $stops->first(fn ($s) => $s->serial_no > $board->serial_no && in_array((int) $s->site_id, $destIds, true));
        if (!$alight) {
            return null;
        }

        // Departure where they get on, arrival where they get off — each falls back to the
        // other time recorded at that stop, since many stops have only one.
        $departs = self::time($board->dept_time) ?? self::time($board->arr_time);
        $arrives = self::time($alight->arr_time) ?? self::time($alight->dept_time);

        return [
            'from'     => $this->stop($board, $departs, $sites),
            'to'       => $this->stop($alight, $arrives, $sites),
            'minutes'  => self::minutesBetween($departs, $arrives),
            'distance' => is_numeric($board->distance) && is_numeric($alight->distance)
                ? round(max(0, (float) $alight->distance - (float) $board->distance), 1)
                : null,
            'stops'    => (int) $alight->serial_no - (int) $board->serial_no,
        ];
    }

    private function stop(RouteStops $stop, ?string $time, Collection $sites): array
    {
        $site = $sites->get($stop->site_id);

        return [
            'site_id' => (int) $stop->site_id,
            'name'    => $site?->name,
            'mr_name' => $site?->mr_name,
            'time'    => $time,
        ];
    }

    /** A timetable time, or null for none — 00:00:00 is how a missing time was imported. */
    private static function time(?string $value): ?string
    {
        return $value && $value !== '00:00:00' ? $value : null;
    }

    /** Minutes from one time to the next; a bus past midnight arrives the next day. */
    private static function minutesBetween(?string $from, ?string $to): ?int
    {
        if (!$from || !$to) {
            return null;
        }

        [$fh, $fm] = array_map('intval', explode(':', $from));
        [$th, $tm] = array_map('intval', explode(':', $to));
        $minutes = ($th * 60 + $tm) - ($fh * 60 + $fm);

        return $minutes < 0 ? $minutes + 24 * 60 : $minutes;
    }
}
