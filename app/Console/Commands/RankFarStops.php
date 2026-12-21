<?php

namespace App\Console\Commands;

use App\Models\Site;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Which far-off bus stops are most likely in the wrong place (TK-19).
 *
 * A stop is "far" on a route when its position is more than FAR_KM from where
 * the route's nearest believable neighbours put it (the same test as
 * routes:place-stops). One far route says little: either the stop or one of
 * its two neighbours is wrong. This command weighs every route a stop is on:
 *
 *   move             far on at least two routes and on most of the routes it
 *                    could be checked on, and those routes agree (within
 *                    SPREAD_KM) where it should be. The stop is wrong; the
 *                    sheet gives the position its routes agree on.
 *   wrong            far on at least two routes and on most of them, but the
 *                    routes don't agree where it should be. The stop is wrong;
 *                    find its place by hand.
 *   neighbour_wrong  its far routes all lean on one neighbour that also makes
 *                    other stops look far (BLAMED or more of them). Check
 *                    that neighbour, not this stop.
 *   check            the rest: far on one route only, or routes that disagree.
 *
 * Two "move" stops that are neighbours would vouch for each other's wrong
 * spot, so each "move" stop is checked again with the other "move" and
 * "wrong" stops left out as neighbours.
 *
 * Read only: writes nothing to the database, only the sheet.
 */
class RankFarStops extends Command
{
    protected $signature = 'routes:far-stops
                            {--out= : Where to write the CSV (default storage/app/audits/far-stops-<date>.csv)}';

    protected $description = 'Rank far-off bus stops by how likely they are in the wrong place';

    private const MAX_GAP_KM = 30;

    private const SLACK_KM = 3;

    private const FAR_KM = 15;

    private const SPREAD_KM = 3;

    private const MOSTLY = 0.75;

    private const BLAMED = 3;

    /** @var array<int, array{lat: float, lng: float}|null> */
    private array $pos = [];

    private array $estimated = [];

    /** Sites not to use as neighbours on the second pass. */
    private array $distrusted = [];

    public function handle(): int
    {
        $sites = Site::query()
            ->whereIn('id', DB::table('route_stops')->select('site_id'))
            ->get(['id', 'name', 'latitude', 'longitude', 'meta_data'])
            ->keyBy('id');
        $this->pos = $sites->mapWithKeys(fn ($s) => [$s->id => self::point($s->latitude, $s->longitude)])->all();
        $this->estimated = $sites->filter(fn ($s) => ($s->meta_data['position']['source'] ?? null) === 'route_neighbours')
            ->mapWithKeys(fn ($s) => [$s->id => true])->all();

        $routeStops = DB::table('route_stops')
            ->orderBy('route_id')
            ->orderBy('serial_no')
            ->get(['route_id', 'site_id', 'distance'])
            ->groupBy('route_id')
            ->map(fn ($stops) => $stops->values()->map(fn ($s, $i) => (object) [
                'site' => (int) $s->site_id,
                'km' => is_numeric($s->distance) ? (float) $s->distance : ($i === 0 ? 0.0 : null),
            ])->filter(fn ($s) => $s->km !== null)->values());

        $checks = $this->checks($routeStops);

        // How many different stops each neighbour makes look far.
        $blame = [];
        foreach ($checks as $siteId => $list) {
            $seen = [];
            foreach ($list as [$far, , , $pair]) {
                if ($far) {
                    foreach ($pair as $n) {
                        $seen[$n] = true;
                    }
                }
            }
            foreach (array_keys($seen) as $n) {
                $blame[$n] = ($blame[$n] ?? 0) + 1;
            }
        }

        $rows = [];
        foreach ($checks as $siteId => $list) {
            if ($row = $this->judge($siteId, $list, $blame)) {
                $rows[$siteId] = $row;
            }
        }

        // Second pass: "move" stops checked without the other wrong stops as neighbours.
        $this->distrusted = collect($rows)->filter(fn ($r) => in_array($r['verdict'], ['move', 'wrong'], true))
            ->mapWithKeys(fn ($r) => [$r['site_id'] => true])->all();
        $moves = collect($rows)->where('verdict', 'move')->keys()->all();
        if ($moves) {
            $again = $this->checks($routeStops, array_flip($moves));
            foreach ($moves as $siteId) {
                $row = isset($again[$siteId]) ? $this->judge($siteId, $again[$siteId], $blame) : null;
                // Nothing left to check it against: still wrong, place unknown.
                $rows[$siteId] = $row && $row['verdict'] !== 'check'
                    ? $row
                    : ['verdict' => 'wrong', 'mid' => null] + $rows[$siteId];
            }
        }
        $rows = array_values($rows);

        $order = ['move' => 0, 'wrong' => 1, 'check' => 2, 'neighbour_wrong' => 3];
        usort($rows, fn ($a, $b) => [$order[$a['verdict']], -$a['routes_far'], -$a['off']] <=> [$order[$b['verdict']], -$b['routes_far'], -$b['off']]);

        $this->writeSheet($rows, $sites->keyBy('id'), $blame);

        $count = collect($rows)->countBy('verdict');
        $this->table(['Verdict', 'Stops'], [
            ['move (wrong place; routes agree where it should be)', $count['move'] ?? 0],
            ['wrong (wrong place; find it by hand)', $count['wrong'] ?? 0],
            ['check (one route, or routes disagree)', $count['check'] ?? 0],
            ['neighbour_wrong (fix the neighbour instead)', $count['neighbour_wrong'] ?? 0],
        ]);

        $worst = collect($blame)->filter(fn ($n) => $n >= self::BLAMED)->sortDesc()->take(10);
        if ($worst->isNotEmpty()) {
            $this->line('Neighbours that make the most stops look far (fix these first):');
            $this->table(['Site', 'Name', 'Stops it throws off'], $worst->map(fn ($n, $id) => [
                $id, isset($sites[$id]) ? $sites[$id]->getRawOriginal('name') : '', $n,
            ])->values()->all());
        }

        return self::SUCCESS;
    }

