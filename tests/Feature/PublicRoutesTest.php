<?php

namespace Tests\Feature;

use App\Models\BusType;
use App\Models\Route;
use App\Models\RouteStops;
use App\Models\Site;
use Tests\ApiTestCase;

/**
 * The bus timetable the website builds its route pages from. Anyone can read
 * it, so it is written out field by field: times on the clock, stops in order,
 * nothing from the import's metadata or the depot.
 */
class PublicRoutesTest extends ApiTestCase
{
    private function stop(string $name): Site
    {
        $site = (new Site)->forceFill([
            'name' => $name, 'mr_name' => "{$name} मराठी", 'description' => "{$name} stop",
            'status' => true, 'submission_status' => 'approved', 'latitude' => 16.0, 'longitude' => 73.5,
            'phone' => '9876543210',
        ]);
        $site->save();

        return $site;
    }

    public function test_anyone_can_read_the_timetable_with_stops_in_order(): void
    {
        $malvan = $this->stop('Malvan');
        $kasal = $this->stop('Kasal');
        $kudal = $this->stop('Kudal');
        $bus = BusType::create(['type' => 'Ordinary Express']);

        $route = Route::create([
            'name' => 'Malvan To Kudal', 'source_place_id' => $malvan->id, 'destination_place_id' => $kudal->id,
            'bus_type_id' => $bus->id, 'start_time' => '06:05:00', 'end_time' => '07:20:00', 'total_time' => '01:15:00',
            'working_days' => 'DAILY', 'meta_data' => ['depot_site_id' => 99, 'depot_phone' => '0236200000'],
        ]);
        foreach ([[$malvan, 1, '06:05:00', 0], [$kudal, 3, '07:20:00', 32], [$kasal, 2, '06:40:00', 18]] as [$site, $n, $t, $km]) {
            RouteStops::create(['route_id' => $route->id, 'site_id' => $site->id, 'serial_no' => $n,
                'arr_time' => $t, 'dept_time' => $t, 'distance' => $km]);
        }

        $response = $this->assertApiSuccess($this->getJson('/api/v2/publicRoutes'));
        $row = $response->json('data.data.0');

        $this->assertSame('Malvan To Kudal', $row['name']);
        $this->assertSame(['id' => $malvan->id, 'name' => 'Malvan', 'mr_name' => 'Malvan मराठी'], $row['from']);
        $this->assertSame('Kudal', $row['to']['name']);
        $this->assertSame(['06:05', '07:20', '01:15'], [$row['departs'], $row['arrives'], $row['duration']]);
        $this->assertSame('Ordinary Express', $row['bus_type']);
        $this->assertSame('DAILY', $row['days']);
        $this->assertEquals(32, $row['km']);
        $this->assertSame(['Malvan', 'Kasal', 'Kudal'], array_column(array_column($row['stops'], 'site'), 'name'));
        $this->assertSame('06:40', $row['stops'][1]['departs']);

        $json = $response->getContent();
        $this->assertStringNotContainsString('depot', $json, 'no depot or import metadata');
        $this->assertStringNotContainsString('9876543210', $json, 'no contact numbers');
    }

    public function test_a_missing_time_is_null_not_midnight(): void
    {
        $a = $this->stop('Devgad');
        $b = $this->stop('Mithbav');
        Route::create(['name' => 'Devgad To Mithbav', 'source_place_id' => $a->id, 'destination_place_id' => $b->id,
            'start_time' => '00:00:00', 'end_time' => '00:00:00']);

        $row = $this->assertApiSuccess($this->getJson('/api/v2/publicRoutes'))->json('data.data.0');

        $this->assertNull($row['departs']);
        $this->assertNull($row['arrives']);
    }

    public function test_pages_are_capped(): void
    {
        $this->assertApiFailure($this->getJson('/api/v2/publicRoutes?per_page=301'));
    }
}
