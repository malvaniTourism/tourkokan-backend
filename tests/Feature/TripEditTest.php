<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Route;
use App\Models\RouteStops;
use App\Models\SavedTrip;
use App\Models\Site;
use App\Models\TripPlacement;
use App\Models\User;
use App\Services\Trip\ItineraryAssembler;
use Tests\ApiTestCase;

/**
 * Editing a generated plan (trip/updatePlan): the traveller reorders places,
 * moves them between days, takes them out, adds new ones and sets times. The
 * app sends the whole arrangement back; the server checks every place and
 * rebuilds the stops and legs from its own rows. See App\Services\Trip\TripEditor.
 */
class TripEditTest extends ApiTestCase
{
    private User $traveller;
    private Site $malvan;
    private Site $fort;
    private Site $beach;
    private Site $temple;
    private Site $market;
    private Site $jetty;
    private Site $homestay;
    private Site $extra;
    private SavedTrip $trip;

    protected function setUp(): void
    {
        parent::setUp();

        $this->traveller = $this->userWithRole('user');
        $this->traveller->forceFill(['email_verified_at' => now()])->save();
        $this->traveller = $this->traveller->fresh();

        $this->malvan   = $this->town('Malvan');
        $this->fort     = $this->place('Sindhudurg Fort', 16.0423, 73.4610);
        $this->beach    = $this->place('Chivla Beach', 16.0560, 73.4700);
        $this->temple   = $this->place('Rameshwar Temple', 16.0650, 73.4750);
        $this->market   = $this->place('Malvan Market', 16.0600, 73.4680);
        $this->jetty    = $this->place('Malvan Jetty', 16.0580, 73.4660);
        $this->homestay = $this->place('Sagar Homestay', 16.0590, 73.4690);
        // Listed, approved, and not in the plan: what a traveller may add.
        $this->extra    = $this->place('Tarkarli Beach', 16.0280, 73.4850);

        $this->trip = $this->generatedTrip();
    }

    private function place(string $name, float $lat, float $lng, string $status = 'approved'): Site
    {
        $site = (new Site)->forceFill([
            'name' => $name, 'mr_name' => $name, 'description' => 'A Kokan place used for testing purposes.',
            'status' => true, 'submission_status' => $status, 'latitude' => $lat, 'longitude' => $lng,
            'parent_id' => $this->malvan->id,
        ]);
        $site->save();

        return $site;
    }

    /**
     * A two-day plan, stored the way the planner stores one: day one the fort,
     * the beach and a night at the homestay; day two the temple, the market
     * and the jetty. The traveller picked the fort; the planner wrote notes.
     */
    private function generatedTrip(): SavedTrip
    {
        $stop = fn (Site $s, string $arrive, ?string $depart, string $note = '', bool $stay = false) => [
            'site_id' => $s->id, 'arrive' => $arrive, 'depart' => $depart, 'note' => $note, 'stay' => $stay,
        ];

        $itinerary = app(ItineraryAssembler::class)->rehydrate(
            ['trip' => ['title' => 'Malvan coast', 'summary' => 'Forts and beaches'], 'warnings' => ['Carry cash.']],
            [
                ['day' => 1, 'theme' => 'Sea fort', 'stops' => [
                    $stop($this->fort, '09:00', '11:00', 'Take the first boat.'),
                    $stop($this->beach, '11:30', '13:00', 'Swim before lunch.'),
                    $stop($this->homestay, '18:00', null, '', true),
                ]],
                ['day' => 2, 'theme' => 'Town', 'stops' => [
                    $stop($this->temple, '09:00', '10:00'),
                    $stop($this->market, '10:30', '11:30'),
                    $stop($this->jetty, '12:00', '13:00'),
                ]],
            ],
            null,
            [$this->fort->id],
        );
        $itinerary['arrival'] = ['mode' => 'train', 'from' => 'Kudal', 'at' => '08:00', 'onward' => null];

        $trip = SavedTrip::create([
            'user_id'   => $this->traveller->id,
            'status'    => 'generated',
            'days'      => 2,
            'filters'   => ['town_site_ids' => [$this->malvan->id]],
            'itinerary' => $itinerary,
        ]);
        TripPlacement::recordFor($trip);

        return $trip;
    }

