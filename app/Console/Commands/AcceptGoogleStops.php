<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\Geo\SiteGooglePosition;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Accept Google's answer for a bus stop when its own routes vouch for it
 * (TK-19, option 3).
 *
 * sites:google-match leaves most bus stops for review: their names recur all
 * over the district ("Ganesh Mandir", "Titha"), and most have no taluka, so a
 * name alone can't say which one Google found. The route can. A stop sits
 * between the stops before and after it, and the timetable gives the road
 * kilometres between them. Google's point is accepted when, on most of the
 * routes the stop can be checked on, it lies where those kilometres allow:
 *
 *   straight line (before → Google) <= road km (before → stop) + SLACK_KM
 *   straight line (Google → after)  <= road km (stop → after)  + SLACK_KM
 *
 * A road is never shorter than the straight line, so a point that breaks
 * either is in the wrong place, whatever its name.
 *
 * Only rows of the sheet where:
 *  - the site is a stop on a route, and still has no position or only an
 *    estimate (routes:place-stops); a checked position is never replaced;
 *  - Google's name is ours (the sheet's only reasons are the ones the route
 *    check answers: a common name, no taluka, not typed as a bus stop);
 *  - it is in the district (the sheet says no other taluka);
 *  - no stop of another name was answered with the same Google place.
 *
 * Writes nothing unless --force; then in one transaction, with an undo sheet.
 * No Google call is made: positions come from the sheet, and keep the date
 * Google gave them (--asked-on), so the monthly refresh renews them in time.
 */
class AcceptGoogleStops extends Command
{
    protected $signature = 'routes:google-stops
        {sheet : The CSV written by sites:google-match}
        {--asked-on= : When the sheet was made (YYYY-MM-DD); default the file\'s date}
        {--force : Write the positions (otherwise only report them)}';

    protected $description = 'Accept Google positions for bus stops that their routes vouch for';

    private const SLACK_KM = 2.0;

    private const MAX_GAP_KM = 30;

    private const MOSTLY = 0.75;

    /** Reasons the route check answers; any other keeps the row for a person. */
    private const ROUTE_ANSWERS = ['common_stop_name', 'stop_without_taluka', 'not_a_bus_stop', 'not_a_village'];

    /** @var array<int, array{lat: float, lng: float}> believable positions */
    private array $pos = [];

    public function handle(SiteGooglePosition $positions): int
    {
        $path = $this->argument('sheet');
        if (! is_file($path)) {
            $this->error("No such sheet: {$path}");

            return self::FAILURE;
        }
        $askedAt = $this->option('asked-on')
            ? Carbon::parse($this->option('asked-on'))
            : Carbon::createFromTimestamp(filemtime($path));
        if ($askedAt->lt(now()->subDays(28))) {
            $this->error("The sheet's positions are from {$askedAt->toDateString()}: Google allows keeping them 30 days. Run sites:google-match again.");

            return self::FAILURE;
        }

        $stopIds = DB::table('route_stops')->distinct()->pluck('site_id')->flip();
        $sites = Site::query()->whereIn('id', $stopIds->keys())->get(['id', 'name', 'latitude', 'longitude', 'meta_data'])->keyBy('id');
        foreach ($sites as $site) {
            $estimate = ($site->meta_data['position']['source'] ?? null) === 'route_neighbours';
            if (! $estimate && ($p = self::point($site->latitude, $site->longitude))) {
                $this->pos[$site->id] = $p;
            }
        }
        $routes = $this->routes();
        $onRoutes = [];
        foreach ($routes as $r => $stops) {
            foreach ($stops as $i => $s) {
                $onRoutes[$s->site][] = [$r, $i];
            }
        }

        $count = ['candidates' => 0, 'not_a_stop' => 0, 'has_position' => 0, 'other_name' => 0, 'name_or_place' => 0,
            'shared' => 0, 'unchecked' => 0, 'misfit' => 0];
        $rows = array_filter($this->read($path), fn ($r) => ($r['decision'] ?? '') === 'review' && ! empty($r['google_place_id'])
            && is_numeric($r['google_lat'] ?? null) && is_numeric($r['google_lng'] ?? null));

        // A Google place given to stops of different names is only one of them.
        $byPlace = [];
        foreach ($rows as $r) {
            $byPlace[$r['google_place_id']][self::nameKey($r['name'])] = true;
        }

        $accept = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            if (! isset($stopIds[$id])) {
                $count['not_a_stop']++;
                continue;
            }
            $count['candidates']++;
            $site = $sites[$id] ?? null;
            if (! $site || self::nameKey($site->getRawOriginal('name')) !== self::nameKey($r['name'])) {
                $count['other_name']++;
                continue;
            }
            if (isset($this->pos[$id])) {
                $count['has_position']++;
                continue;
            }
            $reasons = array_filter(explode(' ', (string) ($r['reasons'] ?? '')));
            if (array_diff($reasons, self::ROUTE_ANSWERS)) {
                $count['name_or_place']++;
                continue;
            }
            if (count($byPlace[$r['google_place_id']]) > 1) {
                $count['shared']++;
                continue;
            }

            $g = ['lat' => (float) $r['google_lat'], 'lng' => (float) $r['google_lng']];
            [$checked, $fits] = $this->fit($g, $onRoutes[$id] ?? [], $routes, $id);
            if ($checked === 0) {
                $count['unchecked']++;
                continue;
            }
            if ($fits / $checked < self::MOSTLY) {
                $count['misfit']++;
                continue;
            }
            $accept[] = [$site, $r, $checked, $fits];
        }

        $this->table(['', 'Stops'], [
            ['Accept: Google\'s point fits the routes', count($accept)],
            ['Has a checked position already (kept)', $count['has_position']],
            ['Google\'s name or place is not ours (left for review)', $count['name_or_place']],
            ['Same Google place as a stop of another name', $count['shared']],
            ['No route to check it on (left for review)', $count['unchecked']],
            ['Does not fit its routes (left for review)', $count['misfit']],
            ['Another name here than in the sheet (left alone)', $count['other_name']],
        ]);
        foreach (array_slice($accept, 0, 15) as [$site, $r, $checked, $fits]) {
            $this->line(sprintf('  #%d %s -> %s (%d of %d routes fit)', $site->id, $r['name'], $r['google_name'], $fits, $checked));
        }

        if (! $this->option('force')) {
            $this->line('Nothing written. Run again with --force to accept them.');

            return self::SUCCESS;
        }

        $undo = [];
        DB::transaction(function () use ($accept, $positions, $askedAt, &$undo) {
            foreach ($accept as [$site, $r]) {
                $undo[] = [$site->id, $site->latitude, $site->longitude];
                // The estimate is replaced; its note goes with it.
                $meta = is_array($site->meta_data) ? $site->meta_data : [];
                unset($meta['position']);
                $site->meta_data = $meta;
                $positions->accept($site, $r['google_place_id'], (string) $r['google_name'], (float) $r['google_lat'], (float) $r['google_lng'], $askedAt);
            }
        });

        $undoPath = storage_path('app/audits/google-stops-undo-' . now()->format('Ymd-His') . '.csv');
        File::ensureDirectoryExists(dirname($undoPath));
        $out = fopen($undoPath, 'w');
        fputcsv($out, ['id', 'latitude', 'longitude'], ',', '"', '\\');
        foreach ($undo as $line) {
            fputcsv($out, $line, ',', '"', '\\');
        }
        fclose($out);
        $this->info('Accepted ' . count($accept) . " stops. Their positions before: {$undoPath}");

        return self::SUCCESS;
    }

