<?php

namespace App\Console\Commands;

use App\Services\Community\PlaceNameMatcher;
use App\Services\Geo\BoundaryMap;
use App\Services\Geo\SiteAreas;
use Illuminate\Console\Command;

/**
 * Check every site's map position against Sindhudurg's taluka boundaries and
 * write what looks wrong to a spreadsheet (CSV). Reads only; changes nothing.
 *
 * A site's own taluka is the one it hangs under (parent_id, up through its
 * village). Its position is then checked:
 *
 *   in_sea            outside the district, out to the west of the coast
 *   outside_district  outside the district to the north, east or south
 *   shoreline         just off the boundary line (under 0.4 km) — a beach
 *                     or a jetty drawn on the water's edge; usually fine
 *   wrong_taluka      inside another taluka, more than 1.5 km from its own
 *   taluka_border     inside the next taluka but within 1.5 km of its own;
 *                     border villages, worth a look only
 *   swapped           latitude and longitude the wrong way round
 *   shared_point      three or more sites on exactly the same point — a
 *                     placeholder someone filled in
 *   at_taluka_centre  on its taluka's own point, not on the place
 *   far_from_village  more than 8 km from the village it belongs to
 *   no_location       no position at all
 *
 * MSRTC stops are marked (with how many routes use them), and so are sites
 * that share a name with another, so a later fix never merges or renames a
 * stop the bus routes rely on.
 *
 * Boundaries: database/data/geo/sindhudurg-talukas.geojson, from
 * OpenStreetMap (© OpenStreetMap contributors, ODbL).
 */
class AuditSiteLocations extends Command
{
    protected $signature = 'sites:audit-locations
        {--out= : Where to write the CSV (default storage/app/audits/site-locations-<date>.csv)}';

    protected $description = 'Report sites whose map position is missing, in the sea, or in the wrong taluka (read-only)';

    private const DISTRICT = 'Sindhudurg district';

    private const SHORELINE_KM = 0.4;

    private const BORDER_KM = 1.5;

    private const FAR_FROM_VILLAGE_KM = 8.0;

    private const SEVERITY = [
        'in_sea'           => 3,
        'outside_district' => 3,
        'wrong_taluka'     => 3,
        'swapped'          => 3,
        'shared_point'     => 2,
        'at_taluka_centre' => 2,
        'far_from_village' => 2,
        'no_location'      => 2,
        'taluka_border'    => 1,
        'shoreline'        => 1,
    ];

    public function handle(): int
    {
        $map         = BoundaryMap::fromFile(database_path('data/geo/sindhudurg-talukas.geojson'));
        $talukaNames = array_values(array_filter($map->names(), fn ($n) => $n !== self::DISTRICT));

        $areas      = new SiteAreas($talukaNames, app(PlaceNameMatcher::class));
        $sites      = $areas->sites;
        $talukaIds  = $areas->talukaIds;
        $categories = $areas->categories;
        $routeUse   = $areas->routeUse;
        $twins    = $this->sameNames($sites);
        $shared   = $this->sharedPoints($sites);

        $rows   = [];
        $counts = [];

        foreach ($sites as $site) {
            [$ourTaluka, $village] = $areas->place($site);
            $flags = [];
            $found = null;
            $edge  = null;

            $lat = is_numeric($site->latitude) ? (float) $site->latitude : 0.0;
            $lng = is_numeric($site->longitude) ? (float) $site->longitude : 0.0;

            if ($lat == 0.0 || $lng == 0.0) {
                $flags[] = 'no_location';
            } elseif ($lat > 70 && $lng < 30) {
                $flags[] = 'swapped';
            } else {
                if ($map->contains(self::DISTRICT, $lat, $lng)) {
                    $found = $map->areaAt($lat, $lng, $talukaNames);
                } else {
                    $edge = $map->kmToEdge(self::DISTRICT, $lat, $lng);
                    $flags[] = match (true) {
                        $edge !== null && $edge <= self::SHORELINE_KM => 'shoreline',
                        $map->westOf(self::DISTRICT, $lat, $lng)      => 'in_sea',
                        default                                       => 'outside_district',
                    };
                }

                if ($ourTaluka && $found && $found !== $ourTaluka) {
                    $flags[] = ($map->kmToEdge($ourTaluka, $lat, $lng) ?? INF) <= self::BORDER_KM
                        ? 'taluka_border'
                        : 'wrong_taluka';
                }

                if (($shared[$this->pointKey($lat, $lng)] ?? 0) >= 3) {
                    $flags[] = 'shared_point';
                }

                $taluka = $ourTaluka ? $sites[array_search($ourTaluka, $talukaIds, true)] ?? null : null;
                if ($taluka && $taluka->id !== $site->id && is_numeric($taluka->latitude)
                    && BoundaryMap::km($lat, $lng, (float) $taluka->latitude, (float) $taluka->longitude) < 0.05) {
                    $flags[] = 'at_taluka_centre';
                }

                if ($village && is_numeric($village->latitude) && (float) $village->latitude != 0.0
                    && BoundaryMap::km($lat, $lng, (float) $village->latitude, (float) $village->longitude) > self::FAR_FROM_VILLAGE_KM) {
                    $flags[] = 'far_from_village';
                }
            }

            foreach ($flags as $flag) {
                $counts[$flag] = ($counts[$flag] ?? 0) + 1;
            }

            $severity = max(array_map(fn ($f) => self::SEVERITY[$f], $flags) ?: [0]);
            $routes   = $routeUse[$site->id] ?? 0;

            $rows[] = [
                'severity'        => ['', 'low', 'medium', 'high'][$severity],
                'flags'           => implode(' ', $flags),
                'id'              => $site->id,
                'name'            => $site->name,
                'mr_name'         => $site->mr_name,
                'categories'      => $categories[$site->id] ?? '',
                'our_taluka'      => $ourTaluka ?? '',
                'village'         => $village->name ?? '',
                'msrtc_stop'      => ($routes > 0 || $site->bus_stop_type) ? 'yes' : '',
                'routes_using'    => $routes ?: '',
                'latitude'        => $lat ?: '',
                'longitude'       => $lng ?: '',
                'found_in_taluka' => $found ?? '',
                'km_off_district' => $edge !== null ? round($edge, 2) : '',
                'same_name_ids'   => implode(' ', array_diff($twins[$this->nameKey($site->name)] ?? [], [$site->id])),
                'map_link'        => $lat ? "https://www.google.com/maps?q={$lat},{$lng}" : '',
                '_sort'           => $severity,
            ];
        }

        usort($rows, fn ($a, $b) => [$b['_sort'], $a['flags'], $a['name']] <=> [$a['_sort'], $b['flags'], $b['name']]);

        $path = $this->option('out') ?: storage_path('app/audits/site-locations-' . now()->format('Y-m-d') . '.csv');
        $this->write($path, $rows);

        $this->summary($rows, $counts, count($talukaIds));
        $this->info("Written: {$path}");

        return self::SUCCESS;
    }