    /** The plan as the app holds it, as the payload it would send unchanged. */
    private function arrangement(): array
    {
        return array_map(fn ($day) => [
            'stops' => array_map(fn ($stop) => [
                'site_id' => $stop['site']['id'],
                'arrive'  => $stop['arrive'],
                'depart'  => $stop['depart'],
                'stay'    => (bool) $stop['stay'],
            ], $day['stops']),
        ], $this->trip->fresh()->itinerary['days']);
    }

    private function save(array $days, ?User $as = null, ?int $tripId = null)
    {
        return $this->actingAs($as ?? $this->traveller, 'api')->postJson('/api/v2/trip/updatePlan', [
            'trip_id' => $tripId ?? $this->trip->id,
            'days'    => $days,
        ]);
    }

    private function names(array $day): array
    {
        return array_map(fn ($stop) => $stop['site']['name'], $day['stops']);
    }

    private function refused(array $days, string $reason): void
    {
        $before   = $this->trip->fresh()->itinerary;
        $response = $this->assertApiFailure($this->save($days));

        $this->assertSame($reason, $response->json('data.reason'));
        $this->assertEquals($before, $this->trip->fresh()->itinerary, 'a refused edit leaves the plan as it was');
    }

    public function test_places_are_reordered_within_a_day_and_the_legs_follow(): void
    {
        $days = $this->arrangement();
        $days[1]['stops'] = [
            ['site_id' => $this->jetty->id, 'arrive' => '09:00', 'depart' => '10:00'],
            ['site_id' => $this->temple->id, 'arrive' => '10:20', 'depart' => '11:20'],
            ['site_id' => $this->market->id, 'arrive' => '11:40', 'depart' => '12:40'],
        ];

        $plan = $this->assertApiSuccess($this->save($days))->json('data.itinerary');

        $this->assertSame(['Malvan Jetty', 'Rameshwar Temple', 'Malvan Market'], $this->names($plan['days'][1]));
        $this->assertSame(['10:20', '11:20'], [$plan['days'][1]['stops'][1]['arrive'], $plan['days'][1]['stops'][1]['depart']]);
        $this->assertSame(
            [[$this->jetty->id, $this->temple->id], [$this->temple->id, $this->market->id]],
            array_map(fn ($leg) => [$leg['from_site_id'], $leg['to_site_id']], $plan['days'][1]['legs'])
        );
        // Day one was not touched and reads as it did.
        $this->assertSame(['Sindhudurg Fort', 'Chivla Beach', 'Sagar Homestay'], $this->names($plan['days'][0]));
        $this->assertNotNull($plan['edited_at']);

        // Saved, and what the saved-trip screen reopens.
        $reopened = $this->assertApiSuccess($this->actingAs($this->traveller, 'api')
            ->postJson('/api/v2/trip/getTrip', ['trip_id' => $this->trip->id]))->json('data.itinerary');
        $this->assertSame(['Malvan Jetty', 'Rameshwar Temple', 'Malvan Market'], $this->names($reopened['days'][1]));
    }

    public function test_a_place_moves_to_another_day_keeping_its_note_and_badge(): void
    {
        $days = $this->arrangement();
        $fort = array_shift($days[0]['stops']);
        $days[1]['stops'][] = ['site_id' => $fort['site_id'], 'arrive' => '14:00', 'depart' => '16:00'];
        $days[0]['stops'][0]['arrive'] = '09:00';

        $plan = $this->assertApiSuccess($this->save($days))->json('data.itinerary');

        $this->assertSame(['Chivla Beach', 'Sagar Homestay'], $this->names($plan['days'][0]));
        $moved = end($plan['days'][1]['stops']);
        $this->assertSame('Sindhudurg Fort', $moved['site']['name']);
        $this->assertSame('Take the first boat.', $moved['note']);
        $this->assertTrue($moved['site']['picked']);
        $this->assertTrue($plan['days'][0]['stops'][1]['stay'], 'the night stays the close of day one');
    }

    public function test_a_removed_place_stops_counting_as_an_appearance(): void
    {
        $days = $this->arrangement();
        array_splice($days[1]['stops'], 1, 1);

        $plan = $this->assertApiSuccess($this->save($days))->json('data.itinerary');

        $this->assertSame(['Rameshwar Temple', 'Malvan Jetty'], $this->names($plan['days'][1]));
        $this->assertSame(0, TripPlacement::where('trip_id', $this->trip->id)->where('site_id', $this->market->id)->count());
        $this->assertSame(5, TripPlacement::where('trip_id', $this->trip->id)->count());
    }