    /** [routes it could be checked on, routes where the point fits]. */
    private function fit(array $g, array $places, $routes, int $self): array
    {
        $checked = 0;
        $fits = 0;
        foreach ($places as [$r, $i]) {
            $stops = $routes[$r];
            $stop = $stops[$i];
            $before = null;
            for ($j = $i - 1; $j >= 0; $j--) {
                if ($stops[$j]->site !== $self && isset($this->pos[$stops[$j]->site])) {
                    $before = $stops[$j];
                    break;
                }
            }
            $after = null;
            for ($j = $i + 1; $j < count($stops); $j++) {
                if ($stops[$j]->site !== $self && isset($this->pos[$stops[$j]->site])) {
                    $after = $stops[$j];
                    break;
                }
            }
            if (! $before || ! $after || $stop->km === null || $before->km === null || $after->km === null) {
                continue;
            }
            $toStop = $stop->km - $before->km;
            $fromStop = $after->km - $stop->km;
            // Distances that can't place it, or neighbours too far to say much.
            if ($toStop < 0 || $fromStop < 0 || $toStop + $fromStop > self::MAX_GAP_KM) {
                continue;
            }
            // Neighbours that don't fit their own road distance: one is wrong.
            $line = self::km($this->pos[$before->site], $this->pos[$after->site]);
            if ($line > $toStop + $fromStop + self::SLACK_KM || $line < 0.1) {
                continue;
            }
            $checked++;
            if (self::km($this->pos[$before->site], $g) <= $toStop + self::SLACK_KM
                && self::km($g, $this->pos[$after->site]) <= $fromStop + self::SLACK_KM) {
                $fits++;
            }
        }

        return [$checked, $fits];
    }

    private function routes()
    {
        return DB::table('route_stops')
            ->orderBy('route_id')->orderBy('serial_no')
            ->get(['route_id', 'site_id', 'distance'])
            ->groupBy('route_id')
            ->map(fn ($stops) => $stops->values()->map(fn ($s, $i) => (object) [
                'site' => (int) $s->site_id,
                'km' => is_numeric($s->distance) ? (float) $s->distance : ($i === 0 ? 0.0 : null),
            ])->all());
    }

    /** @return array<int, array<string, string>> */
    private function read(string $path): array
    {
        $in = fopen($path, 'r');
        $header = fgetcsv($in, null, ',', '"', '\\') ?: [];
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($header[0] ?? ''));
        $rows = [];
        while (($line = fgetcsv($in, null, ',', '"', '\\')) !== false) {
            if (count($line) === count($header)) {
                $rows[] = array_combine($header, $line);
            }
        }
        fclose($in);

        return $rows;
    }

    private static function nameKey(?string $n): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $n)));
    }

    private static function point($lat, $lng): ?array
    {
        $lat = (float) $lat;
        $lng = (float) $lng;

        return ($lat == 0.0 && $lng == 0.0) ? null : ['lat' => $lat, 'lng' => $lng];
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
