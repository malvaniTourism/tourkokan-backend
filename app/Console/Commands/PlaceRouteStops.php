<?php

namespace App\Console\Commands;

use App\Models\Site;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Bus stops with no position, placed between their route neighbours (TK-20).
 *
 * Every route lists its stops with the kilometres from its start. A stop with
 * no position that sits between two stops that have one is put on the
 * straight line between them, as far along as its kilometres say. A stop on
 * several routes takes the middle of what its routes say, and only when they
 * agree (within SPREAD_KM); otherwise it is left for a person.
 *
 * TRUSTING THE NEIGHBOURS
 *
 * A neighbour pair is used only when it is believable: the straight line
 * between them is no longer than the road between them (plus SLACK_KM), and
 * they are at most MAX_GAP_KM of road apart. That drops pairs where one end
 * still sits on a taluka-centre placeholder, and long gaps where the road
 * bends too much for a straight line to mean anything.
 *
 * WRONG VILLAGE LINKS
 *
 * A stop that has a position far (FAR_KM) from where its neighbours put it is
 * often linked to a same-named village in another taluka. When a site with
 * the same name lies close (NEAR_KM) to where the neighbours put it, the stop
 * is listed for re-linking; --relink points those route stops at it.
 *
 * Writes nothing without --force / --relink. A position already set is never
 * changed. Each placed site gets meta_data.position = {source: route_neighbours},
 * and such a site is never a neighbour itself, so a second run adds nothing
 * built on estimates.
 */
class PlaceRouteStops extends Command
{
    protected $signature = 'routes:place-stops
                            {--force : Write the positions}
                            {--relink : Point route stops at the same-named site their neighbours agree with}
                            {--out= : Where to write the CSV (default storage/app/audits/route-stops-<date>.csv)}';

    protected $description = 'Place bus stops with no position between their route neighbours';

    private const MAX_GAP_KM = 30;

    private const SLACK_KM = 3;

    private const SPREAD_KM = 3;

    private const FAR_KM = 15;

    private const NEAR_KM = 5;

    /** @var array<int, array{lat: float, lng: float}|null> */
    private array $pos = [];

    /** Sites this command placed: never used as a neighbour, so estimates don't build on estimates. */
    private array $estimated = [];

