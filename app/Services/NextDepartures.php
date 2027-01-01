<?php

namespace App\Services;

use App\Models\Route;
use App\Models\Site;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The next few buses leaving a town, for the landing page's `routes` (the home
 * screen's "Next buses from"). The app sends its own date and time, so "next"
 * is the traveller's clock, not the server's.
 *
 * A town's buses do not all leave from the town's own site. Some stops share
 * its locality ("Malvan", "Malvan Bus Stand"); others are only named after it
 * ("Kudal St Depot", "Kudal Old Bus Stand") with no locality, and Vengurla's
 * stand is spelled "Vengurle". So the stops are the town's locality, plus every
 * bus stop called the town's name or starting with it as a word, plus ALIASES.
 *
 * One row per route, at its first departure from any of those stops at or
 * after the time asked, in departure order. A bus that ends its journey here,
 * or at another of the town's stops, is not leaving it, so neither counts. A
 * stop with no time recorded (00:00:00) has nothing to show, so it is skipped,
 * and so is every stop of a route that has no start time.
 * When fewer than `$limit` are left that day, the next day's first buses fill
 * the list, marked `tomorrow`, so it is never empty while any bus has a time.
 *
 * With no town picked (all of Sindhudurg) there is no site filter, as the
 * landing page always had: every route, by the time it starts, each saying
 * where it starts.
 *
 * Operating days are not checked: most routes do not record them (see
 * SyncRoutes), and leaving a daily bus out would be worse than listing one
 * that does not run on some days. The timetable screen says which days it can.
 */
class NextDepartures
{
    /** Stops a town's buses use under another spelling. */
    public const ALIASES = [
        'Vengurla' => ['Vengurle'],
    ];

    /**
     * The route query the departures board is drawn from: each route with its
     * stops, where it starts and ends, and its bus type, so a row opens on the
     * timetable. Shared by the landing page and a place's page (getSite).
     */
    public function query(): Builder
    {
        return Route::with([
            'routeStops:id,serial_no,route_id,site_id,arr_time,dept_time,total_time,delayed_time,distance',
            'routeStops.site:id,name,mr_name',
            'routeStops.site.categories:id,name,mr_name,icon',
            'sourcePlace:id,name,mr_name',
            'sourcePlace.categories:id,name,mr_name,icon',
            'destinationPlace:id,name,mr_name',
            'destinationPlace.categories:id,name,mr_name,icon',
            'busType:id,type,logo,meta_data',
        ])->select(
            'routes.id',
            'source_place_id',
            'destination_place_id',
            'bus_type_id',
            'name',
            'start_time',
            'end_time',
            'total_time',
            'delayed_time',
            DB::raw('ROUND((SELECT MAX(distance) FROM route_stops WHERE route_id = routes.id), 2) AS distance')
        );
    }

    /**
     * The routes leaving next, each with a `departure`: when (`time`, and
     * `tomorrow`), from which town (`from`) and at which of the route's stops
     * (`stop_id`, a site id), `via`, the ride's `minutes` and `distance_km`
     * from that stop to the end of the line.
     *
     * @param  Builder  $query  The landing page's route query: its columns and
     *                          relations, so a route opens on the timetable as before.
     * @param  Site|null  $town  The picked town; null for all of Sindhudurg.
     */
    public function routes(Builder $query, ?Site $town, CarbonInterface $at, int $limit = 5): Collection
    {
        $rows = $town ? $this->from($town, $at, $limit) : $this->fromAll($at, $limit);

        if ($rows->isEmpty()) {
            return collect();
        }

        $routes = $query->whereIn('routes.id', $rows->pluck('route_id'))->get()->keyBy('id');
        $towns  = Site::whereIn('id', $rows->pluck('town_id')->unique())
            ->get(['id', 'name', 'mr_name'])
            ->keyBy('id');

        return $rows
            ->filter(fn (array $row) => $routes->has($row['route_id']))
            ->map(function (array $row) use ($routes, $towns) {
                $route = $routes->get($row['route_id']);
                $from  = $towns->get($row['town_id']);
                $route->setAttribute('departure', [
                    'time'        => $row['time'],
                    'tomorrow'    => $row['tomorrow'],
                    'from'        => $from?->only(['id', 'name', 'mr_name']),
                    // The stop itself, so the route's page can mark where to board
                    // without matching names, which read in the user's language.
                    'stop_id'     => $row['stop_id'],
                    // A bus leaving Kudal "via Kudal" says nothing.
                    'via'         => $from && self::sameTown($row['via'], self::englishName($from)) ? null : $row['via'],
                    'minutes'     => $row['minutes'],
                    'distance_km' => $row['distance_km'],
                ]);

                return $route;
            })
            ->values();
    }