    /**
     * Site id => checks [far?, expected point, km off, [before site, after site]],
     * one per route the stop could be checked on. With $only, just those sites.
     */
    private function checks($routeStops, ?array $only = null): array
    {
        $checks = [];
        foreach ($routeStops as $stops) {
            foreach ($stops as $i => $stop) {
                if (($only && ! isset($only[$stop->site])) || ! $this->anchor($stop->site, true)) {
                    continue;   // no position, or only an estimate: nothing to check
                }
                [$a, $b] = $this->anchors($stops, $i);
                if (! $a || ! $b || $a->site === $stop->site || $b->site === $stop->site) {
                    continue;
                }
                // Same kilometres as a neighbour: the route's distances can't place it.
                if ($stop->km <= $a->km || $stop->km >= $b->km) {
                    continue;
                }
                $expected = $this->between($a, $b, $stop->km);
                $off = self::km($this->pos[$stop->site], $expected);
                $checks[$stop->site][] = [$off > self::FAR_KM, $expected, $off, [$a->site, $b->site]];
            }
        }

        return $checks;
    }

    private function judge(int $siteId, array $list, array $blame): ?array
    {
        $far = array_values(array_filter($list, fn ($c) => $c[0]));
        if (! $far) {
            return null;
        }
        $points = array_column($far, 1);
        $mid = ['lat' => self::median(array_column($points, 'lat')), 'lng' => self::median(array_column($points, 'lng'))];
        $spread = max(array_map(fn ($p) => self::km($p, $mid), $points));
        $mostly = count($far) >= 2 && count($far) / count($list) >= self::MOSTLY;

        // A neighbour on every far route that also makes other stops look far.
        $common = null;
        foreach ($far[0][3] as $n) {
            if (($blame[$n] ?? 0) >= self::BLAMED && collect($far)->every(fn ($c) => in_array($n, $c[3], true))) {
                $common = $n;
                break;
            }
        }

        $verdict = match (true) {
            $mostly && ! $common && $spread <= self::SPREAD_KM => 'move',
            $mostly && ! $common => 'wrong',
            (bool) $common => 'neighbour_wrong',
            default => 'check',
        };

        return [
            'verdict' => $verdict,
            'site_id' => $siteId,
            'off' => self::median(array_column($far, 2)),
            'routes_checked' => count($list),
            'routes_far' => count($far),
            'spread' => $spread,
            'mid' => $verdict === 'move' ? $mid : null,
            'neighbour' => $common,
        ];
    }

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
        // Two different stops on the very same point: one is a placeholder.
        if ($road <= 0 || $road > self::MAX_GAP_KM || $line > $road + self::SLACK_KM || $line < 0.1) {
            return [null, null];
        }

        return [$before, $after];
    }

    /** A believable neighbour; $subject: may it be checked at all (ignores distrust). */
    private function anchor(int $siteId, bool $subject = false): bool
    {
        return ($this->pos[$siteId] ?? null) !== null && ! isset($this->estimated[$siteId])
            && ($subject || ! isset($this->distrusted[$siteId]));
    }

    private function between(object $a, object $b, float $km): array
    {
        $t = max(0.0, min(1.0, ($km - $a->km) / ($b->km - $a->km)));
        $pa = $this->pos[$a->site];
        $pb = $this->pos[$b->site];

        return ['lat' => $pa['lat'] + ($pb['lat'] - $pa['lat']) * $t, 'lng' => $pa['lng'] + ($pb['lng'] - $pa['lng']) * $t];
    }

    private function writeSheet(array $rows, $sites, array $blame): void
    {
        $path = $this->option('out') ?: storage_path('app/audits/far-stops-' . now()->format('Y-m-d') . '.csv');
        @mkdir(dirname($path), 0775, true);

        $f = fopen($path, 'w');
        fputcsv($f, [
            'verdict', 'site_id', 'name', 'position_from', 'latitude', 'longitude', 'km_off',
            'routes_checked', 'routes_far', 'suggested_latitude', 'suggested_longitude', 'routes_spread_km',
            'neighbour_id', 'neighbour_name', 'neighbour_throws_off', 'map',
        ], ',', '"', '\\');
        foreach ($rows as $r) {
            $site = $sites[$r['site_id']];
            $n = $r['neighbour'];
            $move = $r['mid'] !== null;
            fputcsv($f, [
                $r['verdict'],
                $r['site_id'],
                $site->getRawOriginal('name'),
                isset($site->meta_data['google']['place_id']) ? 'google' : 'manual',
                $site->latitude,
                $site->longitude,
                round($r['off'], 1),
                $r['routes_checked'],
                $r['routes_far'],
                $move ? round($r['mid']['lat'], 7) : '',
                $move ? round($r['mid']['lng'], 7) : '',
                round($r['spread'], 1),
                $n ?? '',
                $n && isset($sites[$n]) ? $sites[$n]->getRawOriginal('name') : '',
                $n ? $blame[$n] : '',
                $move
                    ? "https://www.google.com/maps/search/?api=1&query={$r['mid']['lat']},{$r['mid']['lng']}"
                    : "https://www.google.com/maps/search/?api=1&query={$site->latitude},{$site->longitude}",
            ], ',', '"', '\\');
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

    private static function km(array $a, array $b): float
    {
        $r = 6371.0;
        $dLat = deg2rad($b['lat'] - $a['lat']);
        $dLng = deg2rad($b['lng'] - $a['lng']);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a['lat'])) * cos(deg2rad($b['lat'])) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($h)));
    }
}
