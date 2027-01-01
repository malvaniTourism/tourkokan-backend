<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Route;
use App\Models\RouteStops;
use App\Models\Site;
use App\Models\User;
use Tests\ApiTestCase;

/**
 * "Next buses from" a town: the landing page's `routes` when the app sends its
 * date and time. See App\Services\NextDepartures.
 */
class NextDeparturesTest extends ApiTestCase
{
    private User $traveller;
    private Category $city;
    private Site $malvan;
    private Site $malvanStand;
    private Site $devgad;

    protected function setUp(): void
    {
        parent::setUp();

        $this->traveller   = $this->userWithRole('user');
        $this->city        = Category::create(['name' => 'City', 'code' => 'city', 'icon' => '', 'status' => true]);
        $this->malvan      = $this->taluka('Malvan', 'Malvan');
        $this->malvanStand = $this->site('Malvan Bus Stand', 'Malvan', 'Stop');
        $this->devgad      = $this->taluka('Devgad');
    }

    private function site(string $name, ?string $locality = null, ?string $stopType = null): Site
    {
        $site = (new Site)->forceFill([
            'name' => $name, 'description' => 'A Kokan place used for testing purposes.',
            'status' => true, 'submission_status' => 'approved',
            'locality' => $locality, 'bus_stop_type' => $stopType,
        ]);
        $site->save();

        return $site;
    }

    /** A taluka town: one of the landing page's `cities`. */
    private function taluka(string $name, ?string $locality = null): Site
    {
        $site = $this->site($name, $locality);
        $site->categories()->attach($this->city->id);

        return $site;
    }

    /**
     * A route through the given stops: [site, departure, km from origin].
     *
     * @param  array<int, array{0: Site, 1: string, 2: float}>  $stops
     */
    private function route(string $name, array $stops, string $endTime): Route
    {
        $route = Route::create([
            'name'                 => $name,
            'source_place_id'      => $stops[0][0]->id,
            'destination_place_id' => end($stops)[0]->id,
            'start_time'           => $stops[0][1],
            'end_time'             => $endTime,
            'status'               => true,
        ]);

        foreach ($stops as $i => [$site, $dept, $km]) {
            RouteStops::create([
                'route_id' => $route->id, 'site_id' => $site->id, 'serial_no' => $i + 1,
                'dept_time' => $dept, 'distance' => $km,
            ]);
        }

        return $route;
    }

    /** The landing page as the app asks for it at `$at` on 12 Dec 2026. */
    private function landing(?Site $town, string $at = '08:00:00')
    {
        return $this->actingAs($this->traveller, 'api')->postJson('/api/v2/landingpage', array_filter([
            'site_id'  => $town?->id,
            'datetime' => '2026-12-12 ' . $at,
        ]));
    }

    private function routes(?Site $town, string $at = '08:00:00'): array
    {
        return $this->assertApiSuccess($this->landing($town, $at))->json('data.routes');
    }

    public function test_the_next_buses_leave_in_departure_order_with_where_they_go(): void
    {
        $this->route('Malvan To Devgad Via Are Fata', [[$this->malvanStand, '09:30:00', 0], [$this->devgad, '12:35:00', 98.3]], '12:35:00');
        $this->route('Malvan To Kudal', [[$this->malvan, '08:15:00', 0], [$this->site('Kudal'), '09:15:00', 30]], '09:15:00');
        // Already gone at 08:00.
        $this->route('Malvan To Achra', [[$this->malvan, '07:00:00', 0], [$this->site('Achra'), '08:00:00', 20]], '08:00:00');

        $routes = $this->routes($this->malvan);

        $this->assertSame(['08:15', '09:30'], array_column(array_column(array_slice($routes, 0, 2), 'departure'), 'time'));

        $devgad = $routes[1];
        $this->assertSame('Malvan To Devgad Via Are Fata', $devgad['name']);
        $this->assertSame('Devgad', $devgad['destination_place']['name']);
        $this->assertSame('Malvan', $devgad['departure']['from']['name']);
        // Which of the route's stops it leaves from: the stand, not the town.
        $this->assertSame($this->malvanStand->id, $devgad['departure']['stop_id']);
        $this->assertSame('Are Fata', $devgad['departure']['via']);
        $this->assertSame(185, $devgad['departure']['minutes']);
        $this->assertEquals(98.3, $devgad['departure']['distance_km']);
        $this->assertFalse($devgad['departure']['tomorrow']);
        // Still the route the timetable screen opens: its stops come along.
        $this->assertCount(2, $devgad['route_stops']);
        $this->assertSame('Malvan Bus Stand', $devgad['source_place']['name']);
    }

