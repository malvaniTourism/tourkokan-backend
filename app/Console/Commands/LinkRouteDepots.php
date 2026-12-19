<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Route;
use App\Models\Site;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Note on every route which MSRTC depot runs it, so the app can offer that
 * depot's enquiry number.
 *
 * The timetable came from one file per depot (excels/Routes/Final), but the
 * depot was never saved: a route only knows where it starts and ends, which
 * is not always its depot. This reads the files again and writes
 * `meta_data.depot_site_id` onto each route.
 *
 * Each depot is a site of its own in the MSRTC category, under its town.
 * Kudal's already exists ("Kudal St Depot", a stop on 280+ routes); the
 * others are made here. They are not bus stops (no bus_stop_type), so they
 * do not show as empty choices in the stop pickers. Their enquiry numbers go
 * in the sites' own phone field, from the admin panel. Nothing
 * here guesses a number.
 *
 * A route number in two depots' files is settled by its departure time; one
 * that still matches both, or no file at all, is listed and left alone.
 *
 * Shows what it would do unless --force.
 */
class LinkRouteDepots extends Command
{
    protected $signature = 'routes:link-depots
        {--dir=excels/Routes/Final : Folder with the depot files}
        {--force : Create the depot sites and write the routes (otherwise only report)}';

    protected $description = 'Link each bus route to the MSRTC depot that runs it';

    /**
     * File prefix => the depot. `site` names an existing site to use; the
     * others are found or made as "{town} ST Depot". `phone` is the depot's
     * landline as MSRTC's Sindhudurg division contact list gives it
     * (msrtc.maharashtra.gov.in); it fills an empty phone only, so a number
     * entered in the admin panel is never overwritten.
     */
    public const DEPOTS = [
        'devgad' => ['town' => 'Devgad', 'mr' => 'देवगड आगार', 'phone' => '02364242203'],
        'kankavali' => ['town' => 'Kankavli', 'mr' => 'कणकवली आगार', 'phone' => '02367232043'],
        'kudal' => ['town' => 'Kudal', 'mr' => 'कुडाळ आगार', 'site' => 'Kudal St Depot', 'phone' => '02362222560'],
        'malvan' => ['town' => 'Malvan', 'mr' => 'मालवण आगार', 'phone' => '02365252228'],
        'sawantwadi' => ['town' => 'Sawantwadi', 'mr' => 'सावंतवाडी आगार', 'phone' => '02363272060'],
        'vengurla' => ['town' => 'Vengurla', 'mr' => 'वेंगुर्ला आगार', 'phone' => '02366262178'],
        'vijaydurg' => ['town' => 'Vijaydurg', 'mr' => 'विजयदुर्ग आगार', 'phone' => '02364245235'],
    ];

    public function handle(): int
    {
        $dir = base_path($this->option('dir'));
        $force = (bool) $this->option('force');

        // route_no => [depot key => [departure HH:MM, ...]]
        $byRoute = [];
        foreach (array_keys(self::DEPOTS) as $key) {
            $file = "{$dir}/{$key}_prod_routes.csv";
            if (! is_file($file)) {
                $this->error("Missing depot file: {$file}");

                return self::FAILURE;
            }
            foreach ($this->departures($file) as $no => $times) {
                $byRoute[$no][$key] = $times;
            }
        }

        $sites = [];
        foreach (self::DEPOTS as $key => $depot) {
            $sites[$key] = $this->depotSite($depot, $force);
            if ($sites[$key] === false) {
                return self::FAILURE;
            }
        }

        $counts = array_fill_keys(array_keys(self::DEPOTS), 0);
        $changes = [];
        $notInFiles = [];
        $ambiguous = [];

        foreach (Route::query()->select('id', 'route_no', 'name', 'start_time', 'meta_data')->orderBy('id')->cursor() as $route) {
            $candidates = $byRoute[(string) $route->route_no] ?? [];
            if (! $candidates) {
                $notInFiles[] = $route;
                continue;
            }
            if (count($candidates) > 1) {
                $start = substr((string) $route->start_time, 0, 5);
                $candidates = array_filter($candidates, fn ($times) => in_array($start, $times, true));
                if (count($candidates) !== 1) {
                    $ambiguous[] = $route;
                    continue;
                }
            }
            $key = array_key_first($candidates);
            $counts[$key]++;
            $siteId = $sites[$key]?->id;
            if ($siteId !== null && $route->depotSiteId() !== $siteId) {
                $changes[] = [$route, $siteId];
            }
        }

        $this->table(['Depot', 'Depot site', 'Phone', 'Routes'], collect(self::DEPOTS)->map(fn ($d, $key) => [
            $d['town'],
            $sites[$key] ? "#{$sites[$key]->id} " . $sites[$key]->getRawOriginal('name') : 'to be made: ' . $this->depotName($d),
            ($sites[$key]?->phone ?: null) ?? (isset($d['phone']) ? "to be set: {$d['phone']}" : '-'),
            $counts[$key],
        ])->values()->all());
        $this->line('Routes in no depot file (left alone): ' . count($notInFiles));
        $this->listSome($notInFiles);
        $this->line('Route numbers in two depots at the same time (left alone): ' . count($ambiguous));
        $this->listSome($ambiguous);

        if (! $force) {
            $this->info('Nothing written. Run again with --force to make the depot sites and link the routes.');

            return self::SUCCESS;
        }

        $phones = 0;
        DB::transaction(function () use ($changes, $sites, &$phones) {
            foreach ($changes as [$route, $siteId]) {
                $meta = $route->meta();
                $meta['depot_site_id'] = $siteId;
                $route->forceFill(['meta_data' => $meta])->save();
            }
            foreach (self::DEPOTS as $key => $depot) {
                $site = $sites[$key] ?? null;
                if ($site && empty($site->phone) && ! empty($depot['phone'])) {
                    $site->forceFill(['phone' => $depot['phone']])->save();
                    $phones++;
                }
            }
        });
        $this->info('Routes linked: ' . count($changes) . ' (the rest already were).');
        $this->info("Depot phones set: {$phones} (a phone already entered is kept).");

        return self::SUCCESS;
    }

