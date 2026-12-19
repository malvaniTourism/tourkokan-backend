<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Site;
use App\Models\User;
use App\Services\Credits\CreditLedger;
use App\Services\Trip\CandidateFetcher;
use App\Services\Trip\ItineraryAssembler;
use App\Services\Trip\ItineraryCache;
use App\Services\Trip\ItineraryPrompt;
use Tests\ApiTestCase;

/**
 * The two promises the form makes and the plan used to break.
 *
 * "Where will you be": a trip asked for as Malvan and Devgad came back with no
 * Devgad in it, titled after Kankavli. "Suggest a stay": no plan ever said
 * where to sleep, because the model was never told anyone wanted to.
 */
class TripTownsAndStaysTest extends ApiTestCase
{
    private User $traveller;
    private Site $malvan;
    private Site $devgad;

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
        $stay = Category::create([
            'name' => 'Accommodation', 'code' => 'accomodation', 'icon' => '', 'status' => true,
        ]);
        Category::create([
            'name' => 'Homestay', 'code' => 'homestay', 'icon' => '', 'status' => true,
            'parent_id' => $stay->id,
        ]);

        // About 37 km apart: inside each other's search radius, as the real
        // two are, so a search around Malvan reaches Devgad's beaches too.
        $this->malvan = $this->site('Malvan', 'city', 16.06, 73.47);
        $this->devgad = $this->site('Devgad', 'city', 16.38, 73.39);
    }

    private function site(string $name, string $code, float $lat, float $lng): Site
    {
        $site = Site::create([
            'name'              => $name,
            'description'       => 'A Konkan place used for testing towns and stays.',
            'user_id'           => $this->traveller->id,
            'status'            => true,
            'submission_status' => 'approved',
            'latitude'          => $lat,
            'longitude'         => $lng,
        ]);

        $site->categories()->attach(Category::where('code', $code)->value('id'));

        return $site;
    }

    /** @return array<int,Site> */
    private function beachesNear(Site $town, int $count, string $prefix): array
    {
        $made = [];

        for ($i = 0; $i < $count; $i++) {
            $made[] = $this->site(
                "{$prefix} Beach {$i}",
                'beach',
                (float) $town->latitude + ($i * 0.002),
                (float) $town->longitude,
            );
        }

        return $made;
    }

    private function plan(array $filters)
    {
        return $this->actingAs($this->traveller, 'api')
            ->postJson('/api/v2/trip/plan', $filters);
    }

    /** @return array<int,int> every site id the plan names, in order */
    private function stopIds($response): array
    {
        return collect($response->json('data.itinerary.days'))
            ->flatMap(fn ($day) => collect($day['stops'])->pluck('site.id'))
            ->all();
    }

    /** One raw model day, a stop per id from 09:00 on the hour. */
    private function rawDay(int $day, array $ids): array
    {
        return [
            'day'   => $day,
            'theme' => "Day {$day}",
            'stops' => array_map(fn ($id, $n) => [
                'site_id' => $id,
                'arrive'  => sprintf('%02d:00', 9 + $n * 2),
                'depart'  => sprintf('%02d:30', 9 + $n * 2),
                'note'    => 'A stop.',
            ], $ids, array_keys($ids)),
        ];
    }

    // ── Every chosen town gets a stop ────────────────────────────────────────

    public function test_every_chosen_town_appears_even_when_the_model_fills_the_days_elsewhere(): void
    {
        // Twelve beaches at Malvan and two at Devgad. The stand-in model takes
        // the first ten offered, all of them at Malvan, and fills both days
        // to the limit — so Devgad can only get in by taking a place.
        $this->beachesNear($this->malvan, 12, 'Malvan');
        $devgad = array_map(fn ($s) => $s->id, $this->beachesNear($this->devgad, 2, 'Devgad'));

        $response = $this->assertApiSuccess($this->plan([
            'town_site_ids'  => [$this->malvan->id, $this->devgad->id],
            'category_codes' => ['beach'],
            'days'           => 2,
        ]));

        $this->assertNotEmpty(
            array_intersect($devgad, $this->stopIds($response)),
            'A trip asked for as Malvan and Devgad came back with no stop at Devgad'
        );
        $this->assertCount(2, $response->json('data.itinerary.days'));
    }

    public function test_a_missing_town_is_added_where_a_day_has_room(): void
    {
        $malvan = array_map(fn ($s) => $s->id, $this->beachesNear($this->malvan, 4, 'Malvan'));
        [$devgadBeach] = $this->beachesNear($this->devgad, 1, 'Devgad');

        $raw = ['days' => [
            $this->rawDay(1, [$malvan[0], $malvan[1]]),
            $this->rawDay(2, [$malvan[2], $malvan[3]]),
        ]];

        $result = app(ItineraryAssembler::class)->assemble(
            raw: $raw,
            allowedSiteIds: array_merge($malvan, [$devgadBeach->id]),
            days: 2,
            towns: collect([$this->malvan, $this->devgad]),
        );

        $this->assertTrue($result['ok'], 'Assembly failed: ' . ($result['reason'] ?? ''));

        $ids = collect($result['itinerary']['days'])
            ->flatMap(fn ($d) => collect($d['stops'])->pluck('site.id'))
            ->all();

        $this->assertContains($devgadBeach->id, $ids);
        // Added, not swapped: every place the model chose is still there.
        foreach ($malvan as $id) {
            $this->assertContains($id, $ids);
        }
    }

    public function test_one_town_trips_are_left_as_the_model_made_them(): void
    {
        $malvan = array_map(fn ($s) => $s->id, $this->beachesNear($this->malvan, 3, 'Malvan'));
        [$devgadBeach] = $this->beachesNear($this->devgad, 1, 'Devgad');

        $result = app(ItineraryAssembler::class)->assemble(
            raw: ['days' => [$this->rawDay(1, $malvan)]],
            allowedSiteIds: array_merge($malvan, [$devgadBeach->id]),
            days: 1,
            towns: collect([$this->malvan]),
        );

        $this->assertTrue($result['ok']);
        $this->assertCount(3, $result['itinerary']['days'][0]['stops']);
    }

    // ── Somewhere to sleep ───────────────────────────────────────────────────

    public function test_each_night_ends_at_a_stay_when_they_asked_for_one(): void
    {
        $this->beachesNear($this->malvan, 8, 'Malvan');
        $near = $this->site('Sagar Homestay', 'homestay', 16.07, 73.47);
        $this->site('Far Homestay', 'homestay', 16.30, 73.40);

        $response = $this->assertApiSuccess($this->plan([
            'town_site_ids'  => [$this->malvan->id],
            'category_codes' => ['beach'],
            'days'           => 3,
            'stay'           => 'suggest',
        ]));

        $days = $response->json('data.itinerary.days');

        foreach ([0, 1] as $night) {
            $last = end($days[$night]['stops']);
            $this->assertTrue($last['stay'], "Day " . ($night + 1) . " did not end at a stay");
            $this->assertSame($near->id, $last['site']['id'], 'The nearest stay should be chosen');
            $this->assertNull($last['depart']);
        }

        // The last day is the journey home, not a night.
        $this->assertFalse(end($days[2]['stops'])['stay']);

        // A stay is the end of the day, never one of its sights.
        foreach ($days as $day) {
            $stays = collect($day['stops'])->where('stay', true);
            $this->assertLessThanOrEqual(1, $stays->count());
        }
    }

    public function test_a_one_day_trip_that_asked_for_a_stay_gets_one(): void
    {
        $this->beachesNear($this->malvan, 4, 'Malvan');
        $stay = $this->site('Sagar Homestay', 'homestay', 16.07, 73.47);

        $response = $this->assertApiSuccess($this->plan([
            'town_site_ids'  => [$this->malvan->id],
            'category_codes' => ['beach'],
            'days'           => 1,
            'stay'           => 'suggest',
        ]));

        $last = end($response->json('data.itinerary.days')[0]['stops']);

        $this->assertTrue($last['stay']);
        $this->assertSame($stay->id, $last['site']['id']);
    }

    public function test_a_booked_stay_closes_every_night(): void
    {
        $this->beachesNear($this->malvan, 8, 'Malvan');
        $booked = $this->site('Booked Homestay', 'homestay', 16.07, 73.47);

        $response = $this->assertApiSuccess($this->plan([
            'town_site_ids'  => [$this->malvan->id],
            'category_codes' => ['beach'],
            'days'           => 3,
            'stay'           => 'booked',
            'stay_site_id'   => $booked->id,
        ]));

        $days = $response->json('data.itinerary.days');

        $this->assertSame($booked->id, end($days[0]['stops'])['site']['id']);
        $this->assertSame($booked->id, end($days[1]['stops'])['site']['id']);
        // Two nights in one place, and never in the middle of a day.
        $this->assertSame(2, collect($this->stopIds($response))->filter(fn ($id) => $id === $booked->id)->count());
    }

    public function test_the_plan_says_so_when_there_is_nowhere_to_stay(): void
    {
        $this->beachesNear($this->malvan, 8, 'Malvan');

        $response = $this->assertApiSuccess($this->plan([
            'town_site_ids'  => [$this->malvan->id],
            'category_codes' => ['beach'],
            'days'           => 2,
            'stay'           => 'suggest',
        ]));

        $this->assertSame(['no_stay_nearby'], $response->json('data.itinerary.notices'));
        $this->assertFalse(
            collect($response->json('data.itinerary.days'))
                ->flatMap(fn ($d) => $d['stops'])
                ->contains('stay', true)
        );
    }

    public function test_a_stay_is_not_counted_as_a_place_to_visit(): void
    {
        $this->beachesNear($this->malvan, 8, 'Malvan');
        $this->site('Sagar Homestay', 'homestay', 16.07, 73.47);
        $this->site('Tarkarli Homestay', 'homestay', 16.08, 73.47);

        $quote = $this->assertApiSuccess($this->actingAs($this->traveller, 'api')->postJson('/api/v2/trip/quote', [
            'town_site_ids'  => [$this->malvan->id],
            'category_codes' => ['beach'],
            'days'           => 2,
            'stay'           => 'suggest',
        ]));

        $this->assertSame(8, $quote->json('data.candidates'));
    }

    public function test_the_models_own_stay_is_kept_and_moved_to_the_end_of_its_day(): void
    {
        $beaches = array_map(fn ($s) => $s->id, $this->beachesNear($this->malvan, 7, 'Malvan'));
        $stay    = $this->site('Sagar Homestay', 'homestay', 16.07, 73.47);

        // The stay listed first, and five sights after it: the day's full
        // allowance. The stay must neither use up a place nor open the day.
        $day1 = $this->rawDay(1, array_merge([$stay->id], array_slice($beaches, 0, 5)));
        $day1['stops'][0]['note']   = 'Check in and rest.';
        $day1['stops'][0]['arrive'] = '19:30';

        $result = app(ItineraryAssembler::class)->assemble(
            raw: ['days' => [$day1, $this->rawDay(2, array_slice($beaches, 5, 2))]],
            allowedSiteIds: array_merge($beaches, [$stay->id]),
            days: 2,
            stayIds: [$stay->id],
        );

        $this->assertTrue($result['ok'], 'Assembly failed: ' . ($result['reason'] ?? ''));

        $stops = $result['itinerary']['days'][0]['stops'];
        $this->assertCount(6, $stops);
        $this->assertSame($stay->id, end($stops)['site']['id']);
        $this->assertSame('Check in and rest.', end($stops)['note']);
        $this->assertSame('19:30', end($stops)['arrive']);
        $this->assertFalse($stops[0]['stay']);
    }

    public function test_a_stay_never_fills_a_thin_day(): void
    {
        $beaches = array_map(fn ($s) => $s->id, $this->beachesNear($this->malvan, 2, 'Malvan'));
        $stay    = $this->site('Sagar Homestay', 'homestay', 16.0605, 73.47);

        // One sight on a day that needs two. The homestay is the nearest
        // spare place, and must still not become the second sight.
        $result = app(ItineraryAssembler::class)->assemble(
            raw: ['days' => [$this->rawDay(1, [$beaches[0]])]],
            allowedSiteIds: array_merge($beaches, [$stay->id]),
            days: 1,
            stayIds: [$stay->id],
        );

        $this->assertTrue($result['ok'], 'Assembly failed: ' . ($result['reason'] ?? ''));
        $this->assertSame(
            [$beaches[0], $beaches[1], $stay->id],
            collect($result['itinerary']['days'][0]['stops'])->pluck('site.id')->all()
        );
    }

    // ── Bookable stays: the marketplace listings behind a night ──────────────

    /** A live (or other-status) room-night listing at a place, at a price. */
    private function roomListing(Site $site, float $price, string $status = 'approved'): Product
    {
        $category = ProductCategory::firstOrCreate(
            ['code' => 'room_night'],
            ['name' => 'Room Night', 'slug' => 'room-night']
        );

        $product = Product::create([
            'site_id'             => $site->id,
            'product_category_id' => $category->id,
            'name'                => 'Room at ' . $site->getRawOriginal('name'),
            'slug'                => 'room-' . $site->id . '-' . uniqid(),
            'base_price'          => $price,
            'unit'                => 'per_night',
            'status'              => $status,
        ]);

        ProductVariant::create([
            'product_id' => $product->id, 'name' => 'Standard',
            'price' => $price, 'is_default' => true, 'status' => true,
        ]);

        return $product;
    }

    public function test_a_bookable_stay_is_offered_before_one_only_on_the_map(): void
    {
        $nearer = $this->site('Map-only Homestay', 'homestay', 16.061, 73.47);
        $listed = $this->site('Bookable Homestay', 'homestay', 16.09, 73.47);
        $this->roomListing($listed, 2000);

        $fetch = fn (bool $listedFirst) => app(CandidateFetcher::class)->aroundMany(
            collect([$this->malvan]), ['homestay'], 40, [], 3, $listedFirst
        )->pluck('id')->all();

        $this->assertSame([$listed->id, $nearer->id], $fetch(true));
        // Every other search is ordered as it always was.
        $this->assertSame([$nearer->id, $listed->id], $fetch(false));
    }

    public function test_a_quiet_town_does_not_lower_the_count(): void
    {
        $this->beachesNear($this->malvan, 10, 'Malvan');
        // About 60 km inland: out of Malvan's radius, with one place of its own.
        $amboli = $this->site('Amboli', 'city', 15.96, 74.00);
        $this->beachesNear($amboli, 1, 'Amboli');

        $count = fn ($towns) => app(CandidateFetcher::class)
            ->aroundMany(collect($towns), ['beach'], 40, [], 8)->count();

        $this->assertSame(8, $count([$this->malvan]));
        // Was 5: Amboli took half the 8 and could fill only one.
        $this->assertSame(8, $count([$this->malvan, $amboli]));
    }

    public function test_a_stay_with_a_listing_shows_what_a_night_costs(): void
    {
        $this->beachesNear($this->malvan, 8, 'Malvan');
        $stay = $this->site('Sagar Homestay', 'homestay', 16.07, 73.47);
        $this->roomListing($stay, 2400);
        $this->roomListing($stay, 3200);
        // Not yet approved: never quoted, however cheap.
        $this->roomListing($stay, 900, 'pending');

        $response = $this->assertApiSuccess($this->plan([
            'town_site_ids'  => [$this->malvan->id],
            'category_codes' => ['beach'],
            'days'           => 2,
            'stay'           => 'suggest',
        ]));

        $days  = $response->json('data.itinerary.days');
        $night = end($days[0]['stops']);

        $this->assertTrue($night['stay']);
        $this->assertSame($stay->id, $night['site']['id']);
        $this->assertEquals(['price' => 2400, 'unit' => 'per_night'], $night['site']['stay_from']);

        // A beach has nothing to book: no price, rather than a guess.
        $this->assertNull($days[0]['stops'][0]['site']['stay_from']);
    }

    // ── What the model is told, and what the cache keys on ───────────────────

    public function test_the_model_is_told_the_towns_and_where_it_may_put_them_to_sleep(): void
    {
        $prompt = app(ItineraryPrompt::class)->build(
            picked: [],
            suggested: [['site_id' => 1, 'name' => 'Chivla Beach']],
            legs: [],
            days: 2,
            towns: [['name' => 'Malvan', 'lat' => 16.06, 'lng' => 73.47], ['name' => 'Devgad', 'lat' => 16.38, 'lng' => 73.39]],
            stays: [['site_id' => 9, 'name' => 'Sagar Homestay']],
        );

        $this->assertSame(['Malvan', 'Devgad'], array_column($prompt['payload']['towns'], 'name'));
        $this->assertSame([9], array_column($prompt['payload']['stays'], 'site_id'));
        $this->assertContains(9, $prompt['allowed_site_ids']);
        $this->assertStringContainsString('"towns"', $prompt['system']);
        $this->assertStringContainsString('"stays"', $prompt['system']);
    }

    public function test_two_towns_do_not_share_a_cached_plan_with_the_first_alone(): void
    {
        $cache = app(ItineraryCache::class);
        $args  = [['beach'], 2, 16.06, 73.47, 40.0];

        $first = $cache->key(...$args);

        $this->assertNotSame($first, $cache->key(...$args, townIds: [$this->malvan->id, $this->devgad->id]));
        // A one-town trip keeps the key it always had.
        $this->assertSame($first, $cache->key(...$args, townIds: [$this->malvan->id]));
    }
}
