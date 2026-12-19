<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Route;
use App\Models\RouteStops;
use App\Models\Site;
use App\Models\User;
use App\Services\Credits\CreditLedger;
use App\Services\Trip\CandidateFetcher;
use App\Services\Trip\ItineraryAssembler;
use App\Services\Trip\TownOrder;
use Tests\ApiTestCase;

/**
 * The trip starts where the traveller arrives, and moves on from there.
 *
 * A trip arriving at Kankavli used to open in Devgad: the order was left to
 * the model, told only "nearest the arrival first" about a station with no
 * position to measure from.
 */
class TripTownOrderTest extends ApiTestCase
{
    private User $traveller;
    private Site $kankavli;
    private Site $devgad;
    private Site $malvan;
    private Site $station;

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
        $transport = Category::create([
            'name' => 'Transportation', 'code' => 'transportation', 'icon' => '', 'status' => true,
        ]);
        Category::create([
            'name' => 'Railway Station', 'code' => 'railway_station', 'icon' => '',
            'status' => true, 'parent_id' => $transport->id,
        ]);

        // Roughly where the real three are.
        $this->kankavli = $this->site('Kankavli', 'city', 16.27, 73.71);
        $this->devgad   = $this->site('Devgad', 'city', 16.38, 73.39);
        $this->malvan   = $this->site('Malvan', 'city', 16.06, 73.47);

