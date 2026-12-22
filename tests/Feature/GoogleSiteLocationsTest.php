<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Site;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\ApiTestCase;

/**
 * Site positions from Google Places: matched into a review sheet
 * (sites:google-match), applied once accepted (sites:google-apply), and asked
 * again before Google's 30 days are up (sites:google-refresh).
 *
 * Positions below are real points in Sindhudurg, checked against the taluka
 * boundaries the commands use: Malvan town (16.0594, 73.4707) and a point
 * inland of it (16.045, 73.505) are in Malvan; Kudal town (16.0064, 73.6856)
 * is in Kudal; 16.05, 73.40 is in the sea.
 */
class GoogleSiteLocationsTest extends ApiTestCase
{
    private string $dir;

    private Site $kolamb;

    private Site $temple;

    private Site $stop;

    protected function setUp(): void
    {
        parent::setUp();

        // Google's answers and the sheets go to a scratch folder, not storage.
        $this->dir = sys_get_temp_dir() . '/google-sites-' . uniqid();
        $this->app->useStoragePath($this->dir);
        config(['services.google_places.key' => 'test-key', 'services.google_quota.places_text_search_pro' => 100, 'services.google_quota.places_details_essentials' => 100]);

        $district = $this->category('district');
        $city     = $this->category('city');
        $village  = $this->category('village');
        $temple   = $this->category('temple');

        $sindhudurg = $this->site('Sindhudurg', null, $district);
        $malvan     = $this->site('Malvan', $sindhudurg->id, $city, 16.0594, 73.4707);
        $this->site('Kudal', $sindhudurg->id, $city, 16.0064, 73.6856);

        // On Malvan's own point: the placeholder most villages were given.
        $this->kolamb = $this->site('Kolamb', $malvan->id, $village, 16.0594, 73.4707);
        $this->temple = $this->site('Rameshwar Temple', $this->kolamb->id, $temple, 16.0594, 73.4707);
        // An MSRTC stop: no parent, no position, found by the village's name.
        $this->stop = $this->site('Kolamb', null, $this->category('other'), null, null, 'Stop');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function category(string $code): Category
    {
        return Category::firstOrCreate(['code' => $code], ['name' => ucfirst($code), 'icon' => '', 'status' => true]);
    }

    private function site(string $name, ?int $parent, Category $category, ?float $lat = null, ?float $lng = null, ?string $stop = null): Site
    {
        $site = (new Site)->forceFill([
            'name' => $name, 'mr_name' => $name, 'description' => 'A Kokan place used for testing purposes.',
            'status' => true, 'parent_id' => $parent, 'latitude' => $lat, 'longitude' => $lng, 'bus_stop_type' => $stop,
        ]);
        $site->save();
        $site->categories()->attach($category->id);

        return $site;
    }

    /** Google, answering each search by what was asked for. */
    private function fakeGoogle(): void
    {
        Http::fake(function (Request $request) {
            $query = (string) ($request['textQuery'] ?? '');

            $place = match (true) {
                str_starts_with($query, 'Kolamb bus stop') => ['id' => 'stop-1', 'name' => 'Kolamb Bus Stop', 'lat' => 16.045, 'lng' => 73.505, 'types' => ['bus_stop', 'transit_station']],
                str_starts_with($query, 'Kolamb')          => ['id' => 'kolamb-1', 'name' => 'Kolamb Village', 'lat' => 16.042, 'lng' => 73.498, 'types' => ['locality', 'political']],
                // The temple's search finds the bus stand in front of it.
                default                                    => ['id' => 'stand-1', 'name' => 'Rameshwar Bus Stand', 'lat' => 16.045, 'lng' => 73.505, 'types' => ['bus_station']],
            };

            return Http::response(['places' => [[
                'id'               => $place['id'],
                'displayName'      => ['text' => $place['name']],
                'location'         => ['latitude' => $place['lat'], 'longitude' => $place['lng']],
                'types'            => $place['types'],
                'formattedAddress' => 'Malvan, Maharashtra',
            ]]]);
        });
    }

    /** @return array<int, array<string, string>> rows by site id */
    private function sheet(string $path): array
    {
        $lines = array_map('str_getcsv', file($path, FILE_IGNORE_NEW_LINES));
        $head  = array_map(fn ($h) => preg_replace('/^\xEF\xBB\xBF/', '', $h), array_shift($lines));

        return collect($lines)->map(fn ($l) => array_combine($head, $l))->keyBy('id')->all();
    }

    private function match(): array
    {
        $path = "{$this->dir}/match.csv";
        $this->artisan('sites:google-match', [
            '--ids' => implode(',', [$this->kolamb->id, $this->temple->id, $this->stop->id]),
            '--out' => $path,
        ])->assertSuccessful();

        return [$path, $this->sheet($path)];
    }

    public function test_the_sheet_takes_only_what_is_surely_the_place(): void
    {
        $this->fakeGoogle();
        [, $rows] = $this->match();

        $village = $rows[$this->kolamb->id];
        $this->assertSame(['auto', 'yes', 'kolamb-1', 'Malvan'], [$village['decision'], $village['accept'], $village['google_place_id'], $village['google_taluka']]);
        $this->assertSame('Kolamb Village', $village['alias_to_add']);

        // A temple is never the bus stand in front of it.
        $temple = $rows[$this->temple->id];
        $this->assertSame(['review', ''], [$temple['decision'], $temple['accept']]);
        $this->assertStringContainsString('name_differs', $temple['reasons']);

        // The stop's taluka comes from the village of its name, and it is
        // searched for as a bus stop.
        $stop = $rows[$this->stop->id];
        $this->assertSame(['auto', 'Malvan', 'same_name', 'yes'], [$stop['decision'], $stop['taluka'], $stop['taluka_from'], $stop['msrtc_stop']]);
        $this->assertStringStartsWith('Kolamb bus stop', $stop['searched_for']);
    }

    public function test_a_second_run_asks_google_nothing_it_was_just_asked(): void
    {
        $this->fakeGoogle();
        $this->match();
        $this->match();

        Http::assertSentCount(3);
    }

    public function test_counting_asks_google_nothing(): void
    {
        Http::fake();

        $this->artisan('sites:google-match', ['--count' => true, '--ids' => (string) $this->kolamb->id])
            ->expectsOutputToContain('Google requests needed: 1')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_applying_moves_accepted_sites_and_keeps_their_names(): void
    {
        $this->fakeGoogle();
        [$path] = $this->match();

        $this->artisan('sites:google-apply', ['sheet' => $path])->assertSuccessful();
        $this->assertEquals(16.0594, (float) $this->kolamb->fresh()->latitude, 'without --force nothing is written');

        $this->artisan('sites:google-apply', ['sheet' => $path, '--force' => true])->assertSuccessful();

        $kolamb = $this->kolamb->fresh();
        $this->assertEquals([16.042, 73.498], [(float) $kolamb->latitude, (float) $kolamb->longitude]);
        $this->assertSame('Kolamb', $kolamb->getRawOriginal('name'), 'the name the bus routes use is untouched');
        $this->assertSame('kolamb-1', $kolamb->meta_data['google']['place_id']);
        $this->assertEquals(['lat' => 16.0594, 'lng' => 73.4707], $kolamb->meta_data['google']['previous']);
        $this->assertSame(['Kolamb Village'], $kolamb->meta_data['aliases']);

        $stop = $this->stop->fresh();
        $this->assertSame(['Kolamb', 'Stop'], [$stop->getRawOriginal('name'), $stop->bus_stop_type]);
        $this->assertSame('stop-1', $stop->meta_data['google']['place_id']);

        $this->assertEquals(16.0594, (float) $this->temple->fresh()->latitude, 'a review row nobody accepted is left alone');
    }

    public function test_a_site_moved_since_the_sheet_is_left_as_it_is(): void
    {
        $this->fakeGoogle();
        [$path] = $this->match();

        $this->kolamb->forceFill(['latitude' => 16.0500, 'longitude' => 73.4800])->save();
        $this->artisan('sites:google-apply', ['sheet' => $path, '--force' => true])->assertSuccessful();

        $this->assertEquals(16.05, (float) $this->kolamb->fresh()->latitude);
        $this->assertArrayNotHasKey('google', $this->kolamb->fresh()->meta_data ?? []);
    }

    public function test_a_sheet_from_another_database_never_moves_another_place(): void
    {
        $this->fakeGoogle();
        [$path] = $this->match();

        // Here, the stop's id is another stop, also with no position.
        $this->stop->forceFill(['name' => 'Kolamb Titha'])->save();
        $this->artisan('sites:google-apply', ['sheet' => $path, '--force' => true])
            ->expectsOutputToContain('another name here')
            ->assertSuccessful();

        $this->assertNull($this->stop->fresh()->latitude);
        $this->assertArrayNotHasKey('google', $this->stop->fresh()->meta_data ?? []);
        $this->assertEquals(16.042, (float) $this->kolamb->fresh()->latitude, 'the rest of the sheet still applies');
    }

    private function matched(Site $site, string $refreshedAt): Site
    {
        $site->forceFill([
            'latitude'  => 16.042,
            'longitude' => 73.498,
            'meta_data' => ['google' => ['place_id' => 'kolamb-1', 'lat' => 16.042, 'lng' => 73.498, 'refreshed_at' => $refreshedAt]],
        ])->save();

        return $site;
    }

    public function test_refreshing_asks_again_before_thirty_days(): void
    {
        $fresh = $this->matched($this->temple, now()->subDays(3)->toIso8601String());
        $stale = $this->matched($this->kolamb, now()->subDays(26)->toIso8601String());
        Http::fake(['places.googleapis.com/v1/places/*' => Http::response(['location' => ['latitude' => 16.043, 'longitude' => 73.499]])]);

        $this->artisan('sites:google-refresh')->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertEquals([16.043, 73.499], [(float) $stale->fresh()->latitude, (float) $stale->fresh()->longitude]);
        $this->assertTrue(now()->subMinute()->lt($stale->fresh()->meta_data['google']['refreshed_at']));
        $this->assertEquals(16.042, (float) $fresh->fresh()->latitude, 'refreshed three days ago: not asked');
    }

    public function test_a_pin_moved_by_hand_is_never_refreshed_over(): void
    {
        $site = $this->matched($this->kolamb, now()->subDays(26)->toIso8601String());
        $site->forceFill(['latitude' => 16.0444])->save();
        Http::fake();

        $this->artisan('sites:google-refresh')->assertSuccessful();
        $this->artisan('sites:google-refresh', ['--all' => true])->assertSuccessful();

        Http::assertNothingSent();
        $google = $site->fresh()->meta_data['google'];
        $this->assertSame('manual', $google['status']);
        $this->assertArrayNotHasKey('lat', $google, "Google's position is no longer held");
        $this->assertEquals(16.0444, (float) $site->fresh()->latitude);
    }

    public function test_a_place_google_no_longer_knows_is_marked_gone(): void
    {
        $site = $this->matched($this->kolamb, now()->subDays(26)->toIso8601String());
        Http::fake(['places.googleapis.com/*' => Http::response(['error' => ['status' => 'NOT_FOUND']], 404)]);

        $this->artisan('sites:google-refresh')->expectsOutputToContain('match it again')->assertSuccessful();

        $this->assertSame('gone', $site->fresh()->meta_data['google']['status']);
    }

    public function test_an_admin_edit_keeps_the_google_place_and_other_names(): void
    {
        $site = $this->matched($this->kolamb, now()->toIso8601String());
        $site->forceFill(['meta_data' => $site->meta_data + ['aliases' => ['Kolamb Village']]])->save();

        $this->assertApiSuccess($this->actingAs($this->userWithRole('admin'), 'api')->postJson('/admin/v2/updateSite', [
            'id' => $site->id, 'meta_data' => json_encode(['note' => 'checked']),
        ]));

        $meta = $site->fresh()->meta_data;
        $this->assertSame('checked', $meta['note']);
        $this->assertSame('kolamb-1', $meta['google']['place_id']);
        $this->assertSame(['Kolamb Village'], $meta['aliases']);
    }

    public function test_one_google_place_is_never_taken_for_two_different_sites(): void
    {
        // Two temples in Kolamb, both named within Google's one answer.
        $temple = $this->category('temple');
        $one    = $this->site('Hanuman Temple', $this->kolamb->id, $temple, 16.0594, 73.4707);
        $two    = $this->site('Narendra Hanuman Temple', $this->kolamb->id, $temple, 16.0594, 73.4707);
        // And a village with its gram panchayat: one place, rightly.
        $office = $this->site('Kolamb Grampanchayat', $this->kolamb->id, $this->category('grampanchayat'), 16.0594, 73.4707);

        Http::fake(function (Request $request) {
            $temple = str_contains((string) $request['textQuery'], 'Temple');

            return Http::response(['places' => [[
                'id'          => $temple ? 'hanuman-1' : 'kolamb-1',
                'displayName' => ['text' => $temple ? 'Lord Hanuman Temple, Narendra Dongar' : 'Kolamb'],
                'location'    => ['latitude' => 16.045, 'longitude' => 73.505],
                'types'       => $temple ? ['hindu_temple'] : ['locality', 'political'],
            ]]]);
        });

        $path = "{$this->dir}/shared.csv";
        $this->artisan('sites:google-match', ['--ids' => "{$one->id},{$two->id},{$office->id},{$this->kolamb->id}", '--out' => $path])->assertSuccessful();
        $rows = $this->sheet($path);

        $this->assertSame(['review', 'review'], [$rows[$one->id]['decision'], $rows[$two->id]['decision']]);
        $this->assertStringContainsString('shared_google_place', $rows[$one->id]['reasons']);
        $this->assertSame(['auto', 'auto'], [$rows[$office->id]['decision'], $rows[$this->kolamb->id]['decision']]);
    }
}
