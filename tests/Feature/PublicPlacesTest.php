<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Gallery;
use App\Models\Site;
use Tests\ApiTestCase;

/**
 * The places list the website builds its pages from. Anyone can read it, so
 * what matters most is what it leaves out: places that are not live, bus
 * stops, and every private field.
 */
class PublicPlacesTest extends ApiTestCase
{
    private function place(string $name, array $extra = []): Site
    {
        $site = (new Site)->forceFill(array_merge([
            'name' => $name, 'mr_name' => "{$name} मराठी", 'description' => "About {$name}.",
            'status' => true, 'submission_status' => 'approved',
            'latitude' => 16.05, 'longitude' => 73.46,
            'phone' => '9876543210', 'whatsapp' => '9876543210',
        ], $extra));
        $site->save();

        return $site;
    }

    private function photo(Site $site, string $path, bool $approved = true, bool $cover = false, int $order = 0): void
    {
        (new Gallery)->forceFill([
            'title' => $path, 'path' => $path, 'is_url' => false, 'status' => $approved,
            'is_cover' => $cover, 'sort_order' => $order,
            'galleryable_type' => $site->getMorphClass(), 'galleryable_id' => $site->id,
        ])->save();
    }

    public function test_anyone_can_read_live_places_without_signing_in(): void
    {
        $town = $this->town('Malvan');
        $fort = $this->place('Sindhudurg Fort', ['parent_id' => $town->id, 'tag_line' => 'Sea fort']);
        $fort->categories()->attach(Category::create(['name' => 'Fort', 'mr_name' => 'किल्ला', 'code' => 'fort', 'icon' => '', 'status' => true])->id);

        $response = $this->assertApiSuccess($this->getJson('/api/v2/publicPlaces'));

        $row = collect($response->json('data.data'))->firstWhere('id', $fort->id);
        $this->assertSame('Sindhudurg Fort', $row['name']);
        $this->assertSame('Sindhudurg Fort मराठी', $row['mr_name']);
        $this->assertSame('Sea fort', $row['tag_line']);
        $this->assertSame(['id' => $town->id, 'name' => 'Malvan', 'mr_name' => 'Malvan'], $row['parent']);
        $this->assertSame('fort', $row['categories'][0]['code']);
        $this->assertSame(16.05, $row['latitude']);
    }

    public function test_places_that_are_not_live_and_bus_stops_are_left_out(): void
    {
        $live = $this->place('Tarkarli Beach');
        $pending = $this->place('Pending Place', ['submission_status' => 'pending']);
        $hidden = $this->place('Unpublished Place', ['status' => false]);
        $stop = $this->place('Kudal Bus Stop', ['bus_stop_type' => 'stop']);

        $ids = collect($this->getJson('/api/v2/publicPlaces')->json('data.data'))->pluck('id');

        $this->assertContains($live->id, $ids);
        $this->assertNotContains($pending->id, $ids);
        $this->assertNotContains($hidden->id, $ids);
        $this->assertNotContains($stop->id, $ids);
    }

    public function test_a_town_that_is_also_a_bus_depot_is_listed(): void
    {
        $city = Category::create(['name' => 'City', 'mr_name' => 'शहर', 'code' => 'city', 'icon' => '', 'status' => true]);
        $town = $this->place('Devgad', ['bus_stop_type' => 'Depo']);
        $town->categories()->attach($city->id);
        $stop = $this->place('Devgad Bus Stand', ['bus_stop_type' => 'Stop']);

        $ids = collect($this->getJson('/api/v2/publicPlaces')->json('data.data'))->pluck('id');

        $this->assertContains($town->id, $ids);
        $this->assertNotContains($stop->id, $ids);
    }

    public function test_nothing_private_is_sent(): void
    {
        $this->place('Devgad Beach', ['user_id' => null, 'reg_number' => 'SECRET-123', 'reg_doc' => 'doc.pdf']);

        $row = $this->getJson('/api/v2/publicPlaces')->json('data.data.0');

        $this->assertEqualsCanonicalizing([
            'id', 'name', 'mr_name', 'tag_line', 'mr_tag_line', 'description', 'mr_description',
            'latitude', 'longitude', 'image', 'photos', 'categories', 'parent',
            'rating', 'rating_count', 'updated_at',
        ], array_keys($row));
        $this->assertStringNotContainsString('9876543210', json_encode($row));
        $this->assertStringNotContainsString('SECRET-123', json_encode($row));
    }

    public function test_only_reviewed_photos_are_sent_cover_first(): void
    {
        $site = $this->place('Amboli Waterfall');
        $this->photo($site, 'second.jpg', order: 2);
        $this->photo($site, 'unreviewed.jpg', approved: false);
        $this->photo($site, 'first.jpg', order: 1);
        $this->photo($site, 'cover.jpg', cover: true, order: 9);

        $paths = collect($this->getJson('/api/v2/publicPlaces')->json('data.data.0.photos'))->pluck('path')->all();

        $this->assertSame(['cover.jpg', 'first.jpg', 'second.jpg'], $paths);
    }

    public function test_a_parent_that_is_not_live_is_not_named(): void
    {
        $hiddenTown = $this->place('Hidden Town', ['submission_status' => 'pending']);
        $site = $this->place('Rock Garden', ['parent_id' => $hiddenTown->id]);

        $row = collect($this->getJson('/api/v2/publicPlaces')->json('data.data'))->firstWhere('id', $site->id);

        $this->assertNull($row['parent']);
    }

    public function test_pages_are_capped_at_five_hundred(): void
    {
        $this->place('Kunkeshwar Temple');

        $this->assertApiSuccess($this->getJson('/api/v2/publicPlaces?per_page=500'));
        $this->assertApiFailure($this->getJson('/api/v2/publicPlaces?per_page=501'));
    }
}
