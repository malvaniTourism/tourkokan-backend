<?php

namespace Tests\Feature;

use App\Models\SavedTrip;
use App\Models\Site;
use App\Models\User;
use Tests\ApiTestCase;

/**
 * The saved-trips list: each row carries the towns the traveller chose and a
 * preview of the first places, so the card can show a picture of the trip
 * rather than a line of text.
 */
class TripListTest extends ApiTestCase
{
    private User $traveller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->traveller = $this->userWithRole('user');
        $this->traveller->forceFill(['email_verified_at' => now()])->save();
        $this->traveller = $this->traveller->fresh();
    }

    private function site(string $name, ?string $mrName = null): Site
    {
        $site = Site::create([
            'name'              => $name,
            'description'       => 'A Konkan place used for testing the trips list.',
            'user_id'           => $this->traveller->id,
            'status'            => true,
            'submission_status' => 'approved',
            'latitude'          => 16.06,
            'longitude'         => 73.47,
        ]);

        if ($mrName !== null) {
            $site->forceFill(['mr_name' => $mrName])->save();
        }

        return $site;
    }

    private function stop(Site|array $site, bool $stay = false, array $categories = []): array
    {
        $row = $site instanceof Site
            ? ['id' => $site->id, 'name' => $site->getRawOriginal('name'), 'categories' => $categories]
            : $site;

        return ['arrive' => '09:00', 'depart' => '10:00', 'note' => '', 'stay' => $stay, 'site' => $row];
    }

    private function trips(): array
    {
        return $this->assertApiSuccess($this->actingAs($this->traveller, 'api')
            ->postJson('/api/v2/trip/myTrips'))->json('data.trips');
    }

    public function test_a_row_carries_its_towns_and_a_preview_of_the_first_places(): void
    {
        $malvan = $this->site('Malvan', 'मालवण');
        $devgad = $this->site('Devgad');
        $beach  = $this->site('Chivla Beach');
        $fort   = $this->site('Sindhudurg Fort');
        $temple = $this->site('Rameshwar Temple');
        $fourth = $this->site('Tarkarli Beach');
        $stay   = $this->site('Sagar Homestay');

        $beach->gallery()->create(['title' => 'Photo', 'path' => 'sites/chivla.jpg']);

        SavedTrip::create([
            'user_id'   => $this->traveller->id,
            'status'    => 'generated',
            'days'      => 2,
            'filters'   => ['town_site_ids' => [$malvan->id, $devgad->id]],
            'itinerary' => [
                'trip' => ['title' => 'Coast', 'summary' => '', 'days' => 2],
                'days' => [
                    ['day' => 1, 'theme' => '', 'legs' => [], 'stops' => [
                        $this->stop($beach, false, [['code' => 'beach', 'name' => 'Beach']]),
                        $this->stop($fort),
                        $this->stop($stay, true),
                    ]],
                    ['day' => 2, 'theme' => '', 'legs' => [], 'stops' => [
                        // Visited again: still one tile.
                        $this->stop($beach),
                        $this->stop($temple),
                        $this->stop($fourth),
                    ]],
                ],
            ],
        ]);

        [$row] = $this->trips();

        $this->assertSame(
            [['name' => 'Malvan', 'mr_name' => 'मालवण'], ['name' => 'Devgad', 'mr_name' => null]],
            $row['towns']
        );

        // The first three different places, the night's stay left out.
        $this->assertSame(
            ['Chivla Beach', 'Sindhudurg Fort', 'Rameshwar Temple'],
            array_column($row['preview'], 'name')
        );
        $this->assertSame([['path' => 'sites/chivla.jpg']], $row['preview'][0]['gallery']);
        $this->assertSame([['code' => 'beach']], $row['preview'][0]['categories']);

        // The summary the list already sent is unchanged.
        $this->assertSame(6, $row['stop_count']);
    }

    public function test_a_pasted_pin_is_previewed_without_a_lookup(): void
    {
        SavedTrip::create([
            'user_id'   => $this->traveller->id,
            'status'    => 'generated',
            'days'      => 1,
            'itinerary' => [
                'trip' => ['title' => 'Mine', 'summary' => '', 'days' => 1],
                'days' => [['day' => 1, 'theme' => '', 'legs' => [], 'stops' => [
                    $this->stop(['id' => -1, 'name' => 'My pin', 'custom' => true]),
                ]]],
            ],
        ]);

        [$row] = $this->trips();

        $this->assertSame([], $row['towns']);
        $this->assertSame('My pin', $row['preview'][0]['name']);
        $this->assertTrue($row['preview'][0]['custom']);
        $this->assertSame([], $row['preview'][0]['gallery']);
    }
}
