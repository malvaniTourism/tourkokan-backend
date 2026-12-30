<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Site;
use App\Models\User;
use Tests\ApiTestCase;

/**
 * A business is registered under a category the "Register a business" picker offers
 * (businessCategories), not any category at all: not a village, a bus stop or a
 * hospital. The app's form used to list every category, so the server now checks.
 */
class BusinessRegistrationCategoryTest extends ApiTestCase
{
    private User $vendor;
    private Site $malvan;
    private Category $restaurant;
    private Category $busStop;
    private Category $retired;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vendor = $this->userWithRole('vendor');
        $this->malvan = $this->town('Malvan');

        $food = Category::create(['name' => 'Food', 'mr_name' => 'खाद्य', 'code' => 'food', 'icon' => '', 'status' => true, 'is_business' => true]);
        $transport = Category::create(['name' => 'Transportation', 'mr_name' => 'वाहतूक', 'code' => 'transportation', 'icon' => '', 'status' => true]);

        $this->restaurant = Category::create(['name' => 'Restaurant', 'mr_name' => 'उपहारगृह', 'code' => 'restaurant', 'icon' => '', 'status' => true, 'is_business' => true, 'parent_id' => $food->id]);
        $this->busStop    = Category::create(['name' => 'Bus Stop', 'mr_name' => 'बस थांबा', 'code' => 'msrtc', 'icon' => '', 'status' => true, 'parent_id' => $transport->id]);
        $this->retired    = Category::create(['name' => 'Old Dhaba', 'mr_name' => 'ढाबा', 'code' => 'old_dhaba', 'icon' => '', 'status' => false, 'is_business' => true, 'parent_id' => $food->id]);
    }

    private function form(array $categories): array
    {
        return [
            'name'        => 'Sagar Kinara',
            'description' => 'Malvani thali and fresh catch, a minute from the jetty.',
            'categories'  => $categories,
            'parent_id'   => $this->malvan->id,
            'latitude'    => 16.0612,
            'longitude'   => 73.4636,
        ];
    }

    public function test_the_picker_offers_exactly_what_registration_accepts(): void
    {
        $picker = $this->assertApiSuccess($this->actingAs($this->vendor, 'api')->postJson('/api/v2/businessCategories'));
        $offered = collect($picker->json('data'))->flatMap(fn ($p) => collect($p['sub_categories'] ?? [])->pluck('id'))->all();

        $this->assertSame([$this->restaurant->id], $offered);
        $this->assertApiSuccess($this->actingAs($this->vendor, 'api')->postJson('/api/v2/addSite', $this->form([$this->restaurant->id])));
    }

    public function test_a_business_cannot_be_registered_as_a_bus_stop_or_under_a_retired_category(): void
    {
        foreach ([$this->busStop, $this->retired] as $category) {
            $refused = $this->assertApiFailure(
                $this->actingAs($this->vendor, 'api')->postJson('/api/v2/addSite', $this->form([$this->restaurant->id, $category->id])),
                422
            );
            $this->assertStringContainsString('business category', json_encode($refused->json('message')));
        }

        $this->assertSame(0, Site::where('user_id', $this->vendor->id)->count());
    }

    public function test_an_older_listing_keeps_the_category_it_already_has_when_edited(): void
    {
        $site = Site::create([
            'name' => 'Old Listing', 'description' => 'Registered before the picker was checked.',
            'user_id' => $this->vendor->id, 'parent_id' => $this->malvan->id, 'status' => false,
            'submission_status' => 'pending', 'latitude' => 16.06, 'longitude' => 73.46,
        ]);
        $site->categories()->attach($this->busStop->id);

        $update = fn (array $categories) => $this->actingAs($this->vendor, 'api')->postJson('/api/v2/updateMySubmission', [
            'id' => $site->id, 'categories' => $categories, 'description' => 'Now with the same category it had before.',
        ]);

        $this->assertApiSuccess($update([$this->busStop->id, $this->restaurant->id]));
        $this->assertApiFailure($update([$this->retired->id]), 422);
    }
}
