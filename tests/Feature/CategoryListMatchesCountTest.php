<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Site;
use App\Models\User;
use Tests\ApiTestCase;

/**
 * The Categories tab, and the town a business is in.
 *
 * A category says "Tour Operator (2)" and opens the list of its places. The count
 * (listcategories) took every approved place in the category; the list (v2/sites with
 * `global`) took every place with a town above it, approved or not. So an approved
 * place without a town — a business registered on the website, which never asked
 * for one, a railway station, a district — was counted and never listed, and a
 * business under review that had a town was listed to everyone. Both now take the
 * approved places.
 *
 * And a business is now registered in a town the owner picks from v2/towns.
 */
class CategoryListMatchesCountTest extends ApiTestCase
{
    private User $tourist;
    private User $vendor;
    private Category $tourOperator;
    private Category $railwayStation;
    private Category $temple;
    private Category $village;
    private Category $city;
    private Site $malvan;
    private Site $tarkarli;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tourist = User::factory()->create();
        $this->vendor  = $this->userWithRole('vendor');

        $tour        = $this->category('Tour & Travel', 'tour_travel');
        $transport   = $this->category('Transportation', 'transportation');
        $destination = $this->category('Destination', 'destination');
        $view        = $this->category('Kokan View', 'kokan_view');

        $this->tourOperator   = $this->category('Tour Operator', 'tour_operator', $tour);
        $this->tourOperator->update(['is_business' => true]); // what a business registers under
        $this->railwayStation = $this->category('Railway Station', 'railway_station', $transport);
        $this->temple         = $this->category('Temple', 'temple', $view);
        $this->village        = $this->category('Village', 'village', $destination);
        $this->city           = $this->category('City', 'city', $destination);