    public function test_a_listed_place_can_be_added_and_is_marked_as_the_travellers_own(): void
    {
        $days = $this->arrangement();
        $days[1]['stops'][] = ['site_id' => $this->extra->id, 'arrive' => '14:00', 'depart' => '15:30'];

        $plan  = $this->assertApiSuccess($this->save($days))->json('data.itinerary');
        $added = end($plan['days'][1]['stops']);

        $this->assertSame('Tarkarli Beach', $added['site']['name']);
        $this->assertTrue($added['site']['picked']);
        $this->assertSame('', $added['note']);
        // Read through withPlaceFacts like any saved plan.
        $this->assertSame('Malvan', $added['site']['town']);
        $this->assertSame(1, TripPlacement::where('trip_id', $this->trip->id)->where('site_id', $this->extra->id)->count());
    }

    public function test_the_bus_between_new_neighbours_is_found(): void
    {
        $route = Route::create([
            'name' => 'Malvan - Jetty', 'route_no' => 'MLV-7', 'source_place_id' => $this->temple->id,
            'destination_place_id' => $this->jetty->id, 'start_time' => '09:15:00', 'end_time' => '09:45:00', 'status' => true,
        ]);
        foreach ([[$this->temple, '09:15:00'], [$this->jetty, '09:45:00']] as $i => [$site, $time]) {
            RouteStops::create([
                'route_id' => $route->id, 'site_id' => $site->id, 'serial_no' => $i + 1,
                'arr_time' => $time, 'dept_time' => $time, 'distance' => $i * 5,
            ]);
        }

        $days = $this->arrangement();
        $days[1]['stops'] = [
            ['site_id' => $this->temple->id, 'arrive' => '08:00', 'depart' => '09:00'],
            ['site_id' => $this->jetty->id, 'arrive' => '10:00', 'depart' => '11:00'],
            ['site_id' => $this->market->id, 'arrive' => '11:30', 'depart' => '12:30'],
        ];

        $legs = $this->assertApiSuccess($this->save($days))->json('data.itinerary.days.1.legs');

        $this->assertSame('bus', $legs[0]['mode']);
        $this->assertSame('09:15', $legs[0]['bus'][0]['depart']);
        $this->assertSame('road', $legs[1]['mode']);
    }

    public function test_what_is_not_about_the_order_of_places_stands(): void
    {
        $plan = $this->assertApiSuccess($this->save($this->arrangement()))->json('data.itinerary');

        $this->assertSame('Malvan coast', $plan['trip']['title']);
        $this->assertSame('Kudal', $plan['arrival']['from']);
        $this->assertSame(['Carry cash.'], $plan['warnings']);
        $this->assertSame(['Sea fort', 'Town'], array_column($plan['days'], 'theme'));
    }

    public function test_a_pasted_pin_survives_an_edit(): void
    {
        $itinerary = $this->trip->itinerary;
        $itinerary['days'][1]['stops'][] = [
            'arrive' => '14:00', 'depart' => '15:00', 'note' => '', 'stay' => false,
            'site' => ['id' => -1, 'name' => 'Aunt\'s house', 'custom' => true, 'picked' => true,
                'latitude' => 16.07, 'longitude' => 73.48, 'categories' => []],
        ];
        $this->trip->forceFill(['itinerary' => $itinerary])->save();

        $days = $this->arrangement();
        $pin  = array_pop($days[1]['stops']);
        array_unshift($days[1]['stops'], ['site_id' => -1, 'arrive' => '08:00', 'depart' => '08:45']);

        $plan = $this->assertApiSuccess($this->save($days))->json('data.itinerary');
        $first = $plan['days'][1]['stops'][0];

        $this->assertSame(-1, $pin['site_id']);
        $this->assertSame('Aunt\'s house', $first['site']['name']);
        $this->assertTrue($first['site']['custom']);
        $this->assertSame(16.07, (float) $first['site']['latitude']);
        $this->assertSame('road', $plan['days'][1]['legs'][0]['mode']);
    }

