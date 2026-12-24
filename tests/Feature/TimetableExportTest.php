<?php

namespace Tests\Feature;

use App\Models\BusType;
use App\Models\Route;
use App\Models\RouteStops;
use App\Models\Site;
use App\Models\User;
use Tests\ApiTestCase;

/**
 * The whole timetable for the phone to keep and search offline (TK-11):
 * timetableVersion says whether the phone's copy is current, timetable
 * sends it all in compact rows.
 */
class TimetableExportTest extends ApiTestCase
{
    private User $traveller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->traveller = $this->userWithRole('user');
    }

    private function site(string $name, ?string $locality = null): Site
    {
        $site = Site::create([
            'name' => $name, 'status' => true,
            'submission_status' => 'approved', 'locality' => $locality,
        ]);
        // mr_name is not mass assignable on Site.
        $site->forceFill(['mr_name' => $name.' (mr)'])->save();

        return $site;
    }

    private function route(): Route
    {
        $kudal = $this->site('Kudal', 'kudal');
        $kasal = $this->site('Kasal');
        $malvan = $this->site('Malvan');

        $route = Route::create([
            'name' => 'Kudal - Malvan', 'source_place_id' => $kudal->id, 'destination_place_id' => $malvan->id,
            'start_time' => '06:00:00', 'end_time' => '07:30:00', 'status' => true,
        ]);
        foreach ([[$kudal, '00:00:00', '06:00:00', 0], [$kasal, '06:30:00', '06:35:00', 12.456], [$malvan, '07:30:00', '00:00:00', 30]] as $i => [$site, $arr, $dept, $km]) {
            RouteStops::create([
                'route_id' => $route->id, 'site_id' => $site->id, 'serial_no' => $i + 1,
                'arr_time' => $arr, 'dept_time' => $dept, 'distance' => $km,
            ]);
        }

        return $route;
    }

    private function ask(string $uri): array
    {
        return $this->assertApiSuccess($this->actingAs($this->traveller, 'api')->postJson("/api/v2/{$uri}"))->json('data');
    }

    public function test_the_timetable_comes_as_compact_rows(): void
    {
        $route = $this->route();

        $data = $this->ask('timetable');

        $this->assertSame(['id', 'name', 'source_id', 'destination_id', 'bus_type', 'start_time', 'end_time', 'bus_color'], $data['fields']['routes']);
        $this->assertSame([$route->id, 'Kudal - Malvan', $route->source_place_id, $route->destination_place_id, null, '06:00', '07:30', null], $data['routes'][0]);

        // In order along the route; a missing time (00:00:00) comes as null.
        $this->assertSame([$route->id, 1, $route->source_place_id, null, '06:00', 0], array_map(fn ($v) => is_float($v) && $v == (int) $v ? (int) $v : $v, $data['stops'][0]));
        $this->assertSame([$route->id, 2], array_slice($data['stops'][1], 0, 2));
        $this->assertSame(12.46, $data['stops'][1][5]);
        $this->assertNull($data['stops'][2][4]);

        $kudal = collect($data['sites'])->firstWhere(0, $route->source_place_id);
        $this->assertSame([$route->source_place_id, 'Kudal', 'Kudal (mr)', 'kudal', null, null, null], $kudal);
        $this->assertCount(3, $data['sites']);
    }

    public function test_each_stop_says_where_it_is_and_whether_that_is_an_estimate(): void
    {
        $route = $this->route();
        Site::find($route->source_place_id)->forceFill(['latitude' => 16.0091234, 'longitude' => 73.6876543])->save();
        Site::where('name', 'Kasal')->first()->forceFill([
            'latitude' => 16.08, 'longitude' => 73.66,
            'meta_data' => ['position' => ['source' => 'road_distance']],
        ])->save();

        $data = $this->ask('timetable');
        $sites = collect($data['sites'])->keyBy(0);

        $this->assertSame(['id', 'name', 'mr_name', 'locality', 'lat', 'lng', 'approx'], $data['fields']['sites']);
        $this->assertSame([16.009123, 73.687654, false], array_slice($sites[$route->source_place_id], 4));
        $this->assertTrue($sites[Site::where('name', 'Kasal')->value('id')][6]);
        // Malvan has no position.
        $this->assertSame([null, null, null], array_slice($sites[$route->destination_place_id], 4));
    }

    public function test_a_moved_stop_changes_the_version(): void
    {
        $route = $this->route();
        $before = $this->ask('timetableVersion')['version'];

        $this->travel(1)->minutes();
        Site::find($route->destination_place_id)->forceFill(['latitude' => 16.06, 'longitude' => 73.47])->save();

        $this->assertNotSame($before, $this->ask('timetableVersion')['version']);
    }

    public function test_the_route_page_gets_each_stops_position_but_not_its_meta_data(): void
    {
        $route = $this->route();
        Site::where('name', 'Kasal')->first()->forceFill([
            'latitude' => 16.08, 'longitude' => 73.66,
            'meta_data' => ['position' => ['source' => 'route_neighbours'], 'aliases' => ['Kasal Bazar']],
        ])->save();

        $stops = $this->ask('getRouteStops?route_id='.$route->id);

        $this->assertSame(['lat' => 16.08, 'lng' => 73.66, 'approx' => true], $stops[1]['site']['position']);
        $this->assertNull($stops[2]['site']['position']);
        $this->assertArrayNotHasKey('meta_data', $stops[1]['site']);
        $this->assertArrayNotHasKey('latitude', $stops[1]['site']);
        $this->assertSame('Kasal', $stops[1]['site']['name']);
    }

    public function test_a_route_carries_its_bus_type_colour(): void
    {
        $route = $this->route();
        $type = BusType::forceCreate(['type' => 'Ordinary Express', 'meta_data' => '[{"Content": "1", "color_code": "#C42A2E"}]']);
        $route->forceFill(['bus_type_id' => $type->id])->save();

        $row = $this->ask('timetable')['routes'][0];

        $this->assertSame('Ordinary Express', $row[4]);
        $this->assertSame('#c42a2e', $row[7]);
    }

    public function test_a_new_bus_type_colour_changes_the_version(): void
    {
        $this->route();
        $type = BusType::forceCreate(['type' => 'Shivshahi', 'meta_data' => '[{"color_code": "#e7e8e7"}]']);
        $before = $this->ask('timetableVersion')['version'];

        $this->travel(1)->minutes();
        $type->forceFill(['meta_data' => '[{"color_code": "#123456"}]'])->save();

        $this->assertNotSame($before, $this->ask('timetableVersion')['version']);
    }

    public function test_places_that_are_not_stops_stay_out(): void
    {
        $this->route();
        $this->site('A beach with no bus');

        $names = collect($this->ask('timetable')['sites'])->pluck(1);

        $this->assertNotContains('A beach with no bus', $names);
    }

    public function test_the_version_matches_the_download(): void
    {
        $this->route();

        $this->assertSame($this->ask('timetableVersion')['version'], $this->ask('timetable')['version']);
    }

    public function test_the_version_changes_when_the_timetable_does(): void
    {
        $route = $this->route();
        $before = $this->ask('timetableVersion')['version'];

        $this->travel(1)->minutes();
        RouteStops::where('route_id', $route->id)->where('serial_no', 2)->first()->update(['dept_time' => '06:40:00']);

        $after = $this->ask('timetableVersion')['version'];
        $this->assertNotSame($before, $after);
        $this->assertSame('06:40', $this->ask('timetable')['stops'][1][4]);
    }

    public function test_a_renamed_stop_changes_the_version(): void
    {
        $route = $this->route();
        $before = $this->ask('timetableVersion')['version'];

        $this->travel(1)->minutes();
        Site::find($route->destination_place_id)->forceFill(['mr_name' => 'मालवण'])->save();

        $this->assertNotSame($before, $this->ask('timetableVersion')['version']);
    }

    public function test_a_guest_can_download_it(): void
    {
        $this->route();
        $guest = User::factory()->create(['isVerified' => false]);

        $this->assertApiSuccess($this->actingAs($guest, 'api')->postJson('/api/v2/timetable'));
    }

    public function test_it_needs_a_sign_in(): void
    {
        $this->postJson('/api/v2/timetableVersion')->assertStatus(401);
    }
}
