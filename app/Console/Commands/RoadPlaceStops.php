<?php

namespace App\Console\Commands;

use App\Models\Site;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/**
 * Place bus stops along the real road between their neighbours (TK-19,
 * option 2).
 *
 * routes:place-stops puts a stop with no position on the straight line
 * between the route's nearest believable stops, at its share of the road
 * kilometres. A ghat road or a river crossing is far from that line. This
 * command asks OpenStreetMap's router (OSRM) for the road between the two
 * neighbours and walks along it instead:
 *
 *   before (km 12.0) ───road───▶ after (km 18.0); stop at km 14.0
 *   → the point one third of the way along the road.
 *
 * Checks:
 *  - The router's road must be about as long as the timetable says
 *    (within ROAD_TOLERANCE), or the bus takes another road: no placement.
 *  - A stop on several routes is placed on each; the placements must agree
 *    within AGREE_KM, and their middle is used. Otherwise it is left alone.
 *  - Only stops with no position, or with an estimate from either command,
 *    are written. A checked position (Google, or set by hand) never moves,
 *    and estimates are never used as neighbours.
 *
 * Written positions are marked meta_data.position.source = "road_distance",
 * still an estimate: the stop alert treats them as approximate, and the
 * admin can correct them (which drops the mark).
 *
 * The router: config('services.osrm.url'), by default OSRM's public demo,
 * which asks for at most one request a second and a User-Agent. Each road is
 * asked once and saved under storage/app/osrm/, so a second run costs
 * nothing. Map data © OpenStreetMap contributors (ODbL), credited in the app.
 */
class RoadPlaceStops extends Command
{
    protected $signature = 'routes:road-place-stops
        {--limit=0 : Ask the router at most this many new roads this run (0: all)}
        {--out= : Where to write the CSV (default storage/app/audits/road-stops-<date>.csv)}
        {--force : Write the positions (otherwise only report them)}';

    protected $description = 'Place bus stops along the real road between their neighbours (OpenStreetMap routing)';

    private const MAX_GAP_KM = 30;

    /** The router's road against the timetable's: within 40 % or 3 km (MSRTC kilometres are rounded, and stops sit off village centres). */
    private const ROAD_TOLERANCE = 0.4;

    private const ROAD_SLACK_KM = 3.0;

    private const AGREE_KM = 1.0;

    /** @var array<int, array{lat: float, lng: float}> */
    private array $pos = [];

    private int $asked = 0;

    private bool $stopped = false;

    public function handle(): int
    {
        $sites = Site::query()
            ->whereIn('id', DB::table('route_stops')->select('site_id'))
            ->get(['id', 'name', 'latitude', 'longitude', 'meta_data'])
            ->keyBy('id');
        $open = [];
        foreach ($sites as $site) {
            $source = $site->meta_data['position']['source'] ?? null;
            $point = self::point($site->latitude, $site->longitude);
            if ($point && ! in_array($source, ['route_neighbours', 'road_distance'], true)) {
                $this->pos[$site->id] = $point;
            } else {
                $open[$site->id] = true;
            }
        }

        $routes = DB::table('route_stops')
            ->orderBy('route_id')->orderBy('serial_no')
            ->get(['route_id', 'site_id', 'distance'])
            ->groupBy('route_id')
            ->map(fn ($stops) => $stops->values()->map(fn ($s, $i) => (object) [
                'site' => (int) $s->site_id,
                'km' => is_numeric($s->distance) ? (float) $s->distance : ($i === 0 ? 0.0 : null),
            ])->all());

        $placements = [];
        $count = ['road_differs' => 0, 'no_road' => 0, 'bad_neighbours' => 0];
        $bar = $this->output->createProgressBar(count($routes));
        foreach ($routes as $stops) {
            $bar->advance();
            if ($this->stopped) {
                continue;
            }
            $this->placeRoute($stops, $open, $placements, $count);
        }
        $bar->finish();
        $this->newLine();

        $write = [];
        $disagree = 0;
        foreach ($placements as $siteId => $points) {
            $mid = ['lat' => self::median(array_column($points, 'lat')), 'lng' => self::median(array_column($points, 'lng'))];
            if (max(array_map(fn ($p) => self::km($p, $mid), $points)) > self::AGREE_KM) {
                $disagree++;
                continue;
            }
            $write[$siteId] = $mid + ['routes' => count($points)];
        }

        $this->table(['', 'Stops'], [
            ['Stops with no position or only an estimate', count($open)],
            ['Placed along the road', count($write)],
            ['Routes place it in different spots (left alone)', $disagree],
            ['Not placed: no believable neighbours, or road not asked yet', count($open) - count($write) - $disagree],
        ]);
        $this->line(sprintf('Roads asked of the router this run: %d. Router\'s road not the timetable\'s: %d. No road found: %d. Neighbours in the wrong place (skipped): %d.',
            $this->asked, $count['road_differs'], $count['no_road'], $count['bad_neighbours']));
        if ($this->stopped) {
            $this->warn('Stopped at --limit or a router error; run again to go on (saved roads are not asked again).');
        }

        $sheet = $this->option('out') ?: storage_path('app/audits/road-stops-' . now()->format('Y-m-d') . '.csv');
        File::ensureDirectoryExists(dirname($sheet));
        $f = fopen($sheet, 'w');
        fputcsv($f, ['site_id', 'name', 'old_latitude', 'old_longitude', 'latitude', 'longitude', 'moved_km', 'routes', 'map'], ',', '"', '\\');
        foreach ($write as $id => $p) {
            $s = $sites[$id];
            $old = self::point($s->latitude, $s->longitude);
            fputcsv($f, [$id, $s->getRawOriginal('name'), $s->latitude, $s->longitude, round($p['lat'], 7), round($p['lng'], 7),
                $old ? round(self::km($old, $p), 2) : '', $p['routes'],
                "https://www.openstreetmap.org/?mlat={$p['lat']}&mlon={$p['lng']}#map=16/{$p['lat']}/{$p['lng']}"], ',', '"', '\\');
        }
        fclose($f);
        $this->line("Written: {$sheet}");

        if (! $this->option('force')) {
            $this->line('Nothing written to the database. Run again with --force.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($write, $sites) {
            foreach ($write as $id => $p) {
                $site = $sites[$id];
                $meta = is_array($site->meta_data) ? $site->meta_data : [];
                $meta['position'] = ['source' => 'road_distance', 'routes' => $p['routes'], 'at' => now()->toDateString()];
                $site->forceFill(['latitude' => round($p['lat'], 7), 'longitude' => round($p['lng'], 7), 'meta_data' => $meta])->save();
            }
        });
        $this->info('Positions written: ' . count($write));

        return self::SUCCESS;
    }