    /**
     * Every stop a bus can leave the town from.
     *
     * @return array<int, int>
     */
    public function stopsFor(Site $town): array
    {
        $ids = $town->locality
            ? Site::where('locality', $town->locality)->pluck('id')->all()
            : [$town->id];

        $name  = self::englishName($town);
        $names = array_merge([$name], self::ALIASES[$name] ?? []);

        $named = Site::where('bus_stop_type', 'Stop')
            ->where(function ($q) use ($names) {
                foreach ($names as $name) {
                    $q->orWhere('name', $name)->orWhere('name', 'like', $name . ' %');
                }
            })
            ->pluck('id')
            ->all();

        return array_values(array_unique(array_map('intval', array_merge($ids, $named))));
    }

    /**
     * The next departures from one town, earliest first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function from(Site $town, CarbonInterface $at, int $limit = 5): Collection
    {
        $stops = $this->stopsFor($town);

        $today = $this->firstPerRoute(
            $this->departures($stops)->where('rs.dept_time', '>=', $at->format('H:i:s'))->get(),
            $limit
        );

        $rows = $today->map(fn ($row) => $this->row($row, $town->id, false));

        if ($rows->count() < $limit) {
            $tomorrow = $this->firstPerRoute(
                $this->departures($stops)->whereNotIn('rs.route_id', $today->pluck('route_id')->all())->get(),
                $limit - $rows->count()
            );
            $rows = $rows->concat($tomorrow->map(fn ($row) => $this->row($row, $town->id, true)));
        }

        return $rows->values();
    }

    /**
     * Every route, by the time it starts: what leaves next anywhere, with no
     * town picked. The rest of the line is the whole route.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function fromAll(CarbonInterface $at, int $limit): Collection
    {
        $starts = fn () => DB::table('routes as r')
            ->whereNotNull('r.start_time')
            ->where('r.start_time', '<>', '00:00:00')
            ->select(
                'r.id as route_id',
                'r.source_place_id as stop_id',
                'r.start_time as dept_time',
                DB::raw('0 AS distance'),
                'r.name',
                'r.end_time',
                'r.source_place_id',
                DB::raw('(SELECT MAX(y.distance) FROM route_stops y WHERE y.route_id = r.id) AS route_km'),
                DB::raw("(SELECT COALESCE(NULLIF(z.arr_time, '00:00:00'), z.dept_time) FROM route_stops z WHERE z.route_id = r.id ORDER BY z.serial_no DESC LIMIT 1) AS last_time")
            )
            ->orderBy('r.start_time')
            ->orderBy('r.id');

        $today = $starts()->where('r.start_time', '>=', $at->format('H:i:s'))->limit($limit)->get();
        $rows  = $today->map(fn ($row) => $this->row($row, (int) $row->source_place_id, false));

        if ($rows->count() < $limit) {
            $tomorrow = $starts()
                ->whereNotIn('r.id', $today->pluck('route_id')->all())
                ->limit($limit - $rows->count())
                ->get();
            $rows = $rows->concat($tomorrow->map(fn ($row) => $this->row($row, (int) $row->source_place_id, true)));
        }

        return $rows->values();
    }

    /** Departures from the stops, earliest first, never from a route's last stop. */
    private function departures(array $stops)
    {
        return DB::table('route_stops as rs')
            ->join('routes as r', 'r.id', '=', 'rs.route_id')
            ->whereIn('rs.site_id', $stops ?: [0])
            // A hop across town ("to Kudal St Depot" from Kudal) is not leaving it.
            ->whereNotIn('r.destination_place_id', $stops ?: [0])
            ->whereNotNull('rs.dept_time')
            ->where('rs.dept_time', '<>', '00:00:00')
            // A route with no start time has stops counted from midnight by the
            // importer ("00:07"): a time on paper, not a bus anyone can catch.
            ->whereNotNull('r.start_time')
            ->where('r.start_time', '<>', '00:00:00')
            ->whereRaw('rs.serial_no < (SELECT MAX(x.serial_no) FROM route_stops x WHERE x.route_id = rs.route_id)')
            ->select(
                'rs.route_id',
                'rs.site_id as stop_id',
                'rs.dept_time',
                'rs.distance',
                'r.name',
                'r.end_time',
                DB::raw('(SELECT MAX(y.distance) FROM route_stops y WHERE y.route_id = rs.route_id) AS route_km'),
                // When the bus reaches its last stop. The route's own end_time
                // can disagree (15:45 on an overnight bus due at 05:50).
                DB::raw("(SELECT COALESCE(NULLIF(z.arr_time, '00:00:00'), z.dept_time) FROM route_stops z WHERE z.route_id = rs.route_id ORDER BY z.serial_no DESC LIMIT 1) AS last_time")
            )
            ->orderBy('rs.dept_time')
            ->orderBy('rs.route_id');
    }

