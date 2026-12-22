<?php

namespace Tests\Feature;

use App\Models\Route;
use App\Models\RouteStops;
use App\Models\Site;
use App\Services\Geo\GoogleQuota;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\ApiTestCase;

/**
 * TK-19: routes:google-stops (Google's answer, vouched for by the route),
 * routes:road-place-stops (placed along the real road), and the free-calls
 * cap every Google call goes through.
 */
class StopPositionsFromRoadsAndGoogleTest extends ApiTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/stop-positions');
        File::ensureDirectoryExists($this->dir);
        config(['services.osrm.cache' => "{$this->dir}/osrm", 'services.osrm.url' => 'https://osrm.test']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function site(string $name, ?float $lat = null, ?float $lng = null, array $meta = []): Site
    {
        return Site::create([
            'name' => $name, 'status' => true, 'submission_status' => 'approved',
            'latitude' => $lat, 'longitude' => $lng, 'meta_data' => $meta ?: null,
        ]);
    }

    /** @param array<int, array{0: Site, 1: float}> $stops site and km from the start */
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

    private function sheet(array $rows): string
    {
        $path = "{$this->dir}/match.csv";
        $f = fopen($path, 'w');
        $header = ['accept', 'decision', 'reasons', 'id', 'name', 'google_name', 'google_place_id', 'google_lat', 'google_lng'];
        fputcsv($f, $header, ',', '"', '\\');
        foreach ($rows as $r) {
            fputcsv($f, array_map(fn ($k) => $r[$k] ?? '', $header), ',', '"', '\\');
        }
        fclose($f);

        return $path;
    }

    // ── routes:google-stops ──────────────────────────────────────────

    public function test_a_google_point_the_route_vouches_for_is_accepted(): void
    {
        // Kudal (16.00) and Oros (16.10), 12 km of road; the stop at km 4.
        $a = $this->site('Kudal', 16.0, 73.6);
        $x = $this->site('Pinguli Titha', 16.03, 73.6, ['position' => ['source' => 'route_neighbours', 'routes' => 1]]);
        $b = $this->site('Oros', 16.1, 73.6);
        $this->route([[$a, 0], [$x, 4], [$b, 12]]);
        $sheet = $this->sheet([['decision' => 'review', 'reasons' => 'common_stop_name', 'id' => $x->id, 'name' => 'Pinguli Titha',
            'google_name' => 'Pinguli Titha', 'google_place_id' => 'gp-1', 'google_lat' => 16.035, 'google_lng' => 73.601]]);

        $this->artisan('routes:google-stops', ['sheet' => $sheet, '--asked-on' => now()->subDays(5)->toDateString(), '--force' => true])
            ->assertSuccessful();

        $x->refresh();
        $this->assertEqualsWithDelta(16.035, (float) $x->latitude, 0.00001);
        $this->assertSame('gp-1', $x->meta_data['google']['place_id']);
        $this->assertArrayNotHasKey('position', $x->meta_data);
        // Refreshed from the day Google gave it, not today.
        $this->assertSame(now()->subDays(5)->toDateString(), substr($x->meta_data['google']['refreshed_at'], 0, 10));
    }

    public function test_a_google_point_off_the_route_is_left_for_review(): void
    {
        $a = $this->site('Kudal', 16.0, 73.6);
        $x = $this->site('Ganesh Mandir');
        $b = $this->site('Oros', 16.1, 73.6);
        $this->route([[$a, 0], [$x, 4], [$b, 12]]);
        // A Ganesh Mandir 40 km away.
        $sheet = $this->sheet([['decision' => 'review', 'reasons' => 'common_stop_name', 'id' => $x->id, 'name' => 'Ganesh Mandir',
            'google_name' => 'Ganesh Mandir', 'google_place_id' => 'gp-2', 'google_lat' => 16.4, 'google_lng' => 73.4]]);

        $this->artisan('routes:google-stops', ['sheet' => $sheet, '--asked-on' => now()->toDateString(), '--force' => true])
            ->assertSuccessful();

        $this->assertNull($x->fresh()->latitude);
    }

    public function test_another_name_from_google_and_checked_positions_are_left_alone(): void
    {
        $a = $this->site('Kudal', 16.0, 73.6);
        $x = $this->site('Achara Tita');
        $y = $this->site('Pinguli', 16.04, 73.61);
        $b = $this->site('Oros', 16.1, 73.6);
        $this->route([[$a, 0], [$x, 3], [$y, 5], [$b, 12]]);
        $sheet = $this->sheet([
            ['decision' => 'review', 'reasons' => 'name_differs', 'id' => $x->id, 'name' => 'Achara Tita',
                'google_name' => 'Achara ST Bus Stand', 'google_place_id' => 'gp-3', 'google_lat' => 16.03, 'google_lng' => 73.6],
            ['decision' => 'review', 'reasons' => 'common_stop_name', 'id' => $y->id, 'name' => 'Pinguli',
                'google_name' => 'Pinguli', 'google_place_id' => 'gp-4', 'google_lat' => 16.045, 'google_lng' => 73.6],
        ]);

        $this->artisan('routes:google-stops', ['sheet' => $sheet, '--asked-on' => now()->toDateString(), '--force' => true])
            ->assertSuccessful();

        $this->assertNull($x->fresh()->latitude);
        $this->assertEqualsWithDelta(16.04, (float) $y->fresh()->latitude, 0.00001);
    }

    public function test_a_sheet_older_than_google_allows_is_refused(): void
    {
        $sheet = $this->sheet([]);

        $this->artisan('routes:google-stops', ['sheet' => $sheet, '--asked-on' => now()->subDays(29)->toDateString()])
            ->assertFailed();
    }

    // ── routes:road-place-stops ──────────────────────────────────────

    /** A road from A to B bending east: A → (16.05, 73.65) → B. */
    private function fakeRoad(): void
    {
        Http::fake(['osrm.test/*' => Http::response(['routes' => [['geometry' => ['coordinates' => [
            [73.6, 16.0], [73.65, 16.05], [73.6, 16.1],
        ]]]]])]);
    }

    public function test_a_stop_is_placed_along_the_road_not_the_straight_line(): void
    {
        $this->fakeRoad();
        $a = $this->site('Kudal', 16.0, 73.6);
        $x = $this->site('Bend Stop');
        $b = $this->site('Oros', 16.1, 73.6);
        // The bent road is about 15 km; the stop halfway along it.
        $this->route([[$a, 0], [$x, 7.5], [$b, 15]]);

        $this->artisan('routes:road-place-stops', ['--out' => "{$this->dir}/road.csv", '--force' => true])->assertSuccessful();

        $x->refresh();
        $this->assertEqualsWithDelta(16.05, (float) $x->latitude, 0.002);
        $this->assertEqualsWithDelta(73.65, (float) $x->longitude, 0.002);
        $this->assertSame('road_distance', $x->meta_data['position']['source']);
        // The road was saved: a second run asks nothing.
        Http::fake(fn () => throw new \RuntimeException('asked again'));
        $this->artisan('routes:road-place-stops', ['--out' => "{$this->dir}/road.csv"])->assertSuccessful();
    }

    public function test_a_road_much_longer_than_the_timetable_says_places_nothing(): void
    {
        $this->fakeRoad();
        $a = $this->site('Kudal', 16.0, 73.6);
        $x = $this->site('Bend Stop');
        $b = $this->site('Oros', 16.1, 73.6);
        $c = $this->site('Checked', 16.02, 73.62);
        // 15 km of router road against 8 km in the timetable.
        $this->route([[$a, 0], [$x, 4], [$b, 8]]);
        $this->route([[$a, 0], [$c, 2], [$b, 15]]);

        $this->artisan('routes:road-place-stops', ['--out' => "{$this->dir}/road.csv", '--force' => true])->assertSuccessful();

        $this->assertNull($x->fresh()->latitude);
        // A checked position never moves.
        $this->assertEqualsWithDelta(16.02, (float) $c->fresh()->latitude, 0.00001);
    }

    // ── free calls ───────────────────────────────────────────────────

    public function test_google_is_not_asked_past_the_free_calls(): void
    {
        Cache::flush();
        config(['services.google_quota.routes_compute_essentials' => 2]);

        $this->assertTrue(GoogleQuota::take('routes_compute_essentials'));
        $this->assertTrue(GoogleQuota::take('routes_compute_essentials'));
        $this->assertFalse(GoogleQuota::take('routes_compute_essentials'));
        $this->assertSame(2, GoogleQuota::used('routes_compute_essentials'));
    }
}