        // Like the real one: no position of its own, only its name and buses.
        $this->station = $this->site('Kankavli Railway Station', 'railway_station', null, null);
        $this->station->forceFill(['bus_stop_type' => 'Stop'])->save();
        $this->bus($this->station, $this->kankavli);
    }

    private function site(string $name, string $code, ?float $lat, ?float $lng): Site
    {
        $site = Site::create([
            'name'              => $name,
            'description'       => 'A Konkan place used for testing the town order.',
            'user_id'           => $this->traveller->id,
            'status'            => true,
            'submission_status' => 'approved',
            'latitude'          => $lat,
            'longitude'         => $lng,
        ]);

        $site->categories()->attach(Category::where('code', $code)->value('id'));

        return $site;
    }

    private function bus(Site ...$stops): Route
    {
        $route = Route::create(['route_no' => '1' . count($stops), 'name' => 'A bus', 'status' => false]);

        foreach ($stops as $i => $stop) {
            RouteStops::create([
                'route_id' => $route->id, 'site_id' => $stop->id, 'serial_no' => $i + 1,
                'dept_time' => sprintf('%02d:00', 10 + $i), 'arr_time' => sprintf('%02d:00', 10 + $i),
            ]);
        }

        return $route;
    }

    /** @return array<int,int> */
    private function beachesNear(Site $town, int $count): array
    {
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $ids[] = $this->site(
                "{$town->name} Beach {$i}", 'beach',
                (float) $town->latitude + ($i * 0.002), (float) $town->longitude,
            )->id;
        }

        return $ids;
    }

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

    // ── Where the trip starts from ───────────────────────────────────────────

    public function test_a_station_is_placed_at_the_town_it_is_named_after(): void
    {
        $this->assertSame([16.27, 73.71], app(TownOrder::class)->positionOf($this->station));
    }

    public function test_a_station_named_after_nowhere_is_placed_by_its_buses(): void
    {
        $halt = $this->site('Railway Station', 'railway_station', null, null);
        $this->bus($halt, $this->malvan, $this->devgad);

        // Malvan is the placed stop next to it on its bus.
        $this->assertSame([16.06, 73.47], app(TownOrder::class)->positionOf($halt));
    }

    public function test_a_place_with_its_own_pin_keeps_it(): void
    {
        $this->station->forceFill(['latitude' => 16.25, 'longitude' => 73.69])->save();

        $this->assertSame([16.25, 73.69], app(TownOrder::class)->positionOf($this->station->fresh()));
    }

    public function test_towns_follow_the_shortest_way_round_from_the_start(): void
    {
        $ordered = app(TownOrder::class)->order(
            [16.27, 73.71],
            collect([$this->malvan, $this->devgad, $this->kankavli]),
        );

        // Malvan is a kilometre nearer Kankavli than Devgad is.
        $this->assertSame(['Kankavli', 'Malvan', 'Devgad'], $ordered->pluck('name')->all());
    }

    public function test_the_order_does_not_zigzag_back_up_the_coast(): void
    {
        $vengurla = $this->site('Vengurla', 'city', 15.86, 73.63);

        // Nearest-first from Kankavli went Malvan, Vengurla, then all the way
        // back north to Devgad.
        $ordered = app(TownOrder::class)->order(
            [16.27, 73.71],
            collect([$vengurla, $this->malvan, $this->devgad]),
        );

        $this->assertSame(['Devgad', 'Malvan', 'Vengurla'], $ordered->pluck('name')->all());
    }

    // ── The days follow the order ────────────────────────────────────────────

    public function test_the_days_are_put_back_into_town_order_with_their_nights(): void
    {
        $devgad   = $this->beachesNear($this->devgad, 2);
        $kankavli = $this->beachesNear($this->kankavli, 2);

        $result = app(ItineraryAssembler::class)->assemble(
            raw: ['days' => [$this->rawDay(1, $devgad), $this->rawDay(2, $kankavli)]],
            allowedSiteIds: array_merge($devgad, $kankavli),
            days: 2,
            towns: collect([$this->kankavli, $this->devgad]),
            townsInOrder: true,
        );

        $this->assertTrue($result['ok'], 'Assembly failed: ' . ($result['reason'] ?? ''));
        $days = $result['itinerary']['days'];
        $this->assertSame($kankavli, collect($days[0]['stops'])->pluck('site.id')->all());
        $this->assertSame($devgad, collect($days[1]['stops'])->pluck('site.id')->all());
    }

    public function test_a_day_across_two_towns_starts_in_the_earlier_one(): void
    {
        $devgad   = $this->beachesNear($this->devgad, 2);
        $kankavli = $this->beachesNear($this->kankavli, 2);

        $result = app(ItineraryAssembler::class)->assemble(
            raw: ['days' => [$this->rawDay(1, [$devgad[0], $kankavli[0], $devgad[1], $kankavli[1]])]],
            allowedSiteIds: array_merge($devgad, $kankavli),
            days: 1,
            towns: collect([$this->kankavli, $this->devgad]),
            townsInOrder: true,
        );

        $stops = $result['itinerary']['days'][0]['stops'];
        $this->assertSame(
            [$kankavli[0], $kankavli[1], $devgad[0], $devgad[1]],
            collect($stops)->pluck('site.id')->all()
        );
        // The clock still runs forwards.
        $this->assertSame(['09:00', '11:00', '13:00', '15:00'], collect($stops)->pluck('arrive')->all());
    }

    public function test_without_a_set_order_the_models_days_stand(): void
    {
        $devgad   = $this->beachesNear($this->devgad, 2);
        $kankavli = $this->beachesNear($this->kankavli, 2);

        $result = app(ItineraryAssembler::class)->assemble(
            raw: ['days' => [$this->rawDay(1, $devgad), $this->rawDay(2, $kankavli)]],
            allowedSiteIds: array_merge($devgad, $kankavli),
            days: 2,
            towns: collect([$this->kankavli, $this->devgad]),
        );

        $this->assertSame($devgad, collect($result['itinerary']['days'][0]['stops'])->pluck('site.id')->all());
    }

    public function test_a_trip_arriving_at_kankavli_starts_in_kankavli(): void
    {
        // Devgad is listed first, so its places are offered first and the
        // stand-in model opens day 1 with them, as the real one did.
        $this->beachesNear($this->devgad, 4);
        $kankavli = $this->beachesNear($this->kankavli, 4);

        $response = $this->assertApiSuccess($this->actingAs($this->traveller, 'api')->postJson('/api/v2/trip/plan', [
            'town_site_ids'  => [$this->devgad->id, $this->kankavli->id],
            'category_codes' => ['beach'],
            'days'           => 2,
            'arrival'        => ['mode' => 'train', 'site_id' => $this->station->id, 'at' => '08:00'],
        ]));

        $firstDay = collect($response->json('data.itinerary.days.0.stops'))->pluck('site.id')->all();

        // The stand-in mixes both towns into every day; however it is laid
        // out, the trip opens where the train gets in.
        $this->assertContains($firstDay[0], $kankavli, 'Day 1 should open in Kankavli, not Devgad');
    }

    // ── Places on the way ────────────────────────────────────────────────────

    public function test_a_place_on_the_road_between_two_towns_is_offered(): void
    {
        // Halfway between Kankavli and Malvan, about 2 km off the line: more
        // than 15 km from either town.
        $onTheWay = $this->site('Halfway Beach', 'beach', 16.17, 73.60);
        // Same distance from the towns, well away from the road between them.
        $offTheWay = $this->site('Far Beach', 'beach', 16.30, 73.45);

        $found = app(CandidateFetcher::class)
            ->alongTheWay(collect([$this->kankavli, $this->malvan]), ['beach'], 12)
            ->pluck('id')
            ->all();

        $this->assertContains($onTheWay->id, $found);
        $this->assertNotContains($offTheWay->id, $found);
    }
}