    public function test_the_app_clock_decides_what_is_next_not_the_cache(): void
    {
        $this->route('Malvan To Devgad Morning', [[$this->malvan, '09:00:00', 0], [$this->devgad, '12:00:00', 98]], '12:00:00');
        $this->route('Malvan To Devgad Evening', [[$this->malvan, '18:00:00', 0], [$this->devgad, '21:00:00', 98]], '21:00:00');

        $this->assertSame('09:00', $this->routes($this->malvan, '08:00:00')[0]['departure']['time']);
        // The same traveller a minute later is served the cached landing page;
        // its buses still follow the time sent.
        $this->assertSame('18:00', $this->routes($this->malvan, '12:30:00')[0]['departure']['time']);
    }

    public function test_a_bus_that_ends_here_is_not_leaving_and_a_route_counts_once(): void
    {
        // Arrives in Malvan and stops: not a departure.
        $this->route('Devgad To Malvan', [[$this->devgad, '08:30:00', 0], [$this->malvanStand, '11:30:00', 98]], '11:30:00');
        // Calls at two of Malvan's stops: listed once, at the first.
        $this->route('Malvan Town Loop To Devgad', [
            [$this->malvan, '10:00:00', 0], [$this->malvanStand, '10:10:00', 2], [$this->devgad, '13:00:00', 100],
        ], '13:00:00');

        $routes = $this->routes($this->malvan);

        $this->assertSame(['Malvan Town Loop To Devgad'], array_column($routes, 'name'));
        $this->assertSame('10:00', $routes[0]['departure']['time']);
    }

    public function test_a_route_with_no_times_recorded_is_not_listed(): void
    {
        $this->route('Malvan To Devgad Untimed', [[$this->malvan, '00:00:00', 0], [$this->devgad, '00:00:00', 98]], '00:00:00');
        // The importer times an untimed route's stops from midnight; "00:07"
        // at its second stop is not a bus leaving Malvan at seven past twelve.
        $this->route('Achra To Devgad Untimed', [
            [$this->site('Achra'), '00:00:00', 0], [$this->malvanStand, '00:07:00', 4], [$this->devgad, '00:40:00', 20],
        ], '00:00:00');

        $this->assertSame([], $this->routes($this->malvan));
    }

    public function test_stops_named_after_the_town_and_its_other_spellings_count(): void
    {
        $kudal = $this->taluka('Kudal');
        $depot = $this->site('Kudal St Depot', null, 'Stop');
        $wadi  = $this->site('Kudalwadi', null, 'Stop');
        $this->route('Kudal Depot To Devgad', [[$depot, '09:00:00', 0], [$this->devgad, '11:00:00', 60]], '11:00:00');
        $this->route('Kudalwadi To Devgad', [[$wadi, '08:30:00', 0], [$this->devgad, '10:30:00', 55]], '10:30:00');

        $vengurla = $this->taluka('Vengurla');
        $stand    = $this->site('Vengurle', null, 'Stop');
        $this->route('Vengurle To Devgad', [[$stand, '09:45:00', 0], [$this->devgad, '12:45:00', 90]], '12:45:00');

        // A hop to another of Kudal's own stops is not leaving Kudal.
        $this->route('Kudal Titha To Kudal St Depot', [[$this->site('Kudal Titha', null, 'Stop'), '08:45:00', 0], [$depot, '08:55:00', 3]], '08:55:00');

        // Kudalwadi is another village, not Kudal.
        $today = fn (array $routes) => array_values(array_filter($routes, fn ($r) => !$r['departure']['tomorrow']));
        $this->assertSame(['09:00'], array_column(array_column($today($this->routes($kudal)), 'departure'), 'time'));
        $this->assertSame('09:45', $this->routes($vengurla)[0]['departure']['time']);
    }

