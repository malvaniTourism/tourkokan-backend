<?php

namespace App\Console\Commands;

use App\Services\Community\PlaceNameMatcher;
use App\Services\Geo\BoundaryMap;
use App\Services\Geo\GooglePlaces;
use App\Services\Geo\SiteAreas;
use App\Services\Geo\SiteGoogleMatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Find each site on Google and write a review sheet. Changes no site.
 *
 * One Text Search per site (Places API, Text Search Pro), limited to the
 * site's taluka — or the district, for a site whose taluka is unknown — and
 * judged by SiteGoogleMatcher: "auto" rows are pre-accepted, "review" rows
 * say why they were not, "none" found nothing in the district. The sheet goes
 * to sites:google-apply once a person has gone through it.
 *
 * Google's answers are kept on disk (storage/app/google-places/search) for
 * REUSE_DAYS, so running this again — after a fix, for more sites — asks
 * Google only for sites it has not asked about recently. They are deleted
 * after that: Google's terms allow keeping its positions for 30 days.
 *
 * Skipped: the district itself, sites owned by a user (businesses and shared
 * places, whose owners set their own pins), and sites already matched (use
 * --again to ask for those too).
 *
 * --count: how many requests a run would make, without making any.
 */
class GoogleMatchSites extends Command
{
    protected $signature = 'sites:google-match
        {--ids= : Only these site ids, comma separated}
        {--limit= : At most this many sites}
        {--only=all : all, places or stops}
        {--again : Also sites that already have a Google place}
        {--count : Only count the Google requests a run would make}
        {--out= : Where to write the sheet (default storage/app/audits/google-match-<date>.csv)}';

    protected $description = 'Find sites on Google Places and write a review sheet of their positions (changes no site)';

    private const REUSE_DAYS = 25;

    public function handle(GooglePlaces $google, PlaceNameMatcher $names): int
    {
        $map     = BoundaryMap::fromFile(database_path('data/geo/sindhudurg-talukas.geojson'));
        $talukas = array_values(array_filter($map->names(), fn ($n) => $n !== SiteGoogleMatcher::DISTRICT));
        $areas   = new SiteAreas($talukas, $names);
        $matcher = new SiteGoogleMatcher($map, $names);
        $cache   = storage_path('app/google-places/search');

        $this->forgetOldAnswers($cache);

        $sites = $this->sitesToMatch($areas);
        $asks  = $sites->filter(fn ($s) => $this->answerOnDisk($cache, $s->id) === null)->count();

        $this->line("Sites to match: {$sites->count()}   Google requests needed: {$asks} (the rest are answered from the last {$this->reuseDays()} days)");

        if ($this->option('count')) {
            return self::SUCCESS;
        }

        if ($asks > 0 && ! $google->configured()) {
            $this->error('GOOGLE_PLACES_KEY is not set; nothing can be asked.');

            return self::FAILURE;
        }

        File::ensureDirectoryExists($cache);
        $rows = [];
        $bar  = $this->output->createProgressBar($sites->count());

        foreach ($sites as $site) {
            [$treeTaluka, $village] = $areas->place($site);
            $taluka = $areas->talukaOf($site);
            $info   = [
                'name'         => (string) $site->name,
                'mr_name'      => $site->mr_name,
                'taluka'       => $taluka,
                'village'      => $areas->isVillage($site),
                'village_name' => $village->name ?? null,
                'stop'         => $areas->isStop($site),
                'office'       => in_array('grampanchayat', $areas->codes($site), true),
            ];

            $query  = $matcher->query($info);
            $places = $this->answerOnDisk($cache, $site->id);

            if ($places === null) {
                $box    = $map->box($taluka ?? SiteGoogleMatcher::DISTRICT, 0.03);
                $places = $google->search($query, $box);

                if ($places === null) {
                    $bar->clear();
                    $this->warn("Google could not be asked for #{$site->id} {$site->name}; stopping. The sheet has what was found so far.");
                    break;
                }

                File::put("{$cache}/{$site->id}.json", json_encode(['at' => now()->toIso8601String(), 'query' => $query, 'places' => $places]));
            }

            $rows[] = $this->row($site, $info, $treeTaluka, $areas, $matcher->decide($info, $places), $query);
            $bar->advance();
        }

        $bar->finish();
        $this->newLine();

        $rows = $this->oneSitePerPlace($rows, $matcher);

        $path = $this->option('out') ?: storage_path('app/audits/google-match-' . now()->format('Y-m-d') . '.csv');
        $this->write($path, $rows);

        $decisions = array_count_values(array_column($rows, 'decision'));
        $this->table(['Decision', 'Sites'], collect(['auto', 'review', 'none'])->map(fn ($d) => [$d, $decisions[$d] ?? 0])->all());
        $this->info("Written: {$path}");
        $this->line('Go through the review rows (set accept to yes or no), then: php artisan sites:google-apply ' . $path);

        return self::SUCCESS;
    }

