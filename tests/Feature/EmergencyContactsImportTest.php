<?php

namespace Tests\Feature;

use App\Console\Commands\ImportEmergencyContacts;
use App\Models\Category;
use App\Models\Site;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\ApiTestCase;

/**
 * The Emergency screen's contacts: sites:import-emergency loads Sindhudurg's
 * official numbers (database/data/emergency/sindhudurg.csv) as live sites
 * under the emergency sub-categories, and listcategories hands the app the
 * phone and town it needs to call from the list.
 */
class EmergencyContactsImportTest extends ApiTestCase
{
    private const TALUKAS = ['Devgad', 'Vaibhavwadi', 'Kankavli', 'Kudal', 'Sawantwadi', 'Malvan', 'Vengurla', 'Dodamarg'];

    private Category $emergency;

    private Site $district;

    /** @var array<string, Site> */
    private array $talukas = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->emergency = Category::firstOrCreate(['code' => 'emergency'], ['name' => 'Emergency', 'icon' => '', 'status' => true]);
        // Only some sub-categories exist, as on a server seeded long ago: the rest are made.
        Category::firstOrCreate(['code' => 'hospital', 'parent_id' => $this->emergency->id], ['name' => 'Hospital', 'icon' => '', 'status' => true]);
        Category::firstOrCreate(['code' => 'police_station', 'parent_id' => $this->emergency->id], ['name' => 'Police Station', 'icon' => '', 'status' => true]);