    public function test_when_the_day_is_over_tomorrows_first_buses_fill_the_list(): void
    {
        $this->route('Malvan To Devgad Early', [[$this->malvan, '05:45:00', 0], [$this->devgad, '08:50:00', 98]], '08:50:00');
        $this->route('Malvan To Devgad Late', [[$this->malvan, '21:00:00', 0], [$this->devgad, '00:05:00', 98]], '00:05:00');

        $departures = array_column($this->routes($this->malvan, '20:00:00'), 'departure');

        $this->assertSame(['21:00', '05:45'], array_column($departures, 'time'));
        $this->assertSame([false, true], array_column($departures, 'tomorrow'));
        // Past midnight: 21:00 to 00:05 is 3 h 5 min, not negative.
        $this->assertSame(185, $departures[0]['minutes']);
    }

    public function test_the_ride_ends_when_the_last_stop_says_not_the_routes_end_time(): void
    {
        // An overnight bus whose route row says 15:45 but whose last stop is 05:50.
        $route = $this->route('Malvan To Pune', [[$this->malvan, '17:30:00', 0], [$this->site('Pune'), '00:00:00', 420]], '15:45:00');
        RouteStops::where('route_id', $route->id)->where('serial_no', 2)->update(['arr_time' => '05:50:00']);

        $this->assertSame(740, $this->routes($this->malvan, '17:00:00')[0]['departure']['minutes']);
    }

    public function test_with_no_town_picked_every_route_is_listed_by_when_it_starts(): void
    {
        // No site filter: a route from outside the district counts too.
        $this->route('Panjim To Pune', [[$this->site('Panjim'), '08:30:00', 0], [$this->site('Pune'), '20:30:00', 470]], '20:30:00');
        $this->route('Malvan To Devgad', [[$this->malvan, '08:10:00', 0], [$this->devgad, '11:10:00', 98]], '11:10:00');
        $this->route('Kudal To Malvan', [[$this->site('Kudal'), '08:20:00', 0], [$this->malvan, '09:20:00', 30]], '09:20:00');
        // Already started at 08:00, and one with no time: neither is next.
        $this->route('Devgad To Malvan', [[$this->devgad, '07:30:00', 0], [$this->malvan, '10:30:00', 98]], '10:30:00');
        $this->route('Malvan To Achra Untimed', [[$this->malvan, '00:00:00', 0], [$this->site('Achra'), '00:00:00', 20]], '00:00:00');

        $routes = array_values(array_filter($this->routes(null), fn ($r) => !$r['departure']['tomorrow']));

        $this->assertSame(['Malvan To Devgad', 'Kudal To Malvan', 'Panjim To Pune'], array_column($routes, 'name'));
        $this->assertSame(['Malvan', 'Kudal', 'Panjim'], array_map(fn ($r) => $r['departure']['from']['name'], $routes));
        $this->assertSame($this->malvan->id, $routes[0]['departure']['stop_id']);
        $this->assertEquals(470, $routes[2]['departure']['distance_km']);
        $this->assertSame(720, $routes[2]['departure']['minutes']);
    }

    public function test_with_no_town_picked_late_at_night_the_list_is_tomorrows_first_not_empty(): void
    {
        $this->route('Malvan To Devgad', [[$this->malvan, '06:10:00', 0], [$this->devgad, '09:10:00', 98]], '09:10:00');
        $this->route('Kudal To Malvan', [[$this->site('Kudal'), '05:20:00', 0], [$this->malvan, '06:20:00', 30]], '06:20:00');

        $departures = array_column($this->routes(null, '23:30:00'), 'departure');

        $this->assertSame(['05:20', '06:10'], array_column($departures, 'time'));
        $this->assertSame([true, true], array_column($departures, 'tomorrow'));
    }

    public function test_a_marathi_reader_gets_the_same_buses_as_anyone(): void
    {
        // A site's name reads in the reader's language; the town's bus stops
        // are still found by its English name.
        $kudal = $this->taluka('Kudal');
        $kudal->forceFill(['mr_name' => 'कुडाळ'])->save();
        $depot = $this->site('Kudal St Depot', null, 'Stop');
        $this->route('Kudal Depot To Devgad Via Kudal', [[$depot, '09:00:00', 0], [$this->devgad, '11:00:00', 60]], '11:00:00');
        $this->traveller->forceFill(['language' => 'mr'])->save();

        $routes = $this->routes($kudal);

        $this->assertSame(['09:00'], array_column(array_column($routes, 'departure'), 'time'));
        $this->assertSame('कुडाळ', $routes[0]['departure']['from']['name']);
        // "via Kudal" on a bus leaving Kudal says nothing, in either language.
        $this->assertNull($routes[0]['departure']['via']);
    }

