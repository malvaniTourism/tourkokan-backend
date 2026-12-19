<?php

namespace Tests\Feature;

use App\Models\Favourite;
use App\Models\SavedTrip;
use App\Models\Site;
use App\Models\TripPlacement;
use App\Models\User;
use Tests\ApiTestCase;

/**
 * "Build my own trip": the cart becomes the shortlist, the traveller puts
 * confirmed places on their own days, and nothing is asked of a model or
 * charged. See App\Services\Trip\OwnTrip.
 */
class OwnTripTest extends ApiTestCase
{
    private User $traveller;
    private Site $malvan;
    private Site $fort;
    private Site $beach;
    private Site $temple;

    protected function setUp(): void
    {
        parent::setUp();

        // Deliberately NOT email-verified: building by hand is free, so it
        // must not sit behind the gate the AI plan does.
        $this->traveller = $this->userWithRole('user');

        $this->malvan = $this->town('Malvan');
        $this->fort   = $this->place('Sindhudurg Fort', 16.0423, 73.4610);
        $this->beach  = $this->place('Chivla Beach', 16.0560, 73.4700);
        $this->temple = $this->place('Rameshwar Temple', 16.0650, 73.4750);
    }

    private function place(string $name, float $lat, float $lng, string $status = 'approved'): Site
    {
        $site = (new Site)->forceFill([
            'name' => $name, 'mr_name' => $name, 'description' => 'A Kokan place used for testing purposes.',
            'status' => true, 'submission_status' => $status, 'latitude' => $lat, 'longitude' => $lng,
            'parent_id' => $this->malvan->id, 'phone' => '0000000000',
        ]);
        $site->save();

        return $site;
    }