    public function test_a_place_that_is_not_listed_cannot_be_added(): void
    {
        $pending = $this->place('Hidden Cove', 16.05, 73.47, 'pending');

        foreach ([$pending->id, 999999, -5] as $id) {
            $days = $this->arrangement();
            $days[1]['stops'][] = ['site_id' => $id, 'arrive' => '14:00', 'depart' => '15:00'];
            $this->refused($days, 'place_unavailable');
        }
    }

    public function test_a_place_cannot_be_visited_twice(): void
    {
        $days = $this->arrangement();
        $days[1]['stops'][] = ['site_id' => $this->fort->id, 'arrive' => '14:00', 'depart' => '15:00'];

        $this->refused($days, 'already_in_plan');
    }

    public function test_every_day_keeps_a_place_and_the_days_stay_as_planned(): void
    {
        $days = $this->arrangement();
        $days[1]['stops'] = [];
        $this->assertApiFailure($this->save($days));

        $days = $this->arrangement();
        $days[0]['stops'] = [$days[0]['stops'][2]];
        $this->refused($days, 'empty_day');

        $this->refused([$this->arrangement()[0]], 'days_changed');
    }

    public function test_a_night_closes_its_day_and_only_where_they_were_staying(): void
    {
        $days = $this->arrangement();
        $days[0]['stops'] = [$days[0]['stops'][2], $days[0]['stops'][0], $days[0]['stops'][1]];
        $days[0]['stops'][0]['arrive'] = '08:00';
        $this->refused($days, 'stay_not_last');

        $days = $this->arrangement();
        $days[1]['stops'][2]['stay'] = true;
        $this->refused($days, 'not_a_stay');
    }

    public function test_times_that_overlap_are_refused(): void
    {
        $days = $this->arrangement();
        $days[1]['stops'][1]['arrive'] = '09:30';
        $this->refused($days, 'times_out_of_order');

        $days = $this->arrangement();
        $days[1]['stops'][1]['depart'] = '10:00';
        $this->refused($days, 'times_out_of_order');

        $days = $this->arrangement();
        $days[1]['stops'][0]['arrive'] = '9am';
        $this->assertApiFailure($this->save($days));
    }

    public function test_only_the_travellers_own_generated_trip_can_be_edited(): void
    {
        $stranger = $this->userWithRole('user');
        $this->assertSame('trip_not_found', $this->assertApiFailure($this->save($this->arrangement(), $stranger))->json('data.reason'));

        $draft = SavedTrip::create(['user_id' => $this->traveller->id, 'status' => 'draft', 'days' => 2]);
        $this->assertApiFailure($this->save($this->arrangement(), null, $draft->id));
    }

    public function test_places_to_add_come_from_around_the_trips_own_towns(): void
    {
        // Somewhere worth visiting, and an office that is not.
        $interest = Category::create(['name' => 'Tourist interest', 'mr_name' => 'पर्यटन', 'code' => 'tourist_interest', 'icon' => '', 'status' => true]);
        $beach    = Category::create(['name' => 'Beach', 'mr_name' => 'समुद्रकिनारा', 'code' => 'beach', 'icon' => '', 'status' => true, 'parent_id' => $interest->id]);
        $office   = Category::create(['name' => 'Grampanchayat', 'mr_name' => 'ग्रामपंचायत', 'code' => 'grampanchayat', 'icon' => '', 'status' => true]);
        $this->extra->categories()->attach($beach->id);
        $this->place('Tarkarli Grampanchayat', 16.03, 73.48)->categories()->attach($office->id);

        $offered = fn (array $body) => array_column($this->assertApiSuccess($this->actingAs($this->traveller, 'api')
            ->postJson('/api/v2/trip/places', ['trip_id' => $this->trip->id] + $body))->json('data.places'), 'name');

        $this->assertSame(['Tarkarli Beach'], $offered([]));
        $this->assertSame(['Tarkarli Beach'], $offered(['search' => 'Tarkarli']));

        $response = $this->assertApiSuccess($this->actingAs($this->traveller, 'api')->postJson('/api/v2/trip/places', [
            'trip_id' => $this->trip->id, 'search' => 'Tarkarli',
        ]));

        $this->assertSame(['Tarkarli Beach'], array_column($response->json('data.places'), 'name'));

        // Somebody else's trip gives them nothing to browse.
        $stranger = $this->userWithRole('user');
        $this->assertApiFailure($this->actingAs($stranger, 'api')->postJson('/api/v2/trip/places', [
            'trip_id' => $this->trip->id,
        ]));
    }
}