    private function placeRoute(array $stops, array $open, array &$placements, array &$count): void
    {
        $anchor = null;
        $between = [];
        foreach ($stops as $stop) {
            if (isset($this->pos[$stop->site]) && $stop->km !== null) {
                if ($anchor && $between) {
                    $this->placeBetween($anchor, $stop, $between, $placements, $count);
                }
                $anchor = $stop;
                $between = [];
            } elseif ($anchor && isset($open[$stop->site]) && $stop->km !== null) {
                $between[] = $stop;
            }
            if ($this->stopped) {
                return;
            }
        }
    }

    private function placeBetween(object $a, object $b, array $between, array &$placements, array &$count): void
    {
        $roadKm = $b->km - $a->km;
        if ($a->site === $b->site || $roadKm <= 0 || $roadKm > self::MAX_GAP_KM) {
            return;
        }
        // Neighbours further apart than the road between them: one of them is
        // in the wrong place (routes:far-stops lists them). Two on one point
        // are a placeholder. Not worth asking the router.
        $straight = self::km($this->pos[$a->site], $this->pos[$b->site]);
        if ($straight > $roadKm + self::ROAD_SLACK_KM || $straight < 0.1) {
            $count['bad_neighbours']++;

            return;
        }
        $line = $this->road($this->pos[$a->site], $this->pos[$b->site]);
        if ($line === null) {
            return;
        }
        if ($line === []) {
            $count['no_road']++;

            return;
        }
        $length = self::length($line);
        if (abs($length - $roadKm) > max(self::ROAD_SLACK_KM, self::ROAD_TOLERANCE * $roadKm)) {
            $count['road_differs']++;
            if ($this->output->isVerbose()) {
                $this->line(sprintf('  road differs: #%d -> #%d timetable %.1f km, router %.1f km, straight %.1f km',
                    $a->site, $b->site, $roadKm, $length, self::km($this->pos[$a->site], $this->pos[$b->site])));
            }

            return;
        }
        foreach ($between as $stop) {
            if ($stop->km < $a->km || $stop->km > $b->km) {
                continue;
            }
            $placements[$stop->site][] = self::along($line, $length * ($stop->km - $a->km) / $roadKm);
        }
    }

    /**
     * The road between two points as [[lat, lng], ...]; [] when the router
     * found none; null when it could not be asked (limit, error).
     */
    private function road(array $from, array $to): ?array
    {
        $key = sprintf('%.5f,%.5f;%.5f,%.5f', $from['lng'], $from['lat'], $to['lng'], $to['lat']);
        $file = rtrim((string) (config('services.osrm.cache') ?: storage_path('app/osrm')), '/') . '/' . md5($key) . '.json';
        if (is_file($file)) {
            return json_decode((string) file_get_contents($file), true);
        }
        $limit = (int) $this->option('limit');
        if ($limit > 0 && $this->asked >= $limit) {
            $this->stopped = true;

            return null;
        }

        // The public demo asks for one request a second.
        usleep(1_100_000);
        $this->asked++;
        $response = Http::timeout(20)
            ->withHeaders(['User-Agent' => 'Tourkokan stop placement (one-off batch)'])
            ->retry([2000, 6000], throw: false)
            ->get(rtrim((string) config('services.osrm.url'), '/') . "/route/v1/driving/{$key}", [
                'overview' => 'full', 'geometries' => 'geojson',
            ]);
        if (! $response->successful() && $response->status() !== 400) {
            $this->stopped = true;
            $this->warn("Router answered {$response->status()}; stopping.");

            return null;
        }
        $coords = $response->json('routes.0.geometry.coordinates') ?? [];
        $line = array_map(fn ($c) => ['lat' => (float) $c[1], 'lng' => (float) $c[0]], $coords);
        File::ensureDirectoryExists(dirname($file));
        file_put_contents($file, json_encode($line));

        return $line;
    }

    /** The point $km along the line. */
    private static function along(array $line, float $km): array
    {
        $done = 0.0;
        for ($i = 1; $i < count($line); $i++) {
            $step = self::km($line[$i - 1], $line[$i]);
            if ($done + $step >= $km && $step > 0) {
                $t = ($km - $done) / $step;

                return [
                    'lat' => $line[$i - 1]['lat'] + ($line[$i]['lat'] - $line[$i - 1]['lat']) * $t,
                    'lng' => $line[$i - 1]['lng'] + ($line[$i]['lng'] - $line[$i - 1]['lng']) * $t,
                ];
            }
            $done += $step;
        }

        return end($line);
    }

    private static function length(array $line): float
    {
        $km = 0.0;
        for ($i = 1; $i < count($line); $i++) {
            $km += self::km($line[$i - 1], $line[$i]);
        }

        return $km;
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