    public function test_without_a_time_the_landing_page_keeps_its_latest_routes(): void
    {
        $this->route('Malvan To Devgad Untimed', [[$this->malvan, '00:00:00', 0], [$this->devgad, '00:00:00', 98]], '00:00:00');

        $routes = $this->assertApiSuccess(
            $this->actingAs($this->traveller, 'api')->postJson('/api/v2/landingpage')
        )->json('data.routes');

        $this->assertSame(['Malvan To Devgad Untimed'], array_column($routes, 'name'));
        $this->assertArrayNotHasKey('departure', $routes[0]);
    }

    public function test_a_malformed_time_is_refused(): void
    {
        $response = $this->actingAs($this->traveller, 'api')
            ->postJson('/api/v2/landingpage', ['datetime' => '10:00']);

        $this->assertFalse($response->json('success'));
    }

    /** A place's page as the app asks for it at `$at` on 12 Dec 2026. */
    private function sitePage(Site $site, ?string $at = '08:00:00')
    {
        return $this->actingAs($this->traveller, 'api')->postJson('/api/v2/getSite', array_filter([
            'id'       => $site->id,
            'datetime' => $at ? '2026-12-12 ' . $at : null,
        ]));
    }

    public function test_a_places_page_lists_the_next_buses_leaving_it(): void
    {
        $this->route('Malvan To Devgad Via Are Fata', [[$this->malvanStand, '09:30:00', 0], [$this->devgad, '12:35:00', 98.3]], '12:35:00');
        $this->route('Malvan To Kudal', [[$this->malvan, '08:15:00', 0], [$this->site('Kudal'), '09:15:00', 30]], '09:15:00');
        // Already gone at 08:00.
        $this->route('Malvan To Achra', [[$this->malvan, '07:00:00', 0], [$this->site('Achra'), '08:00:00', 20]], '08:00:00');

        $routes = $this->assertApiSuccess($this->sitePage($this->malvan))->json('data.routes');

        $this->assertSame(['08:15', '09:30'], array_column(array_column(array_slice($routes, 0, 2), 'departure'), 'time'));
        // Few left today, so tomorrow's first bus tops the list up, as on home.
        $this->assertSame('07:00', $routes[2]['departure']['time']);
        $this->assertTrue($routes[2]['departure']['tomorrow']);
        // The same board as the home screen's for Malvan: same buses, same shape.
        $this->assertSame($this->routes($this->malvan), $routes);
        $this->assertSame('Malvan To Devgad Via Are Fata', $routes[1]['name']);
        $this->assertSame($this->malvanStand->id, $routes[1]['departure']['stop_id']);
        $this->assertCount(2, $routes[1]['route_stops']);
    }

    public function test_a_place_with_no_bus_of_its_own_has_an_empty_board(): void
    {
        $this->route('Malvan To Kudal', [[$this->malvan, '08:15:00', 0], [$this->site('Kudal'), '09:15:00', 30]], '09:15:00');
        $fort = $this->site('Sindhudurg Fort');

        $response = $this->assertApiSuccess($this->sitePage($fort));

        $this->assertSame([], $response->json('data.routes'));
    }

    public function test_without_a_time_a_places_page_sends_no_buses(): void
    {
        $this->route('Malvan To Kudal', [[$this->malvan, '08:15:00', 0], [$this->site('Kudal'), '09:15:00', 30]], '09:15:00');

        $response = $this->assertApiSuccess($this->sitePage($this->malvan, null));

        $this->assertArrayNotHasKey('routes', $response->json('data'));
        $this->assertSame('Malvan', $response->json('data.name'));
    }

    public function test_a_places_page_refuses_a_malformed_time(): void
    {
        $response = $this->actingAs($this->traveller, 'api')
            ->postJson('/api/v2/getSite', ['id' => $this->malvan->id, 'datetime' => '10:00']);

        $this->assertFalse($response->json('success'));
    }
}
