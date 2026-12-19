<?php

namespace Tests\Feature;

use App\Models\Route;
use App\Models\RouteStops;
use App\Models\Site;
use Illuminate\Support\Facades\File;
use Tests\ApiTestCase;

/**
 * routes:place-stops (TK-20): a bus stop with no position is put between its
 * route neighbours, as far along as the route's kilometres say.
 */
class PlaceRouteStopsTest extends ApiTestCase
{
    private string $out;

    protected function setUp(): void
    {
        parent::setUp();
        $this->out = storage_path('framework/testing/route-stops.csv');
    }

    protected function tearDown(): void
    {
        File::delete($this->out);
        parent::tearDown();
    }

    private function site(string $name, ?float $lat = null, ?float $lng = null): Site
    {
        return Site::create([
            'name' => $name, 'status' => true, 'submission_status' => 'approved',
            'latitude' => $lat, 'longitude' => $lng,
        ]);
    }

    /** @param array<int, array{0: Site, 1: float|null}> $stops site and km from the start */
    private function route(array $stops): Route
    {
        $route = Route::create([
            'name' => 'Route', 'source_place_id' => $stops[0][0]->id, 'destination_place_id' => end($stops)[0]->id,
            'start_time' => '06:00:00', 'end_time' => '08:00:00', 'status' => true,
        ]);
        foreach ($stops as $i => [$site, $km]) {
            RouteStops::create([
                'route_id' => $route->id, 'site_id' => $site->id, 'serial_no' => $i + 1,
                'arr_time' => '06:00:00', 'dept_time' => '06:00:00', 'distance' => $km,
            ]);
        }

        return $route;
    }

    private function place(array $options = [])
    {
        return $this->artisan('routes:place-stops', ['--out' => $this->out] + $options);
    }

    public function test_a_stop_goes_where_its_kilometres_put_it(): void
    {
        // Two stops 0.1° of latitude apart (about 11 km), 12 km of road.
        $a = $this->site('Kudal', 16.0, 73.6);
        $x = $this->site('Pinguli Titha');
        $b = $this->site('Oros', 16.1, 73.6);
        $this->route([[$a, null], [$x, 3], [$b, 12]]);

        $this->place(['--force' => true])->assertSuccessful();

        $x->refresh();
        $this->assertEqualsWithDelta(16.025, (float) $x->latitude, 0.0001);
        $this->assertEqualsWithDelta(73.6, (float) $x->longitude, 0.0001);
        $this->assertSame('route_neighbours', $x->meta_data['position']['source']);
    }

    public function test_a_placed_stop_never_places_another(): void
    {
        // X sits between real stops A and B; Y only has X and C around it.
        $x = $this->site('X');
        $y = $this->site('Y');
        $this->route([[$this->site('A', 16.0, 73.6), null], [$x, 3], [$this->site('B', 16.1, 73.6), 12]]);
        $this->route([[$x, null], [$y, 2], [$this->site('C', 16.06, 73.6), 4]]);

        $this->place(['--force' => true])->assertSuccessful();
        $this->place(['--force' => true])->assertSuccessful();

        $this->assertNotNull($x->fresh()->latitude);
        $this->assertNull($y->fresh()->latitude);
    }

    public function test_without_force_nothing_is_written(): void
    {
        $x = $this->site('Pinguli Titha');
        $this->route([[$this->site('Kudal', 16.0, 73.6), null], [$x, 3], [$this->site('Oros', 16.1, 73.6), 12]]);

        $this->place()->assertSuccessful();

        $this->assertNull($x->fresh()->latitude);
        $this->assertFileExists($this->out);
    }

    public function test_a_position_already_set_is_kept(): void
    {
        $x = $this->site('Pinguli Titha', 16.05, 73.61);
        $this->route([[$this->site('Kudal', 16.0, 73.6), null], [$x, 3], [$this->site('Oros', 16.1, 73.6), 12]]);

        $this->place(['--force' => true])->assertSuccessful();

        $this->assertEqualsWithDelta(16.05, (float) $x->fresh()->latitude, 0.00001);
    }

    public function test_neighbours_further_apart_than_the_road_are_not_trusted(): void
    {
        // About 55 km apart in a straight line, but only 12 km of road:
        // one of them is on a placeholder.
        $x = $this->site('Pinguli Titha');
        $this->route([[$this->site('Kudal', 16.0, 73.6), null], [$x, 3], [$this->site('Oros', 16.5, 73.6), 12]]);

        $this->place(['--force' => true])->assertSuccessful();

        $this->assertNull($x->fresh()->latitude);
    }

    public function test_routes_that_disagree_leave_the_stop_alone(): void
    {
        $x = $this->site('Kata');
        $this->route([[$this->site('A', 16.0, 73.6), null], [$x, 1], [$this->site('B', 16.05, 73.6), 6]]);
        $this->route([[$this->site('C', 16.3, 73.6), null], [$x, 1], [$this->site('D', 16.35, 73.6), 6]]);

        $this->place(['--force' => true])->assertSuccessful();

        $this->assertNull($x->fresh()->latitude);
    }

    public function test_a_stop_on_a_same_named_village_elsewhere_is_relinked(): void
    {
        $wrong = $this->site('Wargaon', 16.6, 73.4);   // the other taluka's Wargaon
        $right = $this->site('Wargaon', 16.03, 73.6);  // the one on this road
        $route = $this->route([[$this->site('A', 16.0, 73.6), null], [$wrong, 4], [$this->site('B', 16.1, 73.6), 12]]);

        $this->place(['--relink' => true])->assertSuccessful();

        $this->assertSame($right->id, (int) RouteStops::where('route_id', $route->id)->where('serial_no', 2)->value('site_id'));
    }
}
