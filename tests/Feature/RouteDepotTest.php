<?php

namespace Tests\Feature;

use App\Console\Commands\LinkRouteDepots;
use App\Models\Category;
use App\Models\Route;
use App\Models\RouteStops;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Tests\ApiTestCase;

/**
 * Calling the depot from a route.
 *
 * routes:link-depots reads the timetable's depot files and notes on each
 * route which depot runs it; getRouteStops then returns that depot with the
 * stops, and the app offers its number.
 */
class RouteDepotTest extends ApiTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Category::firstOrCreate(['code' => 'msrtc'], ['name' => 'MSRTC']);
        $city = Category::firstOrCreate(['code' => 'city'], ['name' => 'City']);
        foreach (LinkRouteDepots::DEPOTS as $depot) {
            $town = Site::create(['name' => $depot['town'], 'status' => true, 'submission_status' => 'approved', 'latitude' => 16.1, 'longitude' => 73.5]);
            $town->categories()->attach($city->id);
        }
        Site::create(['name' => 'Kudal St Depot', 'bus_stop_type' => 'Stop', 'status' => true, 'submission_status' => 'approved']);

        $this->dir = 'storage/framework/testing/depots';
        File::ensureDirectoryExists(base_path($this->dir));
        foreach (array_keys(LinkRouteDepots::DEPOTS) as $key) {
            $this->depotFile($key, []);
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path($this->dir));
        parent::tearDown();
    }

    /** @param array<int, array{0:int,1:string}> $routes route number and departure */
    private function depotFile(string $key, array $routes): void
    {
        $lines = ["\u{FEFF}\"Route No\",\"Route Name\",\"Bstop Name\",Departure_Time"];
        foreach ($routes as [$no, $time]) {
            $lines[] = "{$no},\"Route {$no}\",First,{$time}";
            $lines[] = "{$no},\"Route {$no}\",Second,{$time}";
        }
        File::put(base_path("{$this->dir}/{$key}_prod_routes.csv"), implode("\n", $lines) . "\n");
    }

    private function route(int $no, string $start): Route
    {
        $stop = Site::create(['name' => "Stop {$no}", 'status' => true, 'submission_status' => 'approved']);

        return Route::create([
            'route_no' => $no, 'name' => "Route {$no}", 'source_place_id' => $stop->id, 'destination_place_id' => $stop->id,
            'start_time' => $start, 'end_time' => '20:00:00', 'status' => true,
            // As the timetable import stored it: JSON inside a JSON string.
            'meta_data' => json_encode(['trip_type' => 'SC']),
        ]);
    }

    private function link(bool $force = true)
    {
        return $this->artisan('routes:link-depots', ['--dir' => $this->dir, '--force' => $force]);
    }

    public function test_each_route_gets_the_depot_whose_file_lists_it(): void
    {
        $this->depotFile('kankavali', [[101, '06:00']]);
        $this->depotFile('kudal', [[202, '07:30']]);
        $a = $this->route(101, '06:00:00');
        $b = $this->route(202, '07:30:00');

        $this->link()->assertSuccessful();

        $kankavli = Site::where('name', 'Kankavli ST Depot')->firstOrFail();
        $this->assertSame($kankavli->id, $a->fresh()->depotSiteId());
        $this->assertSame(Site::where('name', 'Kudal St Depot')->value('id'), $b->fresh()->depotSiteId());
        // What the route already carried is kept.
        $this->assertSame('SC', $a->fresh()->meta()['trip_type']);
        // A depot is not a bus stop: it must not turn up in the stop pickers.
        $this->assertNull($kankavli->bus_stop_type);
        $this->assertSame(Site::where('name', 'Kankavli')->value('id'), $kankavli->parent_id);
        $this->assertTrue($kankavli->categories()->where('code', 'msrtc')->exists());
    }

    public function test_a_number_in_two_depots_is_settled_by_its_departure(): void
    {
        $this->depotFile('malvan', [[303, '08:00']]);
        $this->depotFile('devgad', [[303, '15:00']]);
        $morning = $this->route(303, '08:00:00');
        $both = $this->route(303, '11:00:00');

        $this->link()->assertSuccessful();

        $this->assertSame(Site::where('name', 'Malvan ST Depot')->value('id'), $morning->fresh()->depotSiteId());
        $this->assertNull($both->fresh()->depotSiteId());
    }

    public function test_without_force_nothing_is_written(): void
    {
        $this->depotFile('vengurla', [[404, '09:00']]);
        $route = $this->route(404, '09:00:00');

        $this->link(false)->assertSuccessful();

        $this->assertNull($route->fresh()->depotSiteId());
        $this->assertFalse(Site::where('name', 'Vengurla ST Depot')->exists());
    }

    public function test_a_depot_gets_its_official_number(): void
    {
        $this->depotFile('malvan', [[606, '11:00']]);
        $this->route(606, '11:00:00');

        $this->link()->assertSuccessful();

        $this->assertSame('02365252228', Site::where('name', 'Malvan ST Depot')->value('phone'));
    }

    public function test_a_number_entered_in_the_admin_panel_is_kept(): void
    {
        $this->depotFile('malvan', [[606, '11:00']]);
        $this->route(606, '11:00:00');
        $this->link()->assertSuccessful();
        Site::where('name', 'Malvan ST Depot')->firstOrFail()->forceFill(['phone' => '02365000000'])->save();

        $this->link()->assertSuccessful();

        $this->assertSame('02365000000', Site::where('name', 'Malvan ST Depot')->value('phone'));
    }

    public function test_the_route_stops_come_with_the_depot_and_its_number(): void
    {
        $this->depotFile('sawantwadi', [[505, '10:00']]);
        $route = $this->route(505, '10:00:00');
        RouteStops::create(['route_id' => $route->id, 'site_id' => $route->source_place_id, 'serial_no' => 1, 'arr_time' => '10:00:00', 'dept_time' => '10:00:00']);
        $this->link()->assertSuccessful();
        $depot = Site::where('name', 'Sawantwadi ST Depot')->firstOrFail();
        $depot->forceFill(['phone' => '02363000000'])->save();

        $res = $this->actingAs(User::factory()->create(), 'api')->postJson('/api/v2/getRouteStops', ['route_id' => $route->id]);

        $this->assertApiSuccess($res);
        $this->assertCount(1, $res->json('data'));
        $res->assertJsonPath('depot.id', $depot->id);
        $res->assertJsonPath('depot.name', 'Sawantwadi ST Depot');
        $res->assertJsonPath('depot.mr_name', 'सावंतवाडी आगार');
        $res->assertJsonPath('depot.phone', '02363000000');
        $this->assertArrayNotHasKey('whatsapp', $res->json('depot'));
    }

    public function test_a_route_with_no_depot_says_so(): void
    {
        $route = $this->route(606, '12:00:00');

        $res = $this->actingAs(User::factory()->create(), 'api')->postJson('/api/v2/getRouteStops', ['route_id' => $route->id]);

        $this->assertApiSuccess($res);
        $res->assertJsonPath('depot', null);
    }
}
