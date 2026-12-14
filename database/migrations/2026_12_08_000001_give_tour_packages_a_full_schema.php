<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A tour package used to carry days, nights, group size, five fixed "includes" and one
 * free-text itinerary — not enough for a traveller to choose a tour, or for an operator
 * to describe one. This gives it the details a tour listing actually needs, all inside the
 * existing `attributes` JSON: no new table, nothing for other categories.
 *
 * The itinerary becomes a `list` (one entry per day). Tours saved before this held it as
 * one block of text, so that text is split into lines here; nothing is dropped.
 *
 * Nothing here varies by date, so the R5 reserved keys still hold: departures are the
 * weekdays a tour runs, and the season is the product's own available_from/available_to.
 */
return new class extends Migration
{
    public const SCHEMA = [
        'days'                => ['order' => 1, 'type' => 'int', 'label' => 'Days', 'mr_label' => 'दिवस', 'required' => true, 'min' => 1, 'max' => 30],
        'nights'              => ['order' => 2, 'type' => 'int', 'label' => 'Nights', 'mr_label' => 'रात्री', 'min' => 0, 'max' => 30],
        'start_point'         => ['order' => 3, 'type' => 'string', 'label' => 'Starts from', 'mr_label' => 'सुरुवातीचे ठिकाण', 'max' => 150],
        'pickup_points'       => ['order' => 4, 'type' => 'list', 'label' => 'Pickup points', 'mr_label' => 'पिकअप ठिकाणे', 'max_items' => 10, 'max' => 150],
        'departs'             => ['order' => 5, 'type' => 'multi', 'label' => 'Departs on', 'mr_label' => 'सहल सुटण्याचे दिवस', 'options' => ['Daily', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday', 'On request']],
        'min_group_size'      => ['order' => 6, 'type' => 'int', 'label' => 'Min group size', 'mr_label' => 'किमान गट', 'min' => 1, 'max' => 100],
        'group_size'          => ['order' => 7, 'type' => 'int', 'label' => 'Max group size', 'mr_label' => 'जास्तीत जास्त गट', 'min' => 1, 'max' => 200],
        'includes'            => ['order' => 8, 'type' => 'multi', 'label' => 'Includes', 'mr_label' => 'समाविष्ट', 'options' => ['Transport', 'Stay', 'Meals', 'Guide', 'Tickets', 'Boating', 'Snorkelling', 'Water sports', 'Pickup & drop']],
        'itinerary'           => ['order' => 9, 'type' => 'list', 'label' => 'Day-by-day itinerary', 'mr_label' => 'दिवसनिहाय कार्यक्रम', 'max_items' => 30, 'max' => 1000],
        'inclusions'          => ['order' => 10, 'type' => 'list', 'label' => "What's included", 'mr_label' => 'काय समाविष्ट आहे', 'max_items' => 20, 'max' => 200],
        'exclusions'          => ['order' => 11, 'type' => 'list', 'label' => 'Not included', 'mr_label' => 'काय समाविष्ट नाही', 'max_items' => 20, 'max' => 200],
        'languages'           => ['order' => 12, 'type' => 'multi', 'label' => 'Guide languages', 'mr_label' => 'मार्गदर्शकाच्या भाषा', 'options' => ['Marathi', 'Hindi', 'English', 'Konkani']],
        'difficulty'          => ['order' => 13, 'type' => 'enum', 'label' => 'Difficulty', 'mr_label' => 'कठीणता', 'options' => ['Easy', 'Moderate', 'Challenging']],
        'things_to_carry'     => ['order' => 14, 'type' => 'list', 'label' => 'Things to carry', 'mr_label' => 'सोबत काय घ्यावे', 'max_items' => 20, 'max' => 150],
        'cancellation_policy' => ['order' => 15, 'type' => 'text', 'label' => 'Cancellation policy', 'mr_label' => 'रद्द करण्याचे धोरण', 'max' => 2000],
    ];

    private const OLD_SCHEMA = [
        'days'       => ['type' => 'int',   'label' => 'Days', 'required' => true, 'min' => 1, 'max' => 30],
        'nights'     => ['type' => 'int',   'label' => 'Nights', 'min' => 0, 'max' => 30],
        'group_size' => ['type' => 'int',   'label' => 'Max group size', 'min' => 1],
        'includes'   => ['type' => 'multi', 'label' => 'Includes', 'options' => ['Transport', 'Stay', 'Meals', 'Guide', 'Tickets']],
        'itinerary'  => ['type' => 'text',  'label' => 'Itinerary', 'max' => 5000],
    ];

    public function up(): void
    {
        $category = DB::table('product_categories')->where('code', 'tour_package')->first();

        if (!$category) {
            return; // a fresh database gets the full schema from ProductCategorySeeder
        }

        DB::table('product_categories')->where('id', $category->id)->update([
            'attribute_schema' => json_encode(self::SCHEMA, JSON_UNESCAPED_UNICODE),
            'updated_at'       => now(),
        ]);

        DB::table('products')->where('product_category_id', $category->id)->orderBy('id')
            ->each(function ($product) {
                $attributes = json_decode($product->attributes ?? '[]', true) ?: [];

                if (!isset($attributes['itinerary']) || !is_string($attributes['itinerary'])) {
                    return;
                }

                $attributes['itinerary'] = array_values(array_filter(
                    array_map('trim', preg_split('/\r\n|\r|\n/', $attributes['itinerary'])),
                    'strlen'
                ));

                DB::table('products')->where('id', $product->id)
                    ->update(['attributes' => json_encode($attributes, JSON_UNESCAPED_UNICODE)]);
            });
    }

    public function down(): void
    {
        $category = DB::table('product_categories')->where('code', 'tour_package')->first();

        if (!$category) {
            return;
        }

        DB::table('product_categories')->where('id', $category->id)->update([
            'attribute_schema' => json_encode(self::OLD_SCHEMA),
            'updated_at'       => now(),
        ]);

        // keys the old schema does not know would make the next edit fail as "unknown",
        // so fold the itinerary back into text and drop the rest
        DB::table('products')->where('product_category_id', $category->id)->orderBy('id')
            ->each(function ($product) {
                $attributes = json_decode($product->attributes ?? '[]', true) ?: [];

                if (is_array($attributes['itinerary'] ?? null)) {
                    $attributes['itinerary'] = implode("\n", $attributes['itinerary']);
                }

                $attributes = array_intersect_key($attributes, self::OLD_SCHEMA);

                if (isset($attributes['includes'])) {
                    $attributes['includes'] = array_values(array_intersect(
                        (array) $attributes['includes'],
                        self::OLD_SCHEMA['includes']['options']
                    ));
                }

                DB::table('products')->where('id', $product->id)
                    ->update(['attributes' => json_encode($attributes, JSON_UNESCAPED_UNICODE)]);
            });
    }
};