    /** @return array<string, int[]> normalised name => site ids */
    private function sameNames($sites): array
    {
        $groups = [];
        foreach ($sites as $site) {
            $groups[$this->nameKey($site->name)][] = $site->id;
        }

        return array_filter($groups, fn ($ids) => count($ids) > 1);
    }

    /** @return array<string, int> point => sites on it */
    private function sharedPoints($sites): array
    {
        $points = [];
        foreach ($sites as $site) {
            if (is_numeric($site->latitude) && (float) $site->latitude != 0.0) {
                $key          = $this->pointKey((float) $site->latitude, (float) $site->longitude);
                $points[$key] = ($points[$key] ?? 0) + 1;
            }
        }

        return $points;
    }

    private function pointKey(float $lat, float $lng): string
    {
        return round($lat, 5) . ',' . round($lng, 5);
    }

    private function nameKey(?string $name): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower((string) $name));
    }

    private function write(string $path, array $rows): void
    {
        @mkdir(dirname($path), 0775, true);
        $out = fopen($path, 'w');
        // A byte-order mark, so Excel reads the Marathi names as UTF-8.
        fwrite($out, "\xEF\xBB\xBF");
        $header = array_values(array_filter(array_keys($rows[0] ?? []), fn ($k) => $k !== '_sort'));
        fputcsv($out, $header);
        foreach ($rows as $row) {
            unset($row['_sort']);
            fputcsv($out, array_values($row));
        }
        fclose($out);
    }

    private function summary(array $rows, array $counts, int $talukas): void
    {
        $this->line("Sites checked: " . count($rows) . " (talukas found: {$talukas})");

        $bySeverity = array_count_values(array_column($rows, 'severity'));
        $this->line(sprintf(
            'High: %d   Medium: %d   Low: %d   No issue: %d',
            $bySeverity['high'] ?? 0,
            $bySeverity['medium'] ?? 0,
            $bySeverity['low'] ?? 0,
            $bySeverity[''] ?? 0,
        ));

        $table = [];
        foreach (array_keys(self::SEVERITY) as $flag) {
            if (! isset($counts[$flag])) {
                continue;
            }
            $stops = count(array_filter($rows, fn ($r) => $r['msrtc_stop'] === 'yes' && in_array($flag, explode(' ', $r['flags']), true)));
            $table[] = [$flag, $counts[$flag], $stops, $counts[$flag] - $stops];
        }
        $this->table(['Flag', 'Sites', 'MSRTC stops', 'Other places'], $table);
    }
}
