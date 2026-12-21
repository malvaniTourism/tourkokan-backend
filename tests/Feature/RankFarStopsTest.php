<?php

namespace Tests\Feature;

use App\Models\Route;
use App\Models\RouteStops;
use App\Models\Site;
use Illuminate\Support\Facades\File;
use Tests\ApiTestCase;

/**
 * routes:far-stops (TK-19): far-off bus stops ranked by how likely they are
 * in the wrong place.
 */
class RankFarStopsTest extends ApiTestCase
{
    private string $out;

    protected function setUp(): void
    {
        parent::setUp();
        $this->out = storage_path('framework/testing/far-stops.csv');
    }

    protected function tearDown(): void
    {
        File::delete($this->out);
        parent::tearDown();
    }

    private function site(string $name, float $lat, float $lng): Site
    {
        return Site::create([
            'name' => $name, 'status' => true, 'submission_status' => 'approved',
            'latitude' => $lat, 'longitude' => $lng,
        ]);
    }

    /** @param array<int, array{0: Site, 1: float}> $stops site and km from the start */
    private function route(array $stops): void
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
    }

    /** @return array<int, array<string, string>> site id => sheet row */
    private function sheet(): array
    {
        $this->artisan('routes:far-stops', ['--out' => $this->out])->assertSuccessful();
        $f = fopen($this->out, 'r');
        $head = fgetcsv($f, null, ',', '"', '\\');
        $rows = [];
        while (($r = fgetcsv($f, null, ',', '"', '\\')) !== false) {
            $row = array_combine($head, $r);
            $rows[(int) $row['site_id']] = $row;
        }
        fclose($f);

        return $rows;
    }

    public function test_a_stop_far_on_every_route_is_moved_where_its_routes_agree(): void
    {
        // A and B are 0.2° of latitude apart (about 22 km); X belongs halfway.
        $a = $this->site('Kudal', 16.0, 73.6);
        $b = $this->site('Oros', 16.2, 73.6);
        $c = $this->site('Pinguli', 16.0, 73.61);
        $d = $this->site('Zarap', 16.2, 73.61);
        $x = $this->site('Wrongwadi', 16.6, 73.6);   // about 55 km off
        $this->route([[$a, 0], [$x, 11], [$b, 22]]);
        $this->route([[$c, 0], [$x, 11], [$d, 22]]);

        $row = $this->sheet()[$x->id];

        $this->assertSame('move', $row['verdict']);
        $this->assertSame('2', $row['routes_far']);
        $this->assertEqualsWithDelta(16.1, (float) $row['suggested_latitude'], 0.001);
        $this->assertEqualsWithDelta(73.605, (float) $row['suggested_longitude'], 0.001);
    }

    public function test_stops_thrown_off_by_one_neighbour_point_at_that_neighbour(): void
    {
        $n = $this->site('Placeholder', 16.0, 73.6);
        $stops = [];
        foreach (['P', 'Q', 'R'] as $i => $name) {
            $end = $this->site("End {$name}", 16.09, 73.6 + $i * 0.001);
            $stop = $this->site($name, 16.045, 73.9);   // about 32 km east of the line
            $this->route([[$n, 0], [$stop, 5], [$end, 10]]);
            $stops[] = $stop;
        }

        $rows = $this->sheet();

        foreach ($stops as $stop) {
            $this->assertSame('neighbour_wrong', $rows[$stop->id]['verdict']);
            $this->assertSame((string) $n->id, $rows[$stop->id]['neighbour_id']);
            $this->assertSame('3', $rows[$stop->id]['neighbour_throws_off']);
        }
    }

    public function test_a_stop_where_its_neighbours_say_is_not_listed(): void
    {
        $a = $this->site('Kudal', 16.0, 73.6);
        $x = $this->site('Pinguli Titha', 16.03, 73.6);
        $b = $this->site('Oros', 16.1, 73.6);
        $this->route([[$a, 0], [$x, 3], [$b, 12]]);

        $this->assertArrayNotHasKey($x->id, $this->sheet());
    }

    public function test_two_stops_on_the_same_point_are_not_used_to_place_a_third(): void
    {
        // A and B share a placeholder point, so they can't say where X is.
        $a = $this->site('Kankavli', 16.27, 73.71);
        $b = $this->site('Saliste', 16.27, 73.71);
        $x = $this->site('Kharepatan', 16.53, 73.62);
        $this->route([[$a, 0], [$x, 10], [$b, 20]]);
        $this->route([[$b, 0], [$x, 10], [$a, 20]]);

        $this->assertArrayNotHasKey($x->id, $this->sheet());
    }

    public function test_it_changes_nothing(): void
    {
        $a = $this->site('Kudal', 16.0, 73.6);
        $b = $this->site('Oros', 16.2, 73.6);
        $x = $this->site('Wrongwadi', 16.6, 73.6);
        $this->route([[$a, 0], [$x, 11], [$b, 22]]);

        $this->sheet();

        $this->assertEqualsWithDelta(16.6, (float) $x->fresh()->latitude, 0.0000001);
        $this->assertNull($x->fresh()->meta_data);
    }
}
