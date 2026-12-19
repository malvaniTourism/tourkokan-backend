<?php

namespace App\Services\Trip;

use App\Models\Site;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which town a trip starts in, and the order the rest follow.
 *
 * The model used to decide this from one soft line ("nearest the arrival
 * first") about a station that had no position to measure from, so a
 * traveller arriving at Kankavli could be sent to Devgad for day 1. The order
 * is now worked out here, told to the model as a rule, and the finished days
 * are put back into it by the assembler whatever the model returned.
 */
class TownOrder
{
    /**
     * Where an arrival point is, as [lat, lng], or null when nothing says.
     *
     * Stations and depots carry no position of their own, so in turn: its own
     * pin if it has one; a town whose name it carries ("Kankavli Railway
     * Station"); otherwise the placed stop nearest it along the buses that
     * call there ("Railway Station" sits beside Malgaon on every route).
     *
     * @return array{0: float, 1: float}|null
     */
    public function positionOf(Site $point): ?array
    {
        if ($point->latitude !== null && $point->longitude !== null) {
            return [(float) $point->latitude, (float) $point->longitude];
        }

        return $this->byName($point) ?? $this->byRoute($point);
    }

    /**
     * The towns in the order that covers the least ground from the start.
     *
     * Nearest-first was tried and zigzags: from Kankavli it went south to
     * Vengurla and then all the way back north to Devgad. A trip has at most
     * a handful of towns, so every order is tried and the shortest path from
     * the start through all of them wins. Ties keep the order given.
     *
     * Towns with no position keep their place at the end, in the order given.
     *
     * @param  array{0: float, 1: float}  $start
     * @param  Collection<int,Site>       $towns
     * @return Collection<int,Site>
     */
    public function order(array $start, Collection $towns): Collection
    {
        $placed = $towns
            ->filter(fn ($t) => $t->latitude !== null && $t->longitude !== null)
            ->values()
            ->all();
        $unplaced = $towns
            ->filter(fn ($t) => $t->latitude === null || $t->longitude === null)
            ->values();

        $points = array_map(fn ($t) => [(float) $t->latitude, (float) $t->longitude], $placed);

        $best      = ['km' => INF, 'path' => array_keys($placed)];
        $this->search($start, $points, [], 0.0, $best);

        return collect($best['path'])->map(fn ($i) => $placed[$i])->concat($unplaced)->values();
    }

    /**
     * Every order, depth first, dropping any branch already longer than the
     * best found. Eight towns is 40,320 orders at worst; the pruning makes it
     * far fewer.
     *
     * @param  array{0: float, 1: float}            $from
     * @param  array<int,array{0: float, 1: float}> $points
     * @param  array<int,int>                        $path
     * @param  array{km: float, path: array<int,int>} $best
     */
    private function search(array $from, array $points, array $path, float $km, array &$best): void
    {
        if (count($path) === count($points)) {
            if ($km < $best['km'] - 0.001) {
                $best = ['km' => $km, 'path' => $path];
            }

            return;
        }

        foreach ($points as $i => $point) {
            if (in_array($i, $path, true)) {
                continue;
            }

            $next = $km + self::km($from[0], $from[1], $point[0], $point[1]);

            if ($next < $best['km']) {
                $this->search($point, $points, [...$path, $i], $next, $best);
            }
        }
    }

    /** Straight-line distance in km. */
    public static function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r    = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a    = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /** A placed city named in the point's own name; the longest name wins. */
    private function byName(Site $point): ?array
    {
        $name = mb_strtolower((string) $point->getRawOriginal('name'));

        // Cities only: a station is named after its town, and matching every
        // village would let a short name hide inside a longer word.
        $town = Site::query()
            ->approved()
            ->whereHas('categories', fn ($q) => $q->where('code', 'city'))
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->get(['id', 'name', 'latitude', 'longitude'])
            ->filter(function ($t) use ($name) {
                $townName = mb_strtolower(trim((string) $t->getRawOriginal('name')));

                return mb_strlen($townName) >= 4 && str_contains($name, $townName);
            })
            ->sortByDesc(fn ($t) => mb_strlen((string) $t->getRawOriginal('name')))
            ->first();

        return $town ? [(float) $town->latitude, (float) $town->longitude] : null;
    }

    /**
     * The placed stops fewest stops away along its routes, averaged.
     *
     * Capped at a few routes: a depot is on hundreds, and the first few
     * already agree on where it is.
     */
    private function byRoute(Site $point): ?array
    {
        $calls = DB::table('route_stops')
            ->where('site_id', $point->id)
            ->limit(10)
            ->get(['route_id', 'serial_no']);

        if ($calls->isEmpty()) {
            return null;
        }

        $stops = DB::table('route_stops')
            ->join('sites', 'sites.id', '=', 'route_stops.site_id')
            ->whereIn('route_stops.route_id', $calls->pluck('route_id'))
            ->where('route_stops.site_id', '!=', $point->id)
            ->whereNotNull('sites.latitude')
            ->whereNotNull('sites.longitude')
            ->get(['route_stops.route_id', 'route_stops.serial_no', 'sites.latitude', 'sites.longitude'])
            ->groupBy('route_id');

        $bestGap = PHP_INT_MAX;
        $nearest = [];

        foreach ($calls as $call) {
            foreach ($stops->get($call->route_id, collect()) as $stop) {
                $gap = abs((int) $stop->serial_no - (int) $call->serial_no);

                if ($gap < $bestGap) {
                    $bestGap = $gap;
                    $nearest = [];
                }

                if ($gap === $bestGap) {
                    $nearest[] = [(float) $stop->latitude, (float) $stop->longitude];
                }
            }
        }

        // Further than a few stops away says little about where it is.
        if ($nearest === [] || $bestGap > 3) {
            return null;
        }

        return [
            array_sum(array_column($nearest, 0)) / count($nearest),
            array_sum(array_column($nearest, 1)) / count($nearest),
        ];
    }
}
