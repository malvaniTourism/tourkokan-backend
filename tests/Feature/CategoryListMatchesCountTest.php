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
 */
class CategoryListMatchesCountTest extends ApiTestCase
{
    private User $tourist;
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

        $tour        = $this->category('Tour & Travel', 'tour_travel');
        $transport   = $this->category('Transportation', 'transportation');
        $destination = $this->category('Destination', 'destination');
        $view        = $this->category('Kokan View', 'kokan_view');

        $this->tourOperator   = $this->category('Tour Operator', 'tour_operator', $tour);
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
}