        $city = Category::firstOrCreate(['code' => 'city'], ['name' => 'City', 'icon' => '', 'status' => true]);
        $this->district = $this->site('Sindhudurg', null);
        foreach (self::TALUKAS as $name) {
            $this->talukas[$name] = $this->site($name, $this->district->id);
            $this->talukas[$name]->categories()->attach($city->id);
        }
    }

    private function site(string $name, ?int $parent): Site
    {
        $site = (new Site)->forceFill([
            'name' => $name, 'description' => 'A Kokan place used for testing purposes.', 'mr_description' => '',
            'status' => true, 'parent_id' => $parent,
        ]);
        $site->save();

        return $site;
    }

    private function contact(string $key): ?Site
    {
        return Site::where('meta_data->emergency_key', $key)->first();
    }

    private function fileRows(): int
    {
        return count(file(database_path(ImportEmergencyContacts::SOURCE), FILE_SKIP_EMPTY_LINES)) - 1;
    }

    public function test_it_loads_every_official_contact_as_a_live_site_under_its_type_and_taluka(): void
    {
        $this->artisan('sites:import-emergency')->assertSuccessful();

        $this->assertSame($this->fileRows(), Site::whereNotNull('meta_data->emergency_key')->count());

        $kudal = $this->contact('police-kudal');
        $this->assertSame('Kudal Police Station', $kudal->getRawOriginal('name'));
        $this->assertSame('कुडाळ पोलीस ठाणे', $kudal->getRawOriginal('mr_name'));
        $this->assertSame('02362-222533', $kudal->phone);
        $this->assertSame($this->talukas['Kudal']->id, $kudal->parent_id);
        $this->assertTrue((bool) $kudal->status);
        $this->assertSame('approved', $kudal->submission_status);
        $this->assertSame(['police_station'], $kudal->categories()->pluck('code')->all());
        // Older app versions read the number off the address.
        $this->assertSame('02362-222533', $kudal->address()->first()->phone);

        $hospital = $this->contact('hospital-district-oras');
        $this->assertSame($this->district->id, $hospital->parent_id, 'district-level contacts hang under the district');
        $this->assertSame('02362-228654', $hospital->meta_data['phone2']);

        // Sub-categories the server lacked were made under emergency.
        foreach (array_keys(ImportEmergencyContacts::TYPES) as $code) {
            $this->assertTrue(Category::where('code', $code)->where('parent_id', $this->emergency->id)->exists(), $code);
        }
        $this->assertSame(1, Category::where('code', 'hospital')->count(), 'an existing sub-category is reused');
    }

    public function test_running_it_again_updates_numbers_but_never_duplicates_or_reopens_a_closed_contact(): void
    {
        $this->artisan('sites:import-emergency')->assertSuccessful();

        $malvan = $this->contact('police-malvan');
        $malvan->forceFill(['phone' => '0000', 'status' => false])->save();

        $this->artisan('sites:import-emergency')
            ->expectsTable(['Result', 'Contacts'], [['created', 0], ['updated', 1], ['unchanged', $this->fileRows() - 1]])
            ->assertSuccessful();

        $malvan->refresh();
        $this->assertSame('02365-253533', $malvan->phone, 'the official number comes back');
        $this->assertFalse((bool) $malvan->status, 'a contact an admin switched off stays off');
        $this->assertSame($this->fileRows(), Site::whereNotNull('meta_data->emergency_key')->count());
        $this->assertSame(1, $malvan->address()->count());
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $this->artisan('sites:import-emergency', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run: nothing was written.')
            ->assertSuccessful();

        $this->assertSame(0, Site::whereNotNull('meta_data->emergency_key')->count());
        $this->assertSame(2, Category::where('parent_id', $this->emergency->id)->count());
    }

    public function test_the_emergency_list_carries_each_contacts_phone_and_town(): void
    {
        $this->artisan('sites:import-emergency')->assertSuccessful();

        $response = $this->assertApiSuccess($this->actingAs(User::factory()->create(), 'api')
            ->postJson('/api/v2/listcategories', ['category' => 'emergency', 'per_page' => 100]));

        $police = collect($response->json('data.data.0.sub_categories'))->firstWhere('code', 'police_station');
        $this->assertSame(14, $police['sites_count']);
        $kudal = collect($police['sites'])->firstWhere('name', 'Kudal Police Station');
        $this->assertSame('02362-222533', $kudal['phone']);
        $this->assertSame('Kudal', $kudal['site']['name']);
    }

    public function test_other_category_lists_do_not_carry_the_phone(): void
    {
        $beaches = Category::firstOrCreate(['code' => 'beaches'], ['name' => 'Beaches', 'icon' => '', 'status' => true]);
        $beach = Category::firstOrCreate(['code' => 'beach', 'parent_id' => $beaches->id], ['name' => 'Beach', 'icon' => '', 'status' => true]);
        $site = $this->site('Tarkarli Beach', $this->talukas['Malvan']->id);
        $site->forceFill(['phone' => '9999999999', 'submission_status' => 'approved'])->save();
        $site->categories()->attach($beach->id);

        $response = $this->assertApiSuccess($this->actingAs(User::factory()->create(), 'api')
            ->postJson('/api/v2/listcategories', ['category' => 'beaches']));

        $listed = $response->json('data.data.0.sub_categories.0.sites.0');
        $this->assertSame('Tarkarli Beach', $listed['name']);
        $this->assertSame('Malvan', $listed['site']['name']);
        $this->assertArrayNotHasKey('phone', $listed);
    }

    public function test_locate_keeps_only_google_places_of_the_right_kind(): void
    {
        config(['services.google_places.key' => 'test-key', 'services.google_quota.places_text_search_pro' => 500]);

        Http::fake(function (Request $request) {
            $query = (string) ($request['textQuery'] ?? '');
            // Kudal's search finds the police station; Malvan's finds a shop of the same name.
            $types = match (true) {
                str_starts_with($query, 'Kudal Police Station') => ['police', 'point_of_interest'],
                default                                         => ['store'],
            };

            return Http::response(['places' => [[
                'id'               => 'place-' . md5($query),
                'displayName'      => ['text' => strtok($query, ',')],
                'location'         => ['latitude' => 16.0064, 'longitude' => 73.6856],
                'types'            => $types,
                'formattedAddress' => 'Sindhudurg, Maharashtra',
            ]]]);
        });

        $this->artisan('sites:import-emergency', ['--locate' => true])->assertSuccessful();

        $kudal = $this->contact('police-kudal');
        $this->assertEqualsWithDelta(16.0064, (float) $kudal->latitude, 0.0001);
        $this->assertSame('place-' . md5('Kudal Police Station, Sindhudurg'), $kudal->meta_data['google']['place_id']);
        $this->assertArrayHasKey('refreshed_at', $kudal->meta_data['google'], 'kept positions join the 30-day refresh');

        $malvan = $this->contact('police-malvan');
        $this->assertNull($malvan->latitude, 'a shop is not the police station');
        $this->assertArrayNotHasKey('google', $malvan->meta_data);
    }

    public function test_locate_without_a_google_key_imports_and_says_so(): void
    {
        config(['services.google_places.key' => null]);
        Http::fake();

        $this->artisan('sites:import-emergency', ['--locate' => true])
            ->expectsOutputToContain('No Google Places key is set')
            ->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame($this->fileRows(), Site::whereNotNull('meta_data->emergency_key')->count());
    }
}