    /**
     * One Google place answering for several of our sites with different
     * names ("Vetal", "Vetal Stop" and "Wetal Mandir" all as "Vetal
     * Bambarde") is at most one of them: none is taken without a person.
     * Sites that share a name (a village and its stop) may share a place.
     */
    private function oneSitePerPlace(array $rows, SiteGoogleMatcher $matcher): array
    {
        $byPlace = [];
        foreach ($rows as $i => $row) {
            if ($row['decision'] === 'auto') {
                $byPlace[$row['google_place_id']][] = $i;
            }
        }

        foreach ($byPlace as $indexes) {
            $distinct = array_unique(array_map(fn ($i) => $matcher->nameKey((string) $rows[$i]['name']), $indexes));
            if (count($distinct) > 1) {
                foreach ($indexes as $i) {
                    $rows[$i]['decision'] = 'review';
                    $rows[$i]['accept']   = '';
                    $rows[$i]['reasons']  = trim($rows[$i]['reasons'] . ' shared_google_place');
                }
            }
        }

        return $rows;
    }

    private function sitesToMatch(SiteAreas $areas)
    {
        $ids  = array_filter(array_map('intval', explode(',', (string) $this->option('ids'))));
        $only = $this->option('only');

        $sites = $areas->sites->filter(function ($site) use ($areas, $ids, $only) {
            if ($ids) {
                return in_array($site->id, $ids, true);
            }
            if ($site->user_id !== null || ($site->name === 'Sindhudurg' && $site->parent_id === null)) {
                return false;
            }
            if (array_intersect($areas->codes($site), ['country', 'state', 'district'])) {
                return false;
            }
            if (! $this->option('again') && ! empty($areas->meta($site)['google']['place_id'])) {
                return false;
            }
            $stop = $areas->isStop($site);

            return $only === 'stops' ? $stop : ($only === 'places' ? ! $stop : true);
        })->values();

        return $this->option('limit') ? $sites->take((int) $this->option('limit')) : $sites;
    }

    private function row(object $site, array $info, ?string $treeTaluka, SiteAreas $areas, array $match, string $query): array
    {
        $candidate = $match['candidate'];
        $lat       = is_numeric($site->latitude) && (float) $site->latitude != 0.0 ? (float) $site->latitude : null;
        $lng       = $lat !== null ? (float) $site->longitude : null;
        $moved     = $candidate && $lat !== null ? round(BoundaryMap::km($lat, $lng, $candidate['lat'], $candidate['lng']), 2) : '';
        $alias     = $candidate && $match['decision'] !== 'none'
            && mb_strtolower(trim($candidate['name'])) !== mb_strtolower(trim((string) $site->name))
            ? $candidate['name'] : '';

        return [
            'accept'           => $match['decision'] === 'auto' ? 'yes' : '',
            'decision'         => $match['decision'],
            'reasons'          => implode(' ', $match['reasons']),
            'id'               => $site->id,
            'name'             => $site->name,
            'mr_name'          => $site->mr_name,
            'categories'       => $areas->categories[$site->id] ?? '',
            'taluka'           => $info['taluka'] ?? '',
            'taluka_from'      => $treeTaluka ? 'tree' : ($info['taluka'] ? 'same_name' : ''),
            'msrtc_stop'       => $info['stop'] ? 'yes' : '',
            'routes_using'     => $areas->routeUse[$site->id] ?? '',
            'current_lat'      => $lat ?? '',
            'current_lng'      => $lng ?? '',
            'google_name'      => $candidate['name'] ?? '',
            'google_place_id'  => $candidate['place_id'] ?? '',
            'google_lat'       => $candidate['lat'] ?? '',
            'google_lng'       => $candidate['lng'] ?? '',
            'google_taluka'    => $match['taluka'] ?? '',
            'google_types'     => isset($candidate['types']) ? implode(' ', array_slice($candidate['types'], 0, 4)) : '',
            'google_address'   => $candidate['address'] ?? '',
            'moved_km'         => $moved,
            'alias_to_add'     => $alias,
            'searched_for'     => $query,
            'current_link'     => $lat !== null ? "https://www.google.com/maps?q={$lat},{$lng}" : '',
            'google_link'      => isset($candidate['place_id']) ? 'https://www.google.com/maps/place/?q=place_id:' . $candidate['place_id'] : '',
        ];
    }

    /** Google's answer for a site from the last REUSE_DAYS, or null. */
    private function answerOnDisk(string $dir, int $siteId): ?array
    {
        $file = "{$dir}/{$siteId}.json";

        if (! is_file($file) || filemtime($file) < now()->subDays($this->reuseDays())->getTimestamp()) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data['places'] ?? null) ? $data['places'] : null;
    }

    private function forgetOldAnswers(string $dir): void
    {
        foreach (glob("{$dir}/*.json") ?: [] as $file) {
            if (filemtime($file) < now()->subDays($this->reuseDays())->getTimestamp()) {
                @unlink($file);
            }
        }
    }

    private function reuseDays(): int
    {
        return min(self::REUSE_DAYS, (int) config('services.google_places.refresh_days', self::REUSE_DAYS));
    }

    private function write(string $path, array $rows): void
    {
        File::ensureDirectoryExists(dirname($path));
        $out = fopen($path, 'w');
        fwrite($out, "\xEF\xBB\xBF");
        if ($rows) {
            fputcsv($out, array_keys($rows[0]));
            usort($rows, fn ($a, $b) => [array_search($a['decision'], ['review', 'auto', 'none']), $a['name']]
                <=> [array_search($b['decision'], ['review', 'auto', 'none']), $b['name']]);
            foreach ($rows as $row) {
                fputcsv($out, array_values($row));
            }
        }
        fclose($out);
    }
}
