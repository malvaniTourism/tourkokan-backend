<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Route;
use App\Models\Site;
use App\Models\User;
use App\Support\NameSearch;
use Tests\ApiTestCase;

/**
 * Searching places (app and website: v2/sites; admin panel: admin/v2/sites) and
 * bus routes (admin/v2/routes) by name.
 *
 * Each search accepted letters only, so "Sindhudurg Fort" or "Sea Trails" was
 * refused ("The search must only contain letters.", with HTTP 200 — the app
 * showed no results), and matched only the start of the whole name, so "fort"
 * never found "Sindhudurg Fort". See App\Support\NameSearch.
 */
class PlaceSearchTest extends ApiTestCase
{
    private User $tourist;
    private Site $malvan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tourist = User::factory()->create();
        $district      = Category::create(['name' => 'District', 'mr_name' => 'जिल्हा', 'code' => 'district', 'icon' => '', 'status' => true]);
        $village       = Category::create(['name' => 'Village', 'mr_name' => 'गाव', 'code' => 'village', 'icon' => '', 'status' => true]);
        // A district has nothing above it, so searching everything leaves it out
        $sindhudurg    = $this->place('Sindhudurg', 'सिंधुदुर्ग', $district, null);
        $this->malvan  = $this->place('Malvan', 'मालवण', $village, $sindhudurg->id);
        $fort          = Category::create(['name' => 'Fort', 'mr_name' => 'किल्ला', 'code' => 'fort', 'icon' => '', 'status' => true]);

        $this->place('Sindhudurg Fort', 'सिंधुदुर्ग किल्ला', $fort);
        $this->place('Sindhudurg Sea Trails', 'सिंधुदुर्ग सी ट्रेल्स', $fort);
        $this->place('Malvan Jetty', 'मालवण जेट्टी', $fort);
        $this->place('Old Malvan Market', 'जुना मालवण बाजार', $fort);
        $this->place('100% Veg Thali', 'शुद्ध शाकाहारी थाळी', $fort);
        $this->place('Mortar Point', 'मॉर्टर पॉइंट', $fort);
    }

    private function place(string $name, string $mrName, Category $category, ?int $parentId = -1): Site
    {
        // forceFill: mr_name is not mass-assignable
        $site = (new Site)->forceFill([
            'name' => $name, 'mr_name' => $mrName, 'description' => 'A Kokan place used for testing purposes.',
            'status' => true, 'submission_status' => 'approved', 'latitude' => 16.06, 'longitude' => 73.47,
            'parent_id' => $parentId === -1 ? $this->malvan->id : $parentId,
        ]);
        $site->save();
        $site->categories()->attach($category->id);

        return $site;
    }

    /** What the app and the website send. */
    private function search(string $text, ?User $as = null): array
    {
        $response = $this->assertApiSuccess($this->actingAs($as ?? $this->tourist, 'api')->postJson('/api/v2/sites', [
            'search' => $text, 'apitype' => 'list', 'global' => 1, 'page' => 1,
        ]));

        return collect($response->json('data.data'))->pluck('name')->all();
    }

    public function test_a_search_with_spaces_is_answered(): void
    {
        $this->assertSame(['Sindhudurg Fort'], $this->search('Sindhudurg Fort'));
        $this->assertSame(['Sindhudurg Sea Trails'], $this->search('sindhudurg sea'));
        $this->assertNotContains('Sindhudurg', $this->search('sindhudurg'), 'a district is still left out of searching everything');
    }

    public function test_any_word_of_the_name_can_start_the_search(): void
    {
        $this->assertSame(['Sindhudurg Fort'], $this->search('fort'));
        $this->assertSame(['Sindhudurg Sea Trails'], $this->search('Sea Trails'));
        $this->assertSame([], $this->search('ort'), 'the start of a word, not the middle: "ort" is not "Fort" or "Mortar"');
    }

    public function test_names_that_start_with_it_come_first(): void
    {
        $this->assertSame(['Malvan', 'Malvan Jetty', 'Old Malvan Market'], array_slice($this->search('malvan'), 0, 3));
    }

    public function test_a_place_is_found_by_its_marathi_name(): void
    {
        $this->assertSame(['Sindhudurg Fort'], $this->search('किल्ला'));
        $this->assertContains('Old Malvan Market', $this->search('मालवण बाजार'));
    }

    public function test_like_wildcards_are_taken_literally(): void
    {
        $this->assertSame(['100% Veg Thali'], $this->search('100%'));
        $this->assertSame([], $this->search('%'), 'a bare % is not "everything"');
        $this->assertSame([], $this->search('_'));
    }

    public function test_spaces_around_or_doubled_are_ignored_and_a_blank_search_filters_nothing(): void
    {
        $this->assertSame(['Sindhudurg Fort'], $this->search("  Sindhudurg \u{00A0} Fort  "));
        $this->assertCount(7, $this->search('   '));
    }

    public function test_the_admin_panel_searches_places_the_same_way(): void
    {
        $admin    = $this->userWithRole('admin');
        $response = $this->assertApiSuccess($this->actingAs($admin, 'api')->postJson('/admin/v2/sites', [
            'search' => 'sea trails', 'apitype' => 'list',
        ]));

        $this->assertSame(['Sindhudurg Sea Trails'], collect($response->json('data.data'))->pluck('name')->all());
    }

    public function test_the_admin_panel_searches_routes_with_spaces(): void
    {
        $kudal = $this->place('Kudal', 'कुडाळ', Category::where('code', 'village')->first());
        foreach (['Malvan - Kudal', 'Kudal - Vengurla'] as $name) {
            Route::create([
                'name' => $name, 'source_place_id' => $this->malvan->id, 'destination_place_id' => $kudal->id,
                'start_time' => '07:00:00', 'end_time' => '09:00:00', 'status' => true,
            ]);
        }

        $admin = $this->userWithRole('admin');
        $names = fn (string $text) => collect($this->assertApiSuccess($this->actingAs($admin, 'api')->postJson('/admin/v2/routes', [
            'search' => $text, 'apitype' => 'list',
        ]))->json('data.data'))->pluck('name')->sort()->values()->all();

        $this->assertSame(['Malvan - Kudal'], $names('Malvan - Ku'));
        $this->assertSame(['Kudal - Vengurla', 'Malvan - Kudal'], $names('kudal'));
    }

    public function test_the_term_is_cleaned_and_escaped(): void
    {
        $this->assertNull(NameSearch::term(null));
        $this->assertNull(NameSearch::term(" \u{00A0} "));
        $this->assertSame('Sea Trails', NameSearch::term("  Sea   Trails "));
        $this->assertSame('100\\% off\\_now\\\\', NameSearch::term('100% off_now\\'));
    }

    public function test_a_place_is_found_by_its_other_names_too(): void
    {
        // Google's spelling of the beach, kept by sites:google-apply.
        $beach = $this->place('Bhogwe Beach', 'भोगवे किनारा', Category::where('code', 'fort')->first());
        $beach->forceFill(['meta_data' => ['aliases' => ['Bhogave Beach', 'Bhogwe Sea Shore']]])->save();

        $this->assertSame(['Bhogwe Beach'], $this->search('bhogave'), 'the start of another name');
        $this->assertSame(['Bhogwe Beach'], $this->search('Sea Shore'), 'any word of another name');
        $this->assertSame(['Bhogwe Beach'], $this->search('Bhogwe'), 'its own name as before');
        $this->assertSame([], $this->search('ave'), 'not the middle of a word');
    }
}