    private function call_(string $uri, array $body = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->traveller, 'api')->postJson('/api/v2/trip/' . $uri, $body);
    }

    /** A cart holding the fort and the beach, turned into a three-day trip. */
    private function started(int $days = 3): int
    {
        $this->assertApiSuccess($this->call_('addToCart', ['site_id' => $this->fort->id]));
        $tripId = $this->assertApiSuccess($this->call_('addToCart', ['site_id' => $this->beach->id]))
            ->json('data.trip_id');

        $this->assertApiSuccess($this->call_('startOwn', ['trip_id' => $tripId, 'days' => $days, 'title' => 'Our Malvan trip']));

        return (int) $tripId;
    }

    private function days(array ...$days): array
    {
        return array_map(fn ($ids) => ['stops' => array_map(fn ($id) => ['site_id' => $id], $ids)], $days);
    }

    public function test_the_cart_becomes_an_empty_trip_with_its_places_on_the_shortlist(): void
    {
        $tripId = $this->started();

        $trip = SavedTrip::find($tripId);
        $this->assertSame('generated', $trip->status);
        $this->assertTrue($trip->filters['self_built']);
        $this->assertSame(3, (int) $trip->days);
        $this->assertSame('Our Malvan trip', $trip->title);

        $data = $this->assertApiSuccess($this->call_('getOwn', ['trip_id' => $tripId]))->json('data');
        $this->assertCount(3, $data['itinerary']['days']);
        $this->assertSame([], $data['itinerary']['days'][0]['stops']);
        $this->assertEqualsCanonicalizing(
            [$this->fort->id, $this->beach->id],
            array_column($data['shortlist'], 'id')
        );
        $this->assertSame([], $data['contacted']);
        $this->assertSame('0000000000', $data['shortlist'][0]['phone']);
    }

    public function test_places_go_on_days_in_the_travellers_order_without_times(): void
    {
        $tripId = $this->started();

        $itinerary = $this->assertApiSuccess($this->call_('saveOwn', [
            'trip_id' => $tripId,
            'days'    => $this->days([$this->beach->id, $this->fort->id], [], [$this->temple->id]),
        ]))->json('data.itinerary');

        $this->assertSame(
            [$this->beach->id, $this->fort->id],
            array_column(array_column($itinerary['days'][0]['stops'], 'site'), 'id')
        );
        $this->assertSame([], $itinerary['days'][1]['stops']);
        $this->assertNull($itinerary['days'][0]['stops'][0]['arrive']);
        $this->assertCount(1, $itinerary['days'][0]['legs']);
        $this->assertTrue($itinerary['days'][0]['stops'][0]['site']['picked']);
        // The place card's Call button reads the live number.
        $this->assertSame('0000000000', $itinerary['days'][0]['stops'][0]['site']['phone']);

        // Placements recorded for the places now in the trip.
        $this->assertSame(3, TripPlacement::where('trip_id', $tripId)->count());
        // The shortlist is untouched by confirming.
        $this->assertSame(2, Favourite::inTrip($tripId)->count());
    }

    public function test_days_can_be_added_and_removed(): void
    {
        $tripId = $this->started(2);

        $this->assertApiSuccess($this->call_('saveOwn', [
            'trip_id' => $tripId,
            'days'    => $this->days([$this->fort->id], [], [], [$this->beach->id]),
        ]));
        $this->assertSame(4, (int) SavedTrip::find($tripId)->days);

        $this->assertApiFailure($this->call_('saveOwn', [
            'trip_id' => $tripId,
            'days'    => array_fill(0, 15, ['stops' => []]),
        ]));
    }

    public function test_a_place_twice_or_an_unlisted_place_is_refused(): void
    {
        $tripId = $this->started();
        $hidden = $this->place('Pending Cafe', 16.05, 73.46, 'pending');

        $twice = $this->call_('saveOwn', [
            'trip_id' => $tripId,
            'days'    => $this->days([$this->fort->id], [$this->fort->id]),
        ]);
        $this->assertApiFailure($twice);
        $this->assertSame('already_in_plan', $twice->json('message.reason') ?? $twice->json('data.reason'));

        $this->assertApiFailure($this->call_('saveOwn', [
            'trip_id' => $tripId,
            'days'    => $this->days([$hidden->id]),
        ]));
        $this->assertApiFailure($this->call_('saveOwn', [
            'trip_id' => $tripId,
            'days'    => $this->days([-5]),
        ]));
    }

    public function test_contacted_marks_are_kept_with_the_trip(): void
    {
        $tripId = $this->started();

        $this->assertSame(
            [$this->fort->id],
            $this->assertApiSuccess($this->call_('markContacted', [
                'trip_id' => $tripId, 'site_id' => $this->fort->id, 'contacted' => true,
            ]))->json('data.contacted')
        );
        $this->assertSame(
            [],
            $this->assertApiSuccess($this->call_('markContacted', [
                'trip_id' => $tripId, 'site_id' => $this->fort->id, 'contacted' => false,
            ]))->json('data.contacted')
        );
    }

    public function test_it_shows_in_my_trips_as_built_by_the_traveller_and_the_ai_editor_leaves_it_alone(): void
    {
        $tripId = $this->started();

        $row = collect($this->assertApiSuccess($this->call_('myTrips'))->json('data.trips'))->firstWhere('id', $tripId);
        $this->assertNotNull($row);
        $this->assertTrue($row['self_built']);

        $this->assertTrue($this->assertApiSuccess($this->call_('getTrip', ['trip_id' => $tripId]))->json('data.self_built'));

        $edit = $this->call_('updatePlan', ['trip_id' => $tripId, 'days' => $this->days([$this->fort->id])]);
        $this->assertApiFailure($edit);
    }

    public function test_someone_elses_trip_or_an_ai_plan_cannot_be_reached(): void
    {
        $tripId = $this->started();
        $other  = $this->userWithRole('user');

        $this->assertApiFailure($this->call_('getOwn', ['trip_id' => $tripId], $other));
        $this->assertApiFailure($this->call_('saveOwn', ['trip_id' => $tripId, 'days' => $this->days([])], $other));

        $planned = SavedTrip::create(['user_id' => $this->traveller->id, 'status' => 'generated', 'days' => 1, 'itinerary' => ['days' => []]]);
        $this->assertApiFailure($this->call_('getOwn', ['trip_id' => $planned->id]));
        // Already planned, so it cannot be started again.
        $this->assertApiFailure($this->call_('startOwn', ['trip_id' => $planned->id, 'days' => 2]));
    }

    public function test_places_to_add_are_found_around_the_shortlists_towns(): void
    {
        $tripId = $this->started();

        $places = $this->assertApiSuccess($this->call_('places', ['trip_id' => $tripId]))->json('data.places');

        $this->assertContains($this->temple->id, array_column($places, 'id'));
    }

    public function test_a_trip_started_from_nothing_finds_places_around_the_towns_chosen(): void
    {
        $data = $this->assertApiSuccess($this->call_('startOwn', ['days' => 2, 'town_site_ids' => [$this->malvan->id, 999999]]))
            ->json('data');

        $this->assertSame([$this->malvan->id], $data['town_site_ids']);
        $this->assertSame([], $data['shortlist']);

        $places = $this->assertApiSuccess($this->call_('places', ['trip_id' => $data['trip_id']]))->json('data.places');
        $this->assertContains($this->fort->id, array_column($places, 'id'));

        // Changing the towns later, with the days as they are.
        $this->assertApiSuccess($this->call_('saveOwn', [
            'trip_id' => $data['trip_id'], 'days' => $this->days([], []), 'town_site_ids' => [],
        ]));
        $this->assertSame([], SavedTrip::find($data['trip_id'])->filters['town_site_ids']);
    }
}