    /** route_no => departure times (HH:MM) in one depot file. */
    private function departures(string $file): array
    {
        $out = [];
        $f = fopen($file, 'r');
        $head = fgetcsv($f, null, ',', '"', '\\');
        $head[0] = preg_replace('/^\xEF\xBB\xBF/', '', $head[0]);
        $no = array_search('Route No', $head, true);
        $dep = array_search('Departure_Time', $head, true);
        while (($row = fgetcsv($f, null, ',', '"', '\\')) !== false) {
            $n = trim((string) ($row[$no] ?? ''));
            if ($n === '') {
                continue;
            }
            $time = $this->hhmm($row[$dep] ?? '');
            $out[$n] ??= [];
            if ($time !== null && ! in_array($time, $out[$n], true)) {
                $out[$n][] = $time;
            }
        }
        fclose($f);

        return $out;
    }

    private function hhmm(string $value): ?string
    {
        return preg_match('/^(\d{1,2}):(\d{2})/', trim($value), $m)
            ? sprintf('%02d:%02d', $m[1], $m[2])
            : null;
    }

    private function depotName(array $depot): string
    {
        return $depot['site'] ?? "{$depot['town']} ST Depot";
    }

    /**
     * The depot's site; with --force a missing one is made. Null when it is
     * still to be made (report only), false when its town cannot be found.
     */
    private function depotSite(array $depot, bool $force): Site|false|null
    {
        $name = $this->depotName($depot);
        $site = Site::where('name', $name)->orderBy('id')->first();
        if ($site) {
            return $site;
        }

        $town = Site::where('name', $depot['town'])
            ->whereHas('categories', fn ($q) => $q->whereIn('code', Site::TOWN_CATEGORY_CODES))
            ->orderBy('id')
            ->first()
            ?? Site::where('name', $depot['town'])->whereNull('bus_stop_type')->orderBy('id')->first();
        if (! $town) {
            $this->error("No site for the town {$depot['town']}, so its depot cannot be placed.");

            return false;
        }
        if (! $force) {
            return null;
        }

        $category = Category::where('code', 'msrtc')->first();
        $site = new Site;
        $site->forceFill([
            'name' => $name,
            'mr_name' => $depot['mr'],
            'parent_id' => $town->id,
            // Placed at the town until someone pins the stand itself.
            'latitude' => $town->latitude,
            'longitude' => $town->longitude,
            'status' => true,
            'submission_status' => 'approved',
        ])->save();
        if ($category) {
            $site->categories()->syncWithoutDetaching([$category->id]);
        }
        $this->line("Made depot site #{$site->id} {$name} under {$depot['town']} (#{$town->id}).");

        return $site;
    }

    private function listSome(array $routes): void
    {
        foreach (array_slice($routes, 0, 8) as $r) {
            $this->line("  #{$r->id} route {$r->route_no} {$r->name} at " . substr((string) $r->start_time, 0, 5));
        }
        if (count($routes) > 8) {
            $this->line('  … and ' . (count($routes) - 8) . ' more');
        }
    }
}
