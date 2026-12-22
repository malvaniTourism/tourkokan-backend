<?php

namespace Tests\Feature;

use App\Models\SavedTrip;
use App\Models\Site;
use App\Models\User;
use App\Services\Trip\DayRoute;
use App\Services\Trip\ItineraryAssembler;
use App\Services\Trip\Polyline;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\ApiTestCase;

/**
 * A day of a saved plan along the roads, for the trip map (trip/dayRoute).
 * See App\Services\Trip\DayRoute: asked of Google once per arrangement of a
 * day, stored on the plan, and null — straight lines in the app — whenever
 * there is no key or no answer.
 */
class TripDayRouteTest extends ApiTestCase
{
    private const GOOGLE = 'https://routes.googleapis.com/*';

    /** In these tests, the sea: south of this, no car goes (Sindhudurg's island). */
    private const SHORE_LAT = 16.048;

    private User $traveller;
    private Site $fort;
    private Site $beach;
    private Site $temple;
    private Site $nowhere;
    private SavedTrip $trip;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['services.google_routes.key' => 'test-routes-key', 'services.google_quota.routes_compute_essentials' => 100]);

        $this->traveller = $this->userWithRole('user');

        $town          = $this->town('Malvan');
        $this->fort    = $this->place('Sindhudurg Fort', 16.0423, 73.4610, $town);
        $this->beach   = $this->place('Chivla Beach', 16.0560, 73.4700, $town);
        $this->temple  = $this->place('Rameshwar Temple', 16.0650, 73.4750, $town);
        // Listed, but nobody has put it on the map yet.
        $this->nowhere = $this->place('Old Well', null, null, $town);

        $this->trip = $this->tripThrough([[$this->fort, $this->beach, $this->nowhere, $this->temple]]);
    }

    private function place(string $name, ?float $lat, ?float $lng, Site $town): Site
    {
        $site = (new Site)->forceFill([
            'name' => $name, 'mr_name' => $name, 'description' => 'A Kokan place used for testing purposes.',
            'status' => true, 'submission_status' => 'approved', 'latitude' => $lat, 'longitude' => $lng,
            'parent_id' => $town->id,
        ]);
        $site->save();

        return $site;
    }

    /** @param array<int,array<int,Site>> $days */
    private function tripThrough(array $days, ?User $owner = null): SavedTrip
    {
        $clean = [];
        foreach ($days as $n => $sites) {
            $clean[] = ['day' => $n + 1, 'theme' => '', 'stops' => array_map(fn (Site $s, $i) => [
                'site_id' => $s->id, 'arrive' => sprintf('%02d:00', 9 + $i), 'depart' => sprintf('%02d:45', 9 + $i),
                'note' => '', 'stay' => false,
            ], $sites, array_keys($sites))];
        }

        $trip = SavedTrip::create([
            'user_id'   => ($owner ?? $this->traveller)->id,
            'status'    => 'generated',
            'days'      => count($days),
            'filters'   => [],
            'itinerary' => app(ItineraryAssembler::class)->rehydrate(['trip' => ['title' => 'Malvan']], $clean, null, []),
        ]);
        // Old enough that a bumped updated_at would show.
        SavedTrip::whereKey($trip->id)->update(['updated_at' => now()->subDays(3)]);

        return $trip->fresh();
    }

    private function google(int $status = 200): void
    {
        Http::fake([self::GOOGLE => Http::response($status === 200 ? [
            'routes' => [[
                'distanceMeters' => 14650,
                'duration'       => '1930s',
                'polyline'       => ['encodedPolyline' => '_p~iF~ps|U_ulLnnqC_mqNvxq`@'],
                'legs'           => [
                    ['distanceMeters' => 2300, 'duration' => '420s'],
                    ['distanceMeters' => 12350, 'duration' => '1510s'],
                ],
            ]],
        ] : ['error' => ['code' => $status]], $status)]);
    }

    private function route(?int $day = 1, ?User $as = null, ?int $tripId = null)
    {
        return $this->actingAs($as ?? $this->traveller, 'api')->postJson('/api/v2/trip/dayRoute', [
            'trip_id' => $tripId ?? $this->trip->id,
            'day'     => $day,
        ]);
    }

    public function test_the_day_comes_back_along_the_roads_through_its_places_in_order(): void
    {
        $this->google();

        $road = $this->assertApiSuccess($this->route())->json('data.road');

        $this->assertSame('google', $road['source']);
        $this->assertSame('_p~iF~ps|U_ulLnnqC_mqNvxq`@', $road['polyline']);
        $this->assertEquals(14.7, $road['distance_km']);
        $this->assertSame(33, $road['minutes']);
        // The well has no position, so the road runs fort → beach → temple.
        $this->assertSame([
            ['from_site_id' => $this->fort->id, 'to_site_id' => $this->beach->id, 'distance_km' => 2.3, 'minutes' => 7],
            ['from_site_id' => $this->beach->id, 'to_site_id' => $this->temple->id, 'distance_km' => 12.4, 'minutes' => 26],
        ], $road['legs']);

        Http::assertSent(function (Request $request) {
            $body = $request->data();

            return $request->hasHeader('X-Goog-Api-Key', 'test-routes-key')
                && str_contains($request->header('X-Goog-FieldMask')[0], 'routes.polyline.encodedPolyline')
                && $body['origin']['location']['latLng'] == ['latitude' => 16.0423, 'longitude' => 73.461]
                && $body['destination']['location']['latLng'] == ['latitude' => 16.065, 'longitude' => 73.475]
                && count($body['intermediates']) === 1
                && $body['travelMode'] === 'DRIVE'
                && $body['routingPreference'] === 'TRAFFIC_UNAWARE';
        });
    }

    public function test_google_is_asked_once_and_the_route_is_kept_on_the_plan(): void
    {
        $this->google();

        $first  = $this->route()->json('data.road');
        $second = $this->route()->json('data.road');

        // assertEquals: the JSON column stores keys in its own order.
        $this->assertEquals($first, $second);
        Http::assertSentCount(1);

        $trip = $this->trip->fresh();
        $this->assertEquals($first, $trip->itinerary['days'][0]['road']);
        // Looking at a map is not a change to the trip.
        $this->assertTrue($trip->updated_at->lt(now()->subDay()));

        // A reopened trip carries it, so the app draws it without asking.
        $this->assertEquals(
            $first,
            $this->actingAs($this->traveller, 'api')
                ->postJson('/api/v2/trip/getTrip', ['trip_id' => $this->trip->id])
                ->json('data.itinerary.days.0.road')
        );
    }

    public function test_an_edit_that_changes_the_day_asks_again(): void
    {
        $this->google();
        $this->route();

        $this->assertApiSuccess($this->actingAs($this->traveller, 'api')->postJson('/api/v2/trip/updatePlan', [
            'trip_id' => $this->trip->id,
            'days'    => [['stops' => [
                ['site_id' => $this->temple->id, 'arrive' => '09:00', 'depart' => '09:45'],
                ['site_id' => $this->beach->id, 'arrive' => '10:00', 'depart' => '10:45'],
                ['site_id' => $this->fort->id, 'arrive' => '11:00', 'depart' => '11:45'],
            ]]],
        ]));
        $this->assertArrayNotHasKey('road', $this->trip->fresh()->itinerary['days'][0]);

        $this->route();

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r->data()['origin']['location']['latLng']['latitude'] === 16.065);
    }

    public function test_another_trip_through_the_same_places_reuses_the_answer(): void
    {
        $this->google();
        $this->route();

        $other = $this->tripThrough([[$this->fort, $this->beach, $this->temple]]);
        $road  = $this->assertApiSuccess($this->route(1, null, $other->id))->json('data.road');

        $this->assertSame('_p~iF~ps|U_ulLnnqC_mqNvxq`@', $road['polyline']);
        Http::assertSentCount(1);
    }

    public function test_without_a_key_there_is_no_road_and_google_is_not_asked(): void
    {
        config(['services.google_routes.key' => null]);
        Http::fake();

        $response = $this->assertApiSuccess($this->route());

        $this->assertNull($response->json('data.road'));
        Http::assertNothingSent();
    }

    public function test_when_google_fails_the_map_falls_back_and_nothing_is_kept(): void
    {
        $this->google(500);

        $this->assertNull($this->assertApiSuccess($this->route())->json('data.road'));
        $this->assertArrayNotHasKey('road', $this->trip->fresh()->itinerary['days'][0]);

        // A failure is not remembered: the next look asks again.
        $this->route();
        Http::assertSentCount(2);
    }

    public function test_the_monthly_cap_stops_asking(): void
    {
        config(['services.google_quota.routes_compute_essentials' => 1]);
        $this->google();

        $this->route();
        $other = $this->tripThrough([[$this->temple, $this->fort]]);

        $this->assertNull($this->route(1, null, $other->id)->json('data.road'));
        Http::assertSentCount(1);
    }

    public function test_a_day_with_fewer_than_two_places_on_the_map_has_no_road(): void
    {
        Http::fake();
        $trip = $this->tripThrough([[$this->fort, $this->nowhere]]);

        $this->assertNull($this->assertApiSuccess($this->route(1, null, $trip->id))->json('data.road'));
        // A day the plan does not have.
        $this->assertNull($this->assertApiSuccess($this->route(5))->json('data.road'));
        Http::assertNothingSent();
    }

    public function test_only_the_owner_and_only_a_generated_trip(): void
    {
        Http::fake();

        $stranger = $this->userWithRole('user');
        $this->assertSame('trip_not_found', $this->assertApiFailure($this->route(1, $stranger))->json('data.reason'));

        $draft = $this->tripThrough([[$this->fort, $this->beach]]);
        $draft->update(['status' => 'draft']);
        $this->assertSame('trip_not_found', $this->assertApiFailure($this->route(1, null, $draft->id))->json('data.reason'));

        $this->assertApiFailure($this->route(null));
        Http::assertNothingSent();
    }

    // ── Navigating to the next stop ──────────────────────────────────────────

    private function nav(int $siteId, float $lat, float $lng, ?User $as = null, ?int $tripId = null)
    {
        return $this->actingAs($as ?? $this->traveller, 'api')->postJson('/api/v2/trip/navRoute', [
            'trip_id'   => $tripId ?? $this->trip->id,
            'site_id'   => $siteId,
            'latitude'  => $lat,
            'longitude' => $lng,
        ]);
    }

    public function test_navigating_gives_the_road_from_where_you_are_to_the_next_stop(): void
    {
        $this->google();

        $road = $this->assertApiSuccess($this->nav($this->beach->id, 16.04001, 73.45001))->json('data.road');

        $this->assertSame('_p~iF~ps|U_ulLnnqC_mqNvxq`@', $road['polyline']);
        Http::assertSent(function (Request $request) {
            $body = $request->data();

            // The position is rounded to ~100 m; the place is the one asked for.
            return $body['origin']['location']['latLng'] == ['latitude' => 16.04, 'longitude' => 73.45]
                && $body['destination']['location']['latLng'] == ['latitude' => 16.056, 'longitude' => 73.47]
                && $body['intermediates'] === [];
        });

        // A few metres on, the same answer comes from the cache.
        $this->nav($this->beach->id, 16.04012, 73.45018);
        Http::assertSentCount(1);
    }

    public function test_navigating_only_to_a_place_in_your_own_trip_and_not_from_afar(): void
    {
        Http::fake();
        $elsewhere = $this->place('Somewhere Else', 16.1, 73.5, $this->town('Kudal'));

        // Not in this trip: no road, and Google is not asked.
        $this->assertNull($this->assertApiSuccess($this->nav($elsewhere->id, 16.04, 73.45))->json('data.road'));
        // A place with no position.
        $this->assertNull($this->assertApiSuccess($this->nav($this->nowhere->id, 16.04, 73.45))->json('data.road'));
        // From Pune, ~300 km away.
        $this->assertNull($this->assertApiSuccess($this->nav($this->beach->id, 18.52, 73.85))->json('data.road'));
        // Someone else's trip.
        $stranger = $this->userWithRole('user');
        $this->assertSame('trip_not_found', $this->assertApiFailure($this->nav($this->beach->id, 16.04, 73.45, $stranger))->json('data.reason'));
        // Malformed position: refused in the trip endpoints' own envelope.
        $this->assertApiFailure($this->nav($this->beach->id, 123.0, 73.45));

        Http::assertNothingSent();
    }

    public function test_navigating_without_a_key_draws_a_straight_line(): void
    {
        config(['services.google_routes.key' => null]);
        Http::fake();

        $this->assertNull($this->assertApiSuccess($this->nav($this->beach->id, 16.04, 73.45))->json('data.road'));
        Http::assertNothingSent();
    }

    /**
     * Google as it answers near an island fort: no route (an empty body, not
     * an error) to or from anywhere south of SHORE_LAT, and otherwise a route
     * of 1 km and 2 min a leg, drawn straight through the points asked.
     */
    private function islandGoogle(): void
    {
        Http::fake(function (Request $request) {
            $body   = $request->data();
            $points = array_map(
                fn ($p) => ['lat' => $p['location']['latLng']['latitude'], 'lng' => $p['location']['latLng']['longitude']],
                array_merge([$body['origin']], $body['intermediates'] ?? [], [$body['destination']])
            );

            foreach ($points as $point) {
                if ($point['lat'] < self::SHORE_LAT) {
                    return Http::response([], 200);
                }
            }

            $legs = count($points) - 1;

            return Http::response(['routes' => [[
                'distanceMeters' => 1000 * $legs,
                'duration'       => (120 * $legs) . 's',
                'polyline'       => ['encodedPolyline' => Polyline::encode($points)],
                'legs'           => array_fill(0, $legs, ['distanceMeters' => 1000, 'duration' => '120s']),
            ]]]);
        });
    }

    public function test_a_day_through_an_island_fort_is_drawn_by_road_on_land_and_dashed_over_the_water(): void
    {
        $this->islandGoogle();
        // Inside the fort, a couple of hundred metres from its gate.
        $shrine = $this->place('Shivrajeshwar Temple', 16.0410, 73.4605, Site::find($this->fort->parent_id));
        $trip   = $this->tripThrough([[$this->fort, $shrine, $this->beach, $this->temple]]);

        $road = $this->assertApiSuccess($this->route(1, null, $trip->id))->json('data.road');

        // Not one line for the day: an app that only knows that keeps its straight lines.
        $this->assertNull($road['polyline']);
        $this->assertSame([false, false, true, true], array_column($road['pieces'], 'by_road'));

        $lines = array_map(fn ($p) => Polyline::decode($p['polyline']), $road['pieces']);
        // Gate to shrine on foot; shrine over the water to where the road
        // begins on the mainland; then by road to the beach and the temple.
        $this->assertEquals([['lat' => 16.0423, 'lng' => 73.461], ['lat' => 16.041, 'lng' => 73.4605]], $lines[0]);
        $this->assertEquals(['lat' => 16.041, 'lng' => 73.4605], $lines[1][0]);
        $this->assertEquals(end($lines[1]), $lines[2][0]);
        $this->assertGreaterThan(self::SHORE_LAT, $lines[2][0]['lat']);
        $this->assertEquals(['lat' => 16.056, 'lng' => 73.47], end($lines[2]));

        // Only a leg driven end to end has a road distance; the day's total is what is driven.
        $this->assertSame([null, null, 1], array_map(fn ($l) => $l['distance_km'] === null ? null : (int) $l['distance_km'], $road['legs']));
        $this->assertEquals(2.0, $road['distance_km']);
        $this->assertSame(4, $road['minutes']);

        // The whole day, then each leg, and the shrine's leg again from 0.6 km
        // (still at sea) and 1.2 km (ashore) along.
        Http::assertSentCount(6);

        // Kept like any other road: the next look asks nothing.
        $this->assertCount(4, $trip->fresh()->itinerary['days'][0]['road']['pieces']);
        $this->route(1, null, $trip->id);
        Http::assertSentCount(6);
    }

    public function test_a_day_no_car_can_drive_any_of_is_straight_and_not_asked_about_again(): void
    {
        $this->islandGoogle();
        $shrine = $this->place('Shivrajeshwar Temple', 16.0410, 73.4605, Site::find($this->fort->parent_id));
        $trip   = $this->tripThrough([[$this->fort, $shrine]]);

        $this->assertNull($this->assertApiSuccess($this->route(1, null, $trip->id))->json('data.road'));
        // The day, then its one leg — too short to try from further along.
        Http::assertSentCount(2);
        $this->assertArrayNotHasKey('road', $trip->fresh()->itinerary['days'][0]);

        // Google said there is no road; it is not asked again on every look.
        $this->assertNull($this->route(1, null, $trip->id)->json('data.road'));
        Http::assertSentCount(2);
    }

    public function test_when_google_fails_part_way_nothing_is_kept_and_the_next_look_asks_again(): void
    {
        Http::fake([self::GOOGLE => Http::sequence()
            ->push([], 200)->push(['error' => ['code' => 500]], 500)
            ->push([], 200)->push(['error' => ['code' => 500]], 500)]);
        $trip = $this->tripThrough([[$this->fort, $this->beach]]);

        $this->assertNull($this->route(1, null, $trip->id)->json('data.road'));
        $this->assertNull($this->route(1, null, $trip->id)->json('data.road'));

        Http::assertSentCount(4);
        $this->assertArrayNotHasKey('road', $trip->fresh()->itinerary['days'][0]);
    }

    public function test_a_day_spends_a_bounded_number_of_requests_finding_its_roads(): void
    {
        Http::fake([self::GOOGLE => Http::response([], 200)]);
        $town = Site::find($this->fort->parent_id);
        // Six places about 3 km apart, none of which Google can reach.
        $places = array_map(fn ($i) => $this->place("Rock {$i}", 16.10 + 0.03 * $i, 73.50, $town), range(0, 5));
        $trip   = $this->tripThrough([$places]);

        $this->assertNull($this->route(1, null, $trip->id)->json('data.road'));
        Http::assertSentCount(DayRoute::MAX_ASKS_PER_DAY);
    }

    public function test_navigating_to_an_island_fort_asks_once_and_draws_a_straight_line(): void
    {
        $this->islandGoogle();

        $this->assertNull($this->assertApiSuccess($this->nav($this->fort->id, 16.0600, 73.4700))->json('data.road'));
        $this->assertNull($this->nav($this->fort->id, 16.0600, 73.4700)->json('data.road'));

        // No leg-by-leg search on the way: it would be repeated at every turn.
        Http::assertSentCount(1);
    }

    public function test_polylines_are_google_encoded(): void
    {
        $points = [['lat' => 38.5, 'lng' => -120.2], ['lat' => 40.7, 'lng' => -120.95], ['lat' => 43.252, 'lng' => -126.453]];

        // Google's own example.
        $this->assertSame('_p~iF~ps|U_ulLnnqC_mqNvxq`@', Polyline::encode($points));
        $this->assertEquals($points, Polyline::decode('_p~iF~ps|U_ulLnnqC_mqNvxq`@'));
        $this->assertSame([], Polyline::decode(''));
    }

    public function test_a_place_moved_since_the_trip_was_planned_is_shown_where_it_is_now(): void
    {
        // The temple's pin was in the sea when the trip was planned; it has
        // been put right since (by hand, or from Google).
        $this->temple->forceFill(['latitude' => 16.0762848, 'longitude' => 73.464978])->save();
        $this->google();

        $itinerary = $this->assertApiSuccess($this->actingAs($this->traveller, 'api')
            ->postJson('/api/v2/trip/getTrip', ['trip_id' => $this->trip->id]))->json('data.itinerary');
        $temple = collect($itinerary['days'][0]['stops'])->firstWhere('site.id', $this->temple->id);
        $this->assertEquals([16.0762848, 73.464978], [(float) $temple['site']['latitude'], (float) $temple['site']['longitude']]);

        // A place with no position keeps none; nothing is made up for it.
        $well = collect($itinerary['days'][0]['stops'])->firstWhere('site.id', $this->nowhere->id);
        $this->assertNull($well['site']['latitude'] ?? null);

        $this->assertApiSuccess($this->route());
        Http::assertSent(fn (Request $r) => $r->data()['destination']['location']['latLng'] == ['latitude' => 16.076285, 'longitude' => 73.464978]);
    }
}