    /** A route can pass two of the town's stops; it leaves once. */
    private function firstPerRoute(Collection $rows, int $limit): Collection
    {
        return $rows->unique('route_id')->take(max(0, $limit))->values();
    }

    /**
     * A site's name as stored. `$site->name` reads in the signed-in user's
     * language (a Marathi user gets the Marathi name), and bus stops and route
     * names are matched on the English one.
     */
    private static function englishName(Site $site): string
    {
        return (string) ($site->getRawOriginal('name') ?? $site->name);
    }

    /** "Kudal" and "Kudal St Depot" are one town; "Kudalwadi" is another village. */
    private static function sameTown(?string $a, ?string $b): bool
    {
        $norm = fn (?string $v) => trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower((string) $v)));
        [$x, $y] = [$norm($a), $norm($b)];

        return $x !== '' && $y !== ''
            && ($x === $y || str_starts_with($x, $y . ' ') || str_starts_with($y, $x . ' '));
    }

    /** @param  int  $townId  Where the bus leaves: the town, or the route's start. */
    private function row(object $row, int $townId, bool $tomorrow): array
    {
        $via = preg_match('/\bvia\s+(.+)$/i', (string) $row->name, $m) ? trim($m[1]) : null;

        $end = $row->last_time && $row->last_time !== '00:00:00' ? $row->last_time : $row->end_time;

        $minutes = null;
        if ($end && $end !== '00:00:00') {
            $minutes = intdiv(strtotime($end) - strtotime($row->dept_time), 60);
            if ($minutes <= 0) {
                $minutes += 24 * 60;
            }
        }

        $km = is_numeric($row->route_km) ? round((float) $row->route_km - (float) $row->distance, 1) : null;

        return [
            'route_id'    => (int) $row->route_id,
            'town_id'     => $townId,
            'stop_id'     => $row->stop_id ? (int) $row->stop_id : null,
            'time'        => substr($row->dept_time, 0, 5),
            'tomorrow'    => $tomorrow,
            'via'         => $via,
            'minutes'     => $minutes,
            'distance_km' => $km > 0 ? $km : null,
        ];
    }
}
