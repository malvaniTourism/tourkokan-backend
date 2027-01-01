<?php

namespace App\Console\Commands;

use App\Models\Address;
use App\Models\Category;
use App\Models\Site;
use App\Services\Geo\BoundaryMap;
use App\Services\Geo\GooglePlaces;
use App\Services\Geo\SiteGooglePosition;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Fill the app's Emergency screen with Sindhudurg's official emergency
 * contacts: police stations and the control room, government hospitals and
 * primary health centres, ambulances, blood banks, fire brigades, the
 * district and tahsil disaster control rooms, and the coast guard.
 *
 * Source: database/data/emergency/sindhudurg.csv, copied from the "important
 * telephone numbers" annexure of the Sindhudurg District Disaster Management
 * Plan (sindhudurg.nic.in, August 2026). Each row becomes a live site under
 * its emergency sub-category and its taluka, with the phone on the site and
 * on its address.
 *
 * Safe to run again: rows are matched by their key (meta_data.emergency_key),
 * so a re-run updates names and numbers and never duplicates. It never turns
 * a site back on that an admin switched off, and never moves a site an admin
 * placed by hand.
 *
 * --locate asks Google Places where each contact without a position is (one
 * Text Search Pro call each, inside the month's free calls; GoogleQuota),
 * and keeps a result only when Google calls it the right kind of place. Kept
 * positions are refreshed every 30 days by sites:google-refresh.
 */
class ImportEmergencyContacts extends Command
{
    protected $signature = 'sites:import-emergency
        {--locate : Ask Google Places for the map position of contacts that have none}
        {--dry-run : Show what would change without writing anything}';

    protected $description = "Load Sindhudurg's official emergency contacts into the app's Emergency screen";

    public const SOURCE = 'data/emergency/sindhudurg.csv';

    public const SOURCE_NOTE = 'Sindhudurg District Disaster Management Plan, important telephone numbers annexure (sindhudurg.nic.in, Aug 2026)';

    private const DISTRICT = 'Sindhudurg';

    private const DISTRICT_AREA = 'Sindhudurg district';

    /** Sub-categories this file fills, with the names used if one is missing. */
    public const TYPES = [
        'police_station' => ['Police Station', 'पोलिस ठाणे'],
        'hospital'       => ['Hospital', 'रुग्णालय'],
        'ambulance'      => ['Ambulance', 'रुग्णवाहिका'],
        'blood_bank'     => ['Blood Bank', 'रक्तपेढी'],
        'fire_brigade'   => ['Fire Brigade', 'अग्निशमन दल'],
        'disaster'       => ['Disaster Management Office', 'आपत्ती व्यवस्थापन कार्यालय'],
        'rescue'         => ['Rescue Services', 'बचाव सेवा'],
    ];

    /** Google place types that count as a match for each kind of contact. */
    private const GOOGLE_TYPES = [
        'police_station' => ['police'],
        'hospital'       => ['hospital', 'doctor', 'medical_clinic', 'health'],
        'ambulance'      => ['hospital', 'health'],
        'blood_bank'     => ['hospital', 'health'],
        'fire_brigade'   => ['fire_station'],
        'disaster'       => ['local_government_office', 'city_hall', 'courthouse', 'government_office'],
        'rescue'         => [],
    ];

    public function handle(GooglePlaces $google, SiteGooglePosition $positions): int
    {
        $rows = $this->readRows(database_path(self::SOURCE));
        if ($rows === null) {
            return self::FAILURE;
        }

        $emergency = Category::where('code', 'emergency')->whereNull('parent_id')->first();
        if (! $emergency) {
            $this->error('The emergency category is missing; run the category seeder first.');
            return self::FAILURE;
        }

        $district = Site::where('name', self::DISTRICT)->whereNull('parent_id')->first();
        if (! $district) {
            $this->error('The Sindhudurg district site is missing.');
            return self::FAILURE;
        }

        $talukas = Site::where('parent_id', $district->id)
            ->whereIn('name', array_unique(array_column($rows, 'taluka')))
            ->pluck('id', 'name')
            ->all();

        $dryRun = (bool) $this->option('dry-run');
        $locate = (bool) $this->option('locate') && ! $dryRun;
        if ($locate && ! $google->configured()) {
            $this->warn('No Google Places key is set, so nothing will be located.');
            $locate = false;
        }
        $map = $locate ? BoundaryMap::fromFile(database_path('data/geo/sindhudurg-talukas.geojson')) : null;

        $tally = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'located' => 0, 'not_located' => 0];
        $perType = [];
        $notLocated = [];

        DB::beginTransaction();

        try {
            $subCategories = $this->subCategories($emergency);

            foreach ($rows as $row) {
                $parentId = $row['taluka'] === self::DISTRICT ? $district->id : ($talukas[$row['taluka']] ?? null);
                if ($parentId === null) {
                    $this->warn("Skipped {$row['key']}: no taluka site named {$row['taluka']}.");
                    continue;
                }

                [$site, $change] = $this->upsert($row, $parentId);
                $tally[$change]++;
                $perType[$row['type']] = ($perType[$row['type']] ?? 0) + 1;

                $site->categories()->syncWithoutDetaching([$subCategories[$row['type']]]);
                $this->keepAddress($site, $row);

                if ($locate && ! $this->hasPosition($site)) {
                    if ($this->locate($google, $positions, $map, $site, $row)) {
                        $tally['located']++;
                    } else {
                        $tally['not_located']++;
                        $notLocated[] = $row['name'];
                    }
                }
            }

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->table(['Result', 'Contacts'], collect($tally)
            ->when(! $locate, fn ($t) => $t->except(['located', 'not_located']))
            ->map(fn ($n, $k) => [str_replace('_', ' ', $k), $n])
            ->values()
            ->all());
        $this->table(['Type', 'Contacts'], collect($perType)->map(fn ($n, $k) => [$k, $n])->values()->all());

        if ($notLocated !== []) {
            $this->line('Not located (no matching place on Google): ' . implode('; ', $notLocated));
        }
        if ($dryRun) {
            $this->info('Dry run: nothing was written.');
        }

        return self::SUCCESS;
    }

    /** @return array<int, array<string, string>>|null */
    private function readRows(string $path): ?array
    {
        if (! is_readable($path)) {
            $this->error("Cannot read {$path}.");
            return null;
        }

        $handle = fopen($path, 'r');
        $header = fgetcsv($handle, escape: '');
        $rows = [];
        while (($values = fgetcsv($handle, escape: '')) !== false) {
            if ($values === [null]) {
                continue;
            }
            $row = array_map('trim', array_combine($header, array_pad($values, count($header), '')));
            if (! isset(self::TYPES[$row['type']])) {
                $this->warn("Skipped {$row['key']}: unknown type {$row['type']}.");
                continue;
            }
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    /** @return array<string, int> sub-category id by code, creating any that are missing */
    private function subCategories(Category $emergency): array
    {
        $ids = [];
        foreach (self::TYPES as $code => [$name, $mrName]) {
            $ids[$code] = Category::firstOrCreate(
                ['code' => $code, 'parent_id' => $emergency->id],
                ['name' => $name, 'mr_name' => $mrName, 'status' => true],
            )->id;
        }

        return $ids;
    }

    /** @return array{0: Site, 1: string} the site and created|updated|unchanged */
    private function upsert(array $row, int $parentId): array
    {
        $phone2 = $row['phone2'] !== '' ? $row['phone2'] : null;
        $fields = [
            'name'      => $row['name'],
            'mr_name'   => $row['mr_name'] !== '' ? $row['mr_name'] : null,
            'phone'     => $row['phone'],
            'parent_id' => $parentId,
        ];

        $site = Site::where('meta_data->emergency_key', $row['key'])->first();

        if (! $site) {
            // forceFill: mr_name is not mass assignable, and every value here is ours.
            $site = (new Site)->forceFill($fields + [
                'description'       => $this->description($row),
                'mr_description'    => '',
                'status'            => true,
                'submission_status' => 'approved',
            ]);
            $site->meta_data = array_filter([
                'emergency_key'    => $row['key'],
                'emergency_source' => self::SOURCE_NOTE,
                'phone2'           => $phone2,
            ]);
            $site->save();

            return [$site, 'created'];
        }

        $meta = is_array($site->meta_data) ? $site->meta_data : [];
        $meta['emergency_source'] = self::SOURCE_NOTE;
        if ($phone2 === null) {
            unset($meta['phone2']);
        } else {
            $meta['phone2'] = $phone2;
        }

        $site->forceFill($fields);
        $site->meta_data = $meta;
        if (! $site->isDirty()) {
            return [$site, 'unchanged'];
        }
        $site->description = $this->description($row);
        $site->save();

        return [$site, 'updated'];
    }

    private function description(array $row): string
    {
        $phones = implode(' / ', array_filter([$row['phone'], $row['phone2']]));
        $where = $row['taluka'] === self::DISTRICT ? 'Sindhudurg district' : "{$row['taluka']} taluka, Sindhudurg";

        return "{$row['name']}, {$where}. Phone {$phones}.";
    }

    /** One address row carrying the phone, which older app versions read. */
    private function keepAddress(Site $site, array $row): void
    {
        $address = $site->address()->latest('id')->first() ?? new Address([
            'addressable_type' => $site->getMorphClass(),
            'addressable_id'   => $site->id,
        ]);

        $address->fill([
            'address1' => $row['address'] !== '' ? $row['address'] : null,
            'city'     => $row['taluka'] === self::DISTRICT ? null : $row['taluka'],
            'district' => self::DISTRICT,
            'state'    => 'Maharashtra',
            'country'  => 'India',
        ]);
        $address->phone = $row['phone'];

        if (! $address->exists || $address->isDirty()) {
            $address->save();
        }
    }

    private function hasPosition(Site $site): bool
    {
        return is_numeric($site->latitude) && (float) $site->latitude != 0.0;
    }

    private function locate(GooglePlaces $google, SiteGooglePosition $positions, BoundaryMap $map, Site $site, array $row): bool
    {
        $area = $row['taluka'] === self::DISTRICT ? self::DISTRICT_AREA : $row['taluka'];
        $box = $map->box($area, 0.02) ?? $map->box(self::DISTRICT_AREA, 0.02);
        $wanted = self::GOOGLE_TYPES[$row['type']];
        if ($box === null || $wanted === []) {
            return false;
        }

        $places = $google->search("{$row['name']}, Sindhudurg", $box, 3) ?? [];
        foreach ($places as $place) {
            if (array_intersect($wanted, $place['types']) !== []) {
                $positions->accept($site, $place['place_id'], $place['name'], $place['lat'], $place['lng']);
                return true;
            }
        }

        return false;
    }
}
