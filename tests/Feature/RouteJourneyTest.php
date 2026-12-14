<?php

namespace Tests\Feature;

use App\Models\Route;
use App\Models\RouteStops;
use App\Models\Site;
use App\Models\User;
use Tests\ApiTestCase;

/**
 * The bus search tells a traveller boarding mid-route about their own ride: the stop they
 * get on at and the stop they get off at, the times there, and the time, distance and
 * number of stops between — not just the route from its origin to its terminus.
 * See App\Services\RouteJourney.
 */
class RouteJourneyTest extends ApiTestCase
{
    private User $traveller;
    private array $at = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->traveller = $this->userWithRole('user');
        foreach (['Kolhapur', 'Kankavli', 'Kasal', 'Malvan', 'Vengurla'] as $name) {
            $this->at[$name] = $this->site($name);
        }
    }

    private function site(string $name, ?string $locality = null): Site
    {
        return Site::create([
            'name' => $name, 'description' => 'Stop used for route journey tests.',
            'status' => true, 'submission_status' => 'approved', 'locality' => $locality,
        ]);
    }

    /**
     * @param  array<int, array{0: Site, 1: ?string, 2: ?string, 3: float}>  $stops  site, arr_time, dept_time, km from start
     */
    private function route(string $name, array $stops, string $start = '06:00:00'): Route
    {
        $route = Route::create([
            'name' => $name, 'source_place_id' => $stops[0][0]->id, 'destination_place_id' => end($stops)[0]->id,
            'start_time' => $start, 'end_time' => '20:00:00', 'status' => true,
        ]);
        foreach (array_values($stops) as $i => [$site, $arr, $dept, $km]) {
            RouteStops::create([
                'route_id' => $route->id, 'site_id' => $site->id, 'serial_no' => $i + 1,
                // The columns are NOT NULL: a missing time is stored as 00:00:00
                'arr_time' => $arr ?? '00:00:00', 'dept_time' => $dept ?? '00:00:00', 'distance' => $km,
            ]);
        }

        return $route;
    }

    private function search(Site $from, Site $to): array
    {
        return $this->assertApiSuccess($this->actingAs($this->traveller, 'api')->postJson('/api/v2/routes', [
            'source_place_id' => $from->id, 'destination_place_id' => $to->id,
        ]))->json('data.data');
    }

    private function kolhapurToVengurla(): Route
    {
        return $this->route('Kolhapur - Vengurla', [
            [$this->at['Kolhapur'], null, '06:00:00', 0],
            [$this->at['Kankavli'], '10:35:00', '10:40:00', 120],
            [$this->at['Kasal'], '11:05:00', '11:10:00', 140],
            [$this->at['Malvan'], '12:05:00', '12:10:00', 152.4],
            [$this->at['Vengurla'], '14:30:00', null, 190],
        ]);
    }

    public function test_a_route_found_mid_way_carries_the_travellers_own_ride(): void
    {
        $this->kolhapurToVengurla();

        $route = $this->search($this->at['Kankavli'], $this->at['Malvan'])[0];

        $this->assertSame('Kolhapur - Vengurla', $route['name'], 'the whole route is still there');
        $this->assertSame('06:00:00', $route['start_time']);
        $this->assertSame([
            'from'     => ['site_id' => $this->at['Kankavli']->id, 'name' => 'Kankavli', 'mr_name' => null, 'time' => '10:40:00'],
            'to'       => ['site_id' => $this->at['Malvan']->id, 'name' => 'Malvan', 'mr_name' => null, 'time' => '12:05:00'],
            'minutes'  => 85,
            'distance' => 32.4,
            'stops'    => 2,
        ], $route['journey']);
    }

    public function test_a_stop_with_one_time_recorded_uses_it(): void
    {
        $this->route('Kankavli - Malvan', [
            [$this->at['Kankavli'], '09:00:00', null, 0],        // only an arrival time
            [$this->at['Malvan'], null, '09:50:00', 30],          // only a departure time
        ]);

        $journey = $this->search($this->at['Kankavli'], $this->at['Malvan'])[0]['journey'];

        $this->assertSame('09:00:00', $journey['from']['time']);
        $this->assertSame('09:50:00', $journey['to']['time']);
        $this->assertSame(50, $journey['minutes']);
    }

    public function test_a_time_the_timetable_does_not_have_is_left_out_not_shown_as_midnight(): void
    {
        $this->route('Kankavli - Malvan', [
            [$this->at['Kankavli'], '00:00:00', '00:00:00', 0],
            [$this->at['Malvan'], '11:00:00', null, 30],
        ]);

        $journey = $this->search($this->at['Kankavli'], $this->at['Malvan'])[0]['journey'];

        $this->assertNull($journey['from']['time']);
        $this->assertSame('11:00:00', $journey['to']['time']);
        $this->assertNull($journey['minutes'], 'no time on the bus without both ends');
        $this->assertSame(30.0, (float) $journey['distance']);
    }

    public function test_a_night_bus_arrives_the_next_day(): void
    {
        $this->route('Kankavli - Malvan night', [
            [$this->at['Kankavli'], null, '23:30:00', 0],
            [$this->at['Malvan'], '00:45:00', null, 30],
        ], '23:30:00');

        $this->assertSame(75, $this->search($this->at['Kankavli'], $this->at['Malvan'])[0]['journey']['minutes']);
    }

    public function test_the_stop_actually_boarded_at_is_named_when_a_locality_matched(): void
    {
        $are       = $this->site('Are', 'are');
        $areSchool = $this->site('Are School', 'are');
        $this->route('Are - Malvan', [
            [$areSchool, null, '08:15:00', 0],
            [$this->at['Malvan'], '09:00:00', null, 25],
        ]);

        $journey = $this->search($are, $this->at['Malvan'])[0]['journey'];

        $this->assertSame('Are School', $journey['from']['name'], 'searched "Are", the bus stops at "Are School"');
        $this->assertSame('08:15:00', $journey['from']['time']);
    }

    public function test_each_route_gets_its_own_ride(): void
    {
        $this->kolhapurToVengurla();
        $this->route('Kankavli - Malvan', [
            [$this->at['Kankavli'], null, '09:00:00', 0],
            [$this->at['Malvan'], '09:40:00', null, 31],
        ], '09:00:00');

        $journeys = collect($this->search($this->at['Kankavli'], $this->at['Malvan']))->pluck('journey', 'name');

        $this->assertSame('09:00:00', $journeys['Kankavli - Malvan']['from']['time'], 'leaves Kankavli first, so listed first');
        $this->assertSame(['Kankavli - Malvan', 'Kolhapur - Vengurla'], $journeys->keys()->all());
        $this->assertSame(1, $journeys['Kankavli - Malvan']['stops']);
        $this->assertSame(2, $journeys['Kolhapur - Vengurla']['stops']);
    }

    public function test_listing_without_a_source_and_destination_adds_no_ride(): void
    {
        $this->kolhapurToVengurla();

        $route = $this->assertApiSuccess($this->actingAs($this->traveller, 'api')->postJson('/api/v2/routes', []))
            ->json('data.data.0');

        $this->assertArrayNotHasKey('journey', $route);
    }
}