        $this->malvan   = $this->place('Malvan', $this->city, ['mr_name' => 'मालवण']);
        $this->tarkarli = $this->place('Tarkarli', $this->village, ['mr_name' => 'तारकर्ली', 'parent_id' => $this->malvan->id]);
    }

    private function category(string $name, string $code, ?Category $parent = null): Category
    {
        return Category::create([
            'name' => $name, 'mr_name' => $name, 'code' => $code, 'icon' => '',
            'status' => true, 'parent_id' => $parent?->id,
        ]);
    }

    private function place(string $name, Category $category, array $overrides = []): Site
    {
        // forceFill: mr_name is not mass-assignable
        $site = (new Site)->forceFill(array_merge([
            'name' => $name, 'description' => 'A Kokan place used for testing purposes.',
            'status' => true, 'submission_status' => 'approved',
            'latitude' => 16.0612, 'longitude' => 73.4636,
        ], $overrides));
        $site->save();
        $site->categories()->attach($category->id);

        return $site;
    }

    private function business(string $name, array $overrides = []): Site
    {
        return $this->place($name, $this->tourOperator, array_merge([
            'user_id' => User::factory()->create()->id,
        ], $overrides));
    }

    private function list(array $payload)
    {
        return $this->assertApiSuccess($this->actingAs($this->tourist, 'api')->postJson(
            '/api/v2/sites',
            array_merge(['search' => '', 'apitype' => 'list', 'global' => 1, 'page' => 1], $payload)
        ));
    }

    private function listed(array $payload): array
    {
        return collect($this->list($payload)->json('data.data'))->pluck('name')->all();
    }

    private function addSite(array $overrides = [])
    {
        return $this->actingAs($this->vendor, 'api')->postJson('/api/v2/addSite', array_merge([
            'name' => 'Sindhudurg Sea Trails', 'description' => 'Small-group tours of the Malvan coast and its forts.',
            'categories' => [$this->tourOperator->id], 'latitude' => 16.0612, 'longitude' => 73.4636,
        ], $overrides));
    }

    // ── A category's count and its list agree ──────────────────────────────

    public function test_every_category_opens_to_as_many_places_as_its_count_says(): void
    {
        $this->business('Sindhudurg Sea Trails', ['parent_id' => $this->tarkarli->id]);
        $this->business('khczhx');                                                              // registered before towns were asked
        $this->business('Under Review Tours', ['status' => false, 'submission_status' => 'pending', 'parent_id' => $this->tarkarli->id]);
        $this->business('Rejected Tours', ['status' => false, 'submission_status' => 'rejected']);
        $this->place('Kudal Railway Station', $this->railwayStation);                           // public, no town

        $categories = $this->assertApiSuccess(
            $this->actingAs($this->tourist, 'api')->postJson('/api/v2/listcategories', ['parent_list' => '1', 'per_page' => '20'])
        )->json('data.data');

        $checked = 0;
        foreach ($categories as $parent) {
            foreach ($parent['sub_categories'] as $sub) {
                $total = $this->list(['category' => $sub['code']])->json('data.total');
                $this->assertSame($sub['sites_count'], $total, "{$sub['name']} says {$sub['sites_count']} and opens to {$total}");
                $checked++;
            }
        }

        $this->assertSame(4, $checked, 'tour operator, railway station, village, city');
    }

    public function test_a_category_lists_its_approved_places_with_or_without_a_town(): void
    {
        $this->business('Sindhudurg Sea Trails', ['parent_id' => $this->tarkarli->id]);
        $this->business('khczhx');
        $this->business('Under Review Tours', ['status' => false, 'submission_status' => 'pending', 'parent_id' => $this->tarkarli->id]);
        $this->business('Rejected Tours', ['status' => false, 'submission_status' => 'rejected']);
        $this->place('Kudal Railway Station', $this->railwayStation);

        $operators = $this->listed(['category' => 'tour_operator']);
        sort($operators);
        $this->assertSame(['Sindhudurg Sea Trails', 'khczhx'], $operators);

        $this->assertSame(['Kudal Railway Station'], $this->listed(['category' => 'railway_station']));
    }

    public function test_searching_everything_leaves_out_public_places_without_a_town_but_not_businesses(): void
    {
        $this->business('khczhx');
        $this->business('Under Review Tours', ['status' => false, 'submission_status' => 'pending', 'parent_id' => $this->tarkarli->id]);
        $this->place('Kudal Railway Station', $this->railwayStation);
        $this->place('Tarkarli Beach', $this->railwayStation, ['parent_id' => $this->tarkarli->id]);

        $names = $this->listed([]);

        $this->assertContains('khczhx', $names, 'a business without a town is still a place');
        $this->assertContains('Tarkarli Beach', $names);
        $this->assertNotContains('Kudal Railway Station', $names, 'unchanged: no town, not a business');
        $this->assertNotContains('Under Review Tours', $names, 'not approved');
    }

    public function test_a_town_page_lists_the_businesses_in_it(): void
    {
        $this->business('Sindhudurg Sea Trails', ['parent_id' => $this->tarkarli->id]);

        $this->assertContains('Sindhudurg Sea Trails', $this->listed(['parent_id' => $this->tarkarli->id]));
    }

    // ── The towns a business can be in ─────────────────────────────────────

    public function test_the_towns_are_the_live_cities_and_villages_with_the_taluka_each_is_in(): void
    {
        $this->place('Kunkeshwar Temple', $this->temple, ['parent_id' => $this->malvan->id]);
        $this->place('Devbag', $this->village, ['status' => false, 'parent_id' => $this->malvan->id]);
        $this->place('Achara', $this->village, ['mr_name' => 'आचरा', 'parent_id' => $this->malvan->id]);

        $towns = $this->assertApiSuccess($this->actingAs($this->vendor, 'api')->postJson('/api/v2/towns'))->json('data');

        $this->assertSame(['Achara', 'Malvan', 'Tarkarli'], array_column($towns, 'name'), 'live cities and villages, by name');
        $this->assertSame([
            'id' => $this->tarkarli->id, 'name' => 'Tarkarli', 'mr_name' => 'तारकर्ली', 'area' => 'Malvan', 'mr_area' => 'मालवण',
        ], $towns[2]);
    }

    public function test_the_towns_come_in_both_languages_whatever_the_account_speaks(): void
    {
        $this->vendor->update(['language' => 'mr']);

        $towns = $this->assertApiSuccess($this->actingAs($this->vendor->fresh(), 'api')->postJson('/api/v2/towns'))->json('data');

        $tarkarli = collect($towns)->firstWhere('id', $this->tarkarli->id);
        $this->assertSame('Tarkarli', $tarkarli['name'], 'the website picks the language in the browser');
        $this->assertSame('तारकर्ली', $tarkarli['mr_name']);
    }

    // ── A business is registered in the town its owner picks ────────────────

    public function test_a_business_is_registered_in_the_town_picked(): void
    {
        $this->assertApiSuccess($this->addSite(['parent_id' => $this->tarkarli->id]));

        $this->assertSame($this->tarkarli->id, Site::where('name', 'Sindhudurg Sea Trails')->value('parent_id'));
    }

    public function test_a_business_cannot_be_registered_without_a_town(): void
    {
        $response = $this->assertApiFailure($this->addSite());

        $this->assertArrayHasKey('parent_id', $response->json('message'));
        $this->assertDatabaseMissing('sites', ['name' => 'Sindhudurg Sea Trails']);
    }

    public function test_a_town_has_to_be_a_live_city_or_village(): void
    {
        $temple  = $this->place('Kunkeshwar Temple', $this->temple, ['parent_id' => $this->malvan->id]);
        $closed  = $this->place('Devbag', $this->village, ['status' => false, 'parent_id' => $this->malvan->id]);
        $station = $this->place('Kudal Railway Station', $this->railwayStation);

        foreach ([$temple->id, $closed->id, $station->id, 999999, 'Malvan'] as $notATown) {
            $response = $this->assertApiFailure($this->addSite(['parent_id' => $notATown]));
            $this->assertSame(
                ['Choose the town or village your business is in.'],
                $response->json('message.parent_id'),
                "parent_id {$notATown} is not a town"
            );
        }

        $this->assertApiSuccess($this->addSite(['parent_id' => $this->malvan->id]));
    }

    public function test_a_business_can_move_town_but_not_lose_it(): void
    {
        $this->assertApiSuccess($this->addSite(['parent_id' => $this->tarkarli->id]));
        $id = Site::where('name', 'Sindhudurg Sea Trails')->value('id');
        $update = fn (array $data) => $this->actingAs($this->vendor, 'api')->postJson('/api/v2/updateMySubmission', ['id' => $id] + $data);

        $this->assertApiFailure($update(['parent_id' => '']));
        $this->assertSame($this->tarkarli->id, Site::whereKey($id)->value('parent_id'));

        $this->assertApiSuccess($update(['parent_id' => $this->malvan->id]));
        $this->assertSame($this->malvan->id, Site::whereKey($id)->value('parent_id'));

        $this->assertApiSuccess($update(['tag_line' => 'Since 2012']));
        $this->assertSame($this->malvan->id, Site::whereKey($id)->value('parent_id'), 'an edit that leaves the town out keeps it');
    }
}