    public function handle(): int
    {
        $sites = Site::query()
            ->whereIn('id', DB::table('route_stops')->select('site_id'))
            ->get(['id', 'latitude', 'longitude', 'meta_data']);
        $this->pos = $sites->mapWithKeys(fn ($s) => [$s->id => self::point($s->latitude, $s->longitude)])->all();
        $this->estimated = $sites->filter(fn ($s) => ($s->meta_data['position']['source'] ?? null) === 'route_neighbours')
            ->mapWithKeys(fn ($s) => [$s->id => true])->all();

        $estimates = [];   // site id => [[lat, lng], ...]
        $suspects = [];    // route stop id => [site id, expected point, km off]
        $routeStops = DB::table('route_stops')
            ->orderBy('route_id')
            ->orderBy('serial_no')
            ->get(['id', 'route_id', 'serial_no', 'site_id', 'distance'])
            ->groupBy('route_id');

        foreach ($routeStops as $stops) {
            $stops = $stops->values()->map(fn ($s, $i) => (object) [
                'id' => $s->id,
                'site' => (int) $s->site_id,
                'km' => is_numeric($s->distance) ? (float) $s->distance : ($i === 0 ? 0.0 : null),
            ])->filter(fn ($s) => $s->km !== null)->values();

            foreach ($stops as $i => $stop) {
                [$a, $b] = $this->anchors($stops, $i);
                if (! $a || ! $b) {
                    continue;
                }
                $expected = $this->between($a, $b, $stop->km);
                $own = $this->pos[$stop->site] ?? null;
                if (isset($this->estimated[$stop->site])) {
                    continue;
                }
                if (! $own) {
                    $estimates[$stop->site][] = $expected;
                } elseif (($off = self::km($own, $expected)) > self::FAR_KM) {
                    $suspects[$stop->id] = [$stop->site, $expected, $off];
                }
            }
        }

        // One position per site, when its routes agree.
        $placed = [];
        $disagree = [];
        foreach ($estimates as $siteId => $points) {
            $mid = ['lat' => self::median(array_column($points, 'lat')), 'lng' => self::median(array_column($points, 'lng'))];
            $spread = max(array_map(fn ($p) => self::km($p, $mid), $points));
            if ($spread > self::SPREAD_KM) {
                $disagree[$siteId] = round($spread, 1);
            } else {
                $placed[$siteId] = [$mid, count($points)];
            }
        }

        $relinks = $this->relinks($suspects);
        $this->writeSheet($placed, $disagree, $suspects, $relinks);

        $noPosition = collect($this->pos)->filter(fn ($p) => $p === null)->count();
        $this->line('Placed by an earlier run (kept, never used as neighbours): ' . count($this->estimated));
        $this->table(['', 'Sites'], [
            ['Stops with no position', $noPosition],
            ['Placed between neighbours', count($placed)],
            ['Routes disagree (left alone)', count($disagree)],
            ['No believable neighbours (left alone)', $noPosition - count($placed) - count($disagree)],
        ]);
        $this->line('Route stops far from their neighbours: ' . count($suspects) . ', of which a same-named site fits: ' . count($relinks));

        if ($this->option('force')) {
            $at = now()->toDateString();
            DB::transaction(function () use ($placed, $at) {
                foreach (Site::whereIn('id', array_keys($placed))->get() as $site) {
                    if (self::point($site->latitude, $site->longitude)) {
                        continue;
                    }
                    [$p, $routes] = $placed[$site->id];
                    $meta = $site->meta_data ?? [];
                    $meta['position'] = ['source' => 'route_neighbours', 'routes' => $routes, 'at' => $at];
                    $site->forceFill([
                        'latitude' => round($p['lat'], 7),
                        'longitude' => round($p['lng'], 7),
                        'meta_data' => $meta,
                    ])->save();
                }
            });
            $this->info('Positions written: ' . count($placed));
        }

        if ($this->option('relink')) {
            DB::transaction(function () use ($relinks) {
                foreach ($relinks as $stopId => [$from, $to]) {
                    DB::table('route_stops')->where('id', $stopId)->where('site_id', $from)->update(['site_id' => $to]);
                }
            });
            $this->info('Route stops re-linked: ' . count($relinks));
        }

        if (! $this->option('force') && ! $this->option('relink')) {
            $this->info('Nothing written. --force writes the positions, --relink the village links.');
        }

        return self::SUCCESS;
    }

    /**
     * The nearest believable positioned stops before and after stop $i on one
     * route, or [null, null].
     */
    private function anchors($stops, int $i): array
    {
        $before = null;
        for ($j = $i - 1; $j >= 0; $j--) {
            if ($this->anchor($stops[$j]->site)) {
                $before = $stops[$j];
                break;
            }
        }
        $after = null;
        for ($j = $i + 1; $j < count($stops); $j++) {
            if ($this->anchor($stops[$j]->site)) {
                $after = $stops[$j];
                break;
            }
        }
        if (! $before || ! $after || $before->site === $after->site) {
            return [null, null];
        }

        $road = $after->km - $before->km;
        $line = self::km($this->pos[$before->site], $this->pos[$after->site]);
        if ($road <= 0 || $road > self::MAX_GAP_KM || $line > $road + self::SLACK_KM) {
            return [null, null];
        }

        return [$before, $after];
    }

    private function anchor(int $siteId): bool
    {
        return ($this->pos[$siteId] ?? null) !== null && ! isset($this->estimated[$siteId]);
    }

    private function between(object $a, object $b, float $km): array
    {
        $t = ($km - $a->km) / ($b->km - $a->km);
        $t = max(0.0, min(1.0, $t));
        $pa = $this->pos[$a->site];
        $pb = $this->pos[$b->site];

        return ['lat' => $pa['lat'] + ($pb['lat'] - $pa['lat']) * $t, 'lng' => $pa['lng'] + ($pb['lng'] - $pa['lng']) * $t];
    }

