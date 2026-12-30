<?php

namespace Tests\Feature;

use App\Models\ProductCategory;
use Database\Seeders\ProductCategorySeeder;
use Tests\ApiTestCase;

/**
 * A tour's choices ("Saturday", "Transport", "Easy") carry their Marathi names in the
 * schema (`mr_options`), so a Marathi reader sees them in Marathi while the stored
 * values stay English.
 */
class TourOptionMarathiNamesTest extends ApiTestCase
{
    private function migration(): object
    {
        return require database_path('migrations/2026_12_24_000001_give_tour_options_marathi_names.php');
    }

    public function test_an_existing_tour_schema_gets_marathi_names_for_the_choices_it_offers(): void
    {
        $tour = ProductCategory::create([
            'name' => 'Tour Package', 'code' => 'tour_package', 'slug' => 'tour-package', 'booking_type' => 'date_range',
            'attribute_schema' => [
                'days'       => ['type' => 'int', 'label' => 'Days'],
                // an admin trimmed the list and added a choice of their own
                'difficulty' => ['type' => 'enum', 'label' => 'Difficulty', 'options' => ['Easy', 'Extreme']],
            ],
        ]);

        $this->migration()->up();
        $schema = $tour->fresh()->attribute_schema;

        $this->assertSame(['Easy' => 'सोपी'], $schema['difficulty']['mr_options'], 'only the choices it offers');
        $this->assertSame(['Easy', 'Extreme'], $schema['difficulty']['options'], 'the stored values are untouched');
        $this->assertArrayNotHasKey('mr_options', $schema['days']);
        $this->assertArrayNotHasKey('departs', $schema, 'no field is added');

        $this->migration()->down();
        $this->assertArrayNotHasKey('mr_options', $tour->fresh()->attribute_schema['difficulty']);
    }

    public function test_a_new_database_gets_them_from_the_seeder_and_they_pass_the_schema_check(): void
    {
        $this->seed(ProductCategorySeeder::class);
        $schema = ProductCategory::where('code', 'tour_package')->value('attribute_schema');

        $this->assertSame('शनिवार', $schema['departs']['mr_options']['Saturday']);
        $this->assertSame('वाहतूक', $schema['includes']['mr_options']['Transport']);
        $this->assertSame('मराठी', $schema['languages']['mr_options']['Marathi']);
        $this->assertSame('आव्हानात्मक', $schema['difficulty']['mr_options']['Challenging']);

        foreach (['departs', 'includes', 'languages', 'difficulty'] as $key) {
            $this->assertEqualsCanonicalizing($schema[$key]['options'], array_keys($schema[$key]['mr_options']), "every {$key} choice has a Marathi name");
        }
        $this->assertSame([], app(\App\Services\ProductAttributeValidator::class)->validateSchema($schema));
    }

    public function test_the_vendor_form_receives_them(): void
    {
        $this->seed(ProductCategorySeeder::class);
        $vendor = $this->userWithRole('vendor');
        $tour = ProductCategory::where('code', 'tour_package')->first();

        $response = $this->assertApiSuccess($this->actingAs($vendor, 'api')->postJson('/api/v2/categoryAttributeSchema', ['product_category_id' => $tour->id]));

        $this->assertSame('सोपी', data_get($response->json('data'), 'attribute_schema.difficulty.mr_options.Easy')
            ?? data_get($response->json('data'), 'schema.difficulty.mr_options.Easy'));
    }
}
