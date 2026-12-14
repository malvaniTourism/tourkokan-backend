<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\SavedTrip;
use App\Models\Site;
use App\Models\User;
use App\Services\Credits\CreditLedger;
use Tests\ApiTestCase;

/**
 * Each listed stop in a plan carries what a site card shows: the town the
 * place belongs to, its rating and a photo — on a fresh plan, and on a saved
 * one reopened from My Trips, which was stored without them.
 */
class TripPlaceFactsTest extends ApiTestCase
{
    private User $traveller;
    private Site $malvan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->traveller = $this->userWithRole('user');
        $this->traveller->forceFill(['email_verified_at' => now()])->save();
        $this->traveller = $this->traveller->fresh();
        app(CreditLedger::class)->grant($this->traveller, 10, 'test');

        $destination = Category::create([
            'name' => 'Destination', 'code' => 'destination', 'icon' => '', 'status' => true,
        ]);
        Category::create([
            'name' => 'City', 'code' => 'city', 'icon' => '', 'status' => true,
            'parent_id' => $destination->id,
        ]);
        $view = Category::create([
            'name' => 'Kokan View', 'code' => 'kokan_view', 'icon' => '', 'status' => true,
        ]);
        Category::create([
            'name' => 'Beach', 'code' => 'beach', 'icon' => '', 'status' => true,
            'parent_id' => $view->id,
        ]);

        $this->malvan = $this->site('Malvan', 'city', 16.06, 73.47);
        $this->malvan->forceFill(['mr_name' => 'मालवण'])->save();
    }

    private function site(string $name, string $code, float $lat, float $lng, ?int $parentId = null): Site
    {
        $site = Site::create([
            'name'              => $name,
            'description'       => 'A Konkan place used for testing place cards in a plan.',
            'user_id'           => $this->traveller->id,
            'status'            => true,
            'submission_status' => 'approved',
            'latitude'          => $lat,
            'longitude'         => $lng,
        ]);

        if ($parentId !== null) {
            $site->forceFill(['parent_id' => $parentId])->save();
        }

        $site->categories()->attach(Category::where('code', $code)->value('id'));

        return $site;
    }

    /** @return array<int,Site> */
    private function beaches(int $count): array
    {
        $made = [];

        for ($i = 0; $i < $count; $i++) {
            $made[] = $this->site("Beach {$i}", 'beach', 16.06 + ($i * 0.002), 73.47, $this->malvan->id);
        }

        return $made;
    }

    private function rate(Site $site, int ...$rates): void
    {
        foreach ($rates as $rate) {
            $site->rating()->create([
                'user_id' => $this->traveller->id,
                'rate'    => $rate,
                'status'  => true,
            ]);
        }
    }

    private function photo(Site $site, string $path): void
    {
        $site->gallery()->create(['title' => 'Photo', 'path' => $path]);
    }

    /** @return array<int,array<string,mixed>> every stop's site, keyed by id */
    private function stopSites(array $itinerary): array
    {
        return collect($itinerary['days'] ?? [])
            ->flatMap(fn ($day) => collect($day['stops'] ?? [])->pluck('site'))
            ->keyBy('id')
            ->all();
    }

    public function test_a_new_plan_carries_each_places_town_rating_and_photo(): void
    {
        [$rated, $pictured] = $this->beaches(4);
        $this->rate($rated, 4, 5);
        $this->photo($pictured, 'sites/beach-1.jpg');

        $response = $this->assertApiSuccess($this->actingAs($this->traveller, 'api')
            ->postJson('/api/v2/trip/plan', [
                'town_site_ids'  => [$this->malvan->id],
                'category_codes' => ['beach'],
                'days'           => 2,
            ]));

        $sites = $this->stopSites($response->json('data.itinerary'));

        $this->assertSame('Malvan', $sites[$rated->id]['town']);
        $this->assertSame('मालवण', $sites[$rated->id]['town_mr']);
        $this->assertEquals(4.5, $sites[$rated->id]['rating_avg_rate']);
        // Nobody rated it: null, so the card hides the row, not "★ 0".
        $this->assertNull($sites[$pictured->id]['rating_avg_rate']);
        $this->assertSame([['path' => 'sites/beach-1.jpg']], $sites[$pictured->id]['gallery']);
        $this->assertSame([], $sites[$rated->id]['gallery']);
    }

    public function test_a_saved_trip_stored_without_them_gets_them_when_opened(): void
    {
        [$beach] = $this->beaches(1);
        $this->rate($beach, 3);
        $this->photo($beach, 'sites/beach-0.jpg');

        // Stored the way plans were before: the site has no town, rating or
        // photo at all.
        $trip = SavedTrip::create([
            'user_id'   => $this->traveller->id,
            'status'    => 'generated',
            'days'      => 1,
            'itinerary' => [
                'trip' => ['title' => 'Old plan', 'summary' => '', 'days' => 1],
                'days' => [[
                    'day'   => 1,
                    'theme' => 'A beach',
                    'stops' => [
                        ['arrive' => '09:00', 'depart' => '10:00', 'note' => '', 'site' => ['id' => $beach->id, 'name' => 'Beach 0']],
                        ['arrive' => '11:00', 'depart' => '12:00', 'note' => '', 'site' => ['id' => -1, 'name' => 'My pin', 'custom' => true]],
                    ],
                    'legs' => [],
                ]],
            ],
        ]);

        $response = $this->assertApiSuccess($this->actingAs($this->traveller, 'api')
            ->postJson('/api/v2/trip/getTrip', ['trip_id' => $trip->id]));

        $sites = $this->stopSites($response->json('data.itinerary'));

        $this->assertSame('Malvan', $sites[$beach->id]['town']);
        $this->assertEquals(3, $sites[$beach->id]['rating_avg_rate']);
        $this->assertSame([['path' => 'sites/beach-0.jpg']], $sites[$beach->id]['gallery']);

        // The traveller's own pin has no row behind it and is left alone.
        $this->assertSame(['id' => -1, 'name' => 'My pin', 'custom' => true], $sites[-1]);

        // Read on the way out, never written back: the stored plan is as it was.
        $this->assertArrayNotHasKey('town', $trip->fresh()->itinerary['days'][0]['stops'][0]['site']);
    }
}