    /** Route stop id => [old site id, new site id] where a same-named site sits where the neighbours say. */
    private function relinks(array $suspects): array
    {
        if (! $suspects) {
            return [];
        }
        $names = Site::whereIn('id', array_unique(array_column($suspects, 0)))->get(['id', 'name'])
            ->mapWithKeys(fn ($s) => [$s->id => mb_strtolower(trim($s->getRawOriginal('name')))]);
        $twins = Site::query()
            ->whereIn(DB::raw('LOWER(TRIM(name))'), $names->unique()->values())
            ->whereNotNull('latitude')
            ->get(['id', 'name', 'latitude', 'longitude'])
            ->groupBy(fn ($s) => mb_strtolower(trim($s->getRawOriginal('name'))));

        $out = [];
        foreach ($suspects as $stopId => [$siteId, $expected]) {
            $best = null;
            foreach ($twins[$names[$siteId] ?? ''] ?? [] as $twin) {
                $p = self::point($twin->latitude, $twin->longitude);
                if ($twin->id === $siteId || ! $p) {
                    continue;
                }
                $d = self::km($p, $expected);
                if ($d <= self::NEAR_KM && (! $best || $d < $best[1])) {
                    $best = [$twin->id, $d];
                }
            }
            if ($best) {
                $out[$stopId] = [$siteId, $best[0]];
            }
        }

        return $out;
    }

    private function writeSheet(array $placed, array $disagree, array $suspects, array $relinks): void
    {
        $path = $this->option('out') ?: storage_path('app/audits/route-stops-' . now()->format('Y-m-d') . '.csv');
        @mkdir(dirname($path), 0775, true);
        $names = Site::whereIn('id', array_merge(array_keys($placed), array_keys($disagree), array_column($suspects, 0), array_column($relinks, 1)))
            ->get(['id', 'name'])->mapWithKeys(fn ($s) => [$s->id => $s->getRawOriginal('name')]);

        $f = fopen($path, 'w');
        fputcsv($f, ['action', 'site_id', 'name', 'latitude', 'longitude', 'routes', 'route_stop_id', 'km_off', 'relink_to', 'relink_name'], ',', '"', '\\');
        foreach ($placed as $id => [$p, $n]) {
            fputcsv($f, ['place', $id, $names[$id] ?? '', round($p['lat'], 7), round($p['lng'], 7), $n, '', '', '', ''], ',', '"', '\\');
        }
        foreach ($disagree as $id => $spread) {
            fputcsv($f, ['routes_disagree', $id, $names[$id] ?? '', '', '', '', '', $spread, '', ''], ',', '"', '\\');
        }
        foreach ($suspects as $stopId => [$siteId, , $off]) {
            $to = $relinks[$stopId][1] ?? null;
            fputcsv($f, [$to ? 'relink' : 'far_from_neighbours', $siteId, $names[$siteId] ?? '', '', '', '', $stopId, round($off, 1), $to ?? '', $to ? ($names[$to] ?? '') : ''], ',', '"', '\\');
        }
        fclose($f);
        $this->line("Written: {$path}");
    }

    private static function point($lat, $lng): ?array
    {
        $lat = (float) $lat;
        $lng = (float) $lng;

        return ($lat == 0.0 && $lng == 0.0) ? null : ['lat' => $lat, 'lng' => $lng];
    }

    private static function median(array $v): float
    {
        sort($v);
        $n = count($v);

        return $n % 2 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
    }

    /** Straight-line kilometres between two points. */
    private static function km(array $a, array $b): float
    {
        $r = 6371.0;
        $dLat = deg2rad($b['lat'] - $a['lat']);
        $dLng = deg2rad($b['lng'] - $a['lng']);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a['lat'])) * cos(deg2rad($b['lat'])) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($h)));
    }
}
