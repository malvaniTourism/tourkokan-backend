<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A tour's options ("Saturday", "Transport", "Easy") were shown in English to a traveller
 * reading the app in Marathi. Each choice now carries its Marathi name in the schema,
 * beside the existing `mr_label`: `mr_options` maps the stored value to what a Marathi
 * reader sees.
 *
 * The stored values stay English, so every saved tour, every filter and every check
 * against `options` keeps working. Only the categories' schemas change, no product row.
 */
return new class extends Migration
{
    /** category code => attribute => [stored value => Marathi] */
    public const MR_OPTIONS = [
        'tour_package' => [
            'departs' => [
                'Daily' => 'दररोज', 'Monday' => 'सोमवार', 'Tuesday' => 'मंगळवार',
                'Wednesday' => 'बुधवार', 'Thursday' => 'गुरुवार', 'Friday' => 'शुक्रवार',
                'Saturday' => 'शनिवार', 'Sunday' => 'रविवार', 'On request' => 'मागणीनुसार',
            ],
            'includes' => [
                'Transport' => 'वाहतूक', 'Stay' => 'निवास', 'Meals' => 'जेवण',
                'Guide' => 'मार्गदर्शक', 'Tickets' => 'तिकिटे', 'Boating' => 'नौकाविहार',
                'Snorkelling' => 'स्नॉर्केलिंग', 'Water sports' => 'जलक्रीडा',
                'Pickup & drop' => 'पिकअप व ड्रॉप',
            ],
            'languages' => [
                'Marathi' => 'मराठी', 'Hindi' => 'हिंदी', 'English' => 'इंग्रजी', 'Konkani' => 'कोंकणी',
            ],
            'difficulty' => [
                'Easy' => 'सोपी', 'Moderate' => 'मध्यम', 'Challenging' => 'आव्हानात्मक',
            ],
        ],
        'guide_service' => [
            'languages' => [
                'Marathi' => 'मराठी', 'Hindi' => 'हिंदी', 'English' => 'इंग्रजी', 'Konkani' => 'कोंकणी',
            ],
        ],
    ];

    public function up(): void
    {
        $this->each(function (array $spec, array $names) {
            // only the choices the schema really offers: an admin may have edited them
            $names = array_intersect_key($names, array_flip((array) ($spec['options'] ?? [])));
            if ($names) {
                $spec['mr_options'] = array_merge($spec['mr_options'] ?? [], $names);
            }
            return $spec;
        });
    }

    public function down(): void
    {
        $this->each(function (array $spec) {
            unset($spec['mr_options']);
            return $spec;
        });
    }

    private function each(callable $change): void
    {
        foreach (self::MR_OPTIONS as $code => $fields) {
            $category = DB::table('product_categories')->where('code', $code)->first();
            if (!$category) {
                continue; // a fresh database gets them from ProductCategorySeeder
            }

            $schema = json_decode($category->attribute_schema ?? '[]', true) ?: [];
            foreach ($fields as $key => $names) {
                if (isset($schema[$key]) && is_array($schema[$key])) {
                    $schema[$key] = $change($schema[$key], $names);
                }
            }

            DB::table('product_categories')->where('id', $category->id)->update([
                'attribute_schema' => json_encode($schema, JSON_UNESCAPED_UNICODE),
                'updated_at'       => now(),
            ]);
        }
    }
};
