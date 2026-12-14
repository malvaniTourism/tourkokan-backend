<?php

namespace Database\Seeders\Demo;

/**
 * A believable tour operator and its packages, written once and used twice:
 *
 *  - tests/Feature/TourOperatorOnboardingTest drives it through the API end to end;
 *  - `php artisan demo:tour-operator` puts the same operator into a real database, through
 *    the same API, so it can be looked at in the app.
 *
 * Every package fills every field of the tour_package attribute_schema, so the app's
 * detail page and the admin review screen have something to show for each one.
 * `photos` name files in the folder `demo:tour-operator --photos` points at (the first is
 * the cover); the tests upload generated images instead.
 * The operator is fictional; the places are real.
 */
final class TourOperatorDemo
{
    public const OWNER = [
        'name'     => 'Rohan Sawant',
        'email'    => 'demo+tour-operator@tourkokan.test',
        'mobile'   => '9000000101',
        'password' => 'TourDemo#2026',
    ];

    public const ROLE_REASON = 'I run guided coastal and heritage tours across Sindhudurg from Malvan and want to list my packages.';

    public const BUSINESS = [
        'name'         => 'Sindhudurg Sea Trails',
        'tag_line'     => 'Small-group tours of the Malvan coast, since 2012',
        'description'  => 'Sindhudurg Sea Trails runs small-group tours of the Malvan coast and the forts and temples of Sindhudurg: '
                        . 'Sindhudurg and Vijaydurg forts, scuba and snorkelling at Tarkarli, the Karli backwaters, Kunkeshwar and the '
                        . 'Sawantwadi palace. Every tour has a local guide who speaks Marathi, Hindi and English.',
        'latitude'     => 16.0612,
        'longitude'    => 73.4636,
        'town'         => 'Malvan',
        'pin_code'     => '416606',
        'phone'        => '9000000102',
        'whatsapp'     => '9000000101',
        'domain_name'  => 'https://example.com/sindhudurg-sea-trails',
        'reg_type'     => 'udyam',
        'reg_number'   => 'UDYAM-MH-34-0012345',
        'social_media' => ['instagram' => 'https://instagram.com/example_sea_trails'],
    ];

    /** The tour packages, each with every attribute filled and its price tiers. */
    public const PACKAGES = [
        [
            'name'           => 'Malvan Coast & Sindhudurg Fort — 2D/1N',
            'mr_name'        => 'मालवण किनारा आणि सिंधुदुर्ग किल्ला — २ दिवस / १ रात्र',
            'description'    => 'Two unhurried days on the Malvan coast: a boat to Sindhudurg fort, snorkelling at Tarkarli, '
                              . 'a Karli backwater sunset and a Malvani dinner. A night in a sea-facing homestay at Tarkarli.',
            'mr_description' => 'मालवण किनाऱ्यावर दोन दिवस: सिंधुदुर्ग किल्ला, तारकर्ली स्नॉर्कलिंग, कर्ली खाडीतील सूर्यास्त आणि मालवणी जेवण.',
            'base_price'     => 4499,
            'sale_price'     => 3999,
            'unit'           => 'per_person',
            'tax_rate'       => 5,
            'hsn_code'       => '998555',
            'price_includes_tax' => true,
            'available_from' => '2026-10-01',
            'available_to'   => '2027-05-31',
            'photos'         => ['malvan.jpg', 'vengurla.jpg'],
            'attributes'     => [
                'days'                => 2,
                'nights'              => 1,
                'start_point'         => 'Malvan ST bus stand',
                'pickup_points'       => ['Malvan ST bus stand', 'Kudal railway station', 'Sindhudurg airport (Chipi)'],
                'departs'             => ['Saturday', 'Sunday'],
                'min_group_size'      => 2,
                'group_size'          => 15,
                'includes'            => ['Transport', 'Stay', 'Meals', 'Guide', 'Boating', 'Snorkelling'],
                'itinerary'           => [
                    'Day 1 — Pickup at 9 am, boat to Sindhudurg fort, Malvani thali lunch, Tarkarli beach, Karli backwater sunset cruise, night at a Tarkarli homestay.',
                    'Day 2 — Snorkelling at Tarkarli, Rock Garden, Malvan market for kokum and cashews, drop by 5 pm.',
                ],
                'inclusions'          => ['AC vehicle for all transfers', 'One night in a sea-facing homestay (twin sharing)', 'Breakfast, lunch and dinner on day 1, breakfast on day 2', 'Fort boat tickets', 'Snorkelling with a life jacket and instructor', 'Local guide'],
                'exclusions'          => ['Scuba diving (paid at the centre)', 'Personal shopping', 'Anything not listed as included'],
                'languages'           => ['Marathi', 'Hindi', 'English'],
                'difficulty'          => 'Easy',
                'things_to_carry'     => ['Swimwear and a change of clothes', 'Sunscreen and a cap', 'A photo ID'],
                'cancellation_policy' => 'Full refund up to 7 days before the trip, 50% up to 3 days before, none after. Trips cancelled for weather are rescheduled or refunded in full.',
            ],
            'variants' => [
                ['name' => 'Adult — twin sharing', 'price' => 4499, 'sale_price' => 3999, 'is_default' => true],
                ['name' => 'Adult — single room', 'price' => 5999],
                ['name' => 'Child (5–11 years)', 'price' => 2499],
            ],
        ],
        [
            'name'           => 'Tarkarli Scuba & Backwaters Day Trip',
            'mr_name'        => 'तारकर्ली स्कुबा आणि खाडी सफर',
            'description'    => 'One day on the water: a beginner scuba dive at Tarkarli with a certified instructor, then a slow boat '
                              . 'through the Karli backwaters and Devbag sangam. No swimming needed for the dive.',
            'mr_description' => 'तारकर्लीत प्रशिक्षकासोबत स्कुबा डायव्हिंग आणि कर्ली खाडीतील बोट सफर.',
            'base_price'     => 3200,
            'sale_price'     => null,
            'unit'           => 'per_person',
            'tax_rate'       => 5,
            'hsn_code'       => '998555',
            'price_includes_tax' => true,
            'available_from' => '2026-10-15',
            'available_to'   => '2027-05-15',
            'photos'         => ['vengurla.jpg', 'malvan.jpg'],
            'attributes'     => [
                'days'                => 1,
                'nights'              => 0,
                'start_point'         => 'Tarkarli jetty',
                'pickup_points'       => ['Tarkarli jetty', 'Malvan ST bus stand'],
                'departs'             => ['Daily'],
                'min_group_size'      => 1,
                'group_size'          => 8,
                'includes'            => ['Boating', 'Water sports', 'Guide'],
                'itinerary'           => [
                    '8:30 am — Briefing and gear at Tarkarli jetty, boat to the dive site, 20-minute beginner dive.',
                    '12:30 pm — Lunch at a Malvani restaurant (own cost), then the Karli backwaters and Devbag sangam by boat until 4 pm.',
                ],
                'inclusions'          => ['Beginner scuba dive with a certified instructor', 'Dive gear and underwater photos', 'Backwater boat ride'],
                'exclusions'          => ['Lunch', 'Transport to Tarkarli'],
                'languages'           => ['Marathi', 'Hindi', 'English'],
                'difficulty'          => 'Moderate',
                'things_to_carry'     => ['Swimwear', 'A towel', 'A medical certificate if you have asthma or heart trouble'],
                'cancellation_policy' => 'Full refund if cancelled 48 hours ahead. Dives cancelled for sea conditions are refunded in full.',
            ],
            'variants' => [
                ['name' => 'Adult', 'price' => 3200, 'is_default' => true],
                ['name' => 'Child (10–14 years)', 'price' => 2600],
            ],
        ],
        [
            'name'           => 'Sindhudurg Heritage Circuit — 3D/2N',
            'mr_name'        => 'सिंधुदुर्ग वारसा सहल — ३ दिवस / २ रात्री',
            'description'    => 'Forts, temples and palaces across the district in three days: Vijaydurg and Kunkeshwar in Devgad, '
                              . 'Sindhudurg fort in Malvan, and the Sawantwadi palace and Moti Talao with its wooden toy workshops.',
            'mr_description' => 'विजयदुर्ग, कुणकेश्वर, सिंधुदुर्ग किल्ला आणि सावंतवाडी राजवाडा — तीन दिवसांत.',
            'base_price'     => 8999,
            'sale_price'     => 8499,
            'unit'           => 'per_person',
            'tax_rate'       => 5,
            'hsn_code'       => '998555',
            'price_includes_tax' => true,
            'available_from' => '2026-11-01',
            'available_to'   => '2027-04-30',
            'photos'         => ['sawantwadi.jpg', 'kudal.jpg'],
            'attributes'     => [
                'days'                => 3,
                'nights'              => 2,
                'start_point'         => 'Kankavli railway station',
                'pickup_points'       => ['Kankavli railway station', 'Kudal railway station'],
                'departs'             => ['Friday', 'On request'],
                'min_group_size'      => 4,
                'group_size'          => 20,
                'includes'            => ['Transport', 'Stay', 'Meals', 'Guide', 'Tickets'],
                'itinerary'           => [
                    'Day 1 — Kankavli pickup, Vijaydurg fort, lunch in Devgad, Kunkeshwar temple and beach at sunset, night in Devgad.',
                    'Day 2 — Drive to Malvan, Sindhudurg fort by boat, Rock Garden, Malvani dinner, night in Malvan.',
                    'Day 3 — Sawantwadi palace and Moti Talao, the wooden toy workshops, drop at Kudal station by 4 pm.',
                ],
                'inclusions'          => ['AC vehicle for the whole tour', 'Two nights in hotels (twin sharing)', 'All breakfasts and dinners', 'Fort and palace entry tickets', 'Local guide'],
                'exclusions'          => ['Lunches', 'Camera fees at monuments', 'Train or bus fare to Kankavli'],
                'languages'           => ['Marathi', 'Hindi', 'English', 'Konkani'],
                'difficulty'          => 'Easy',
                'things_to_carry'     => ['Comfortable walking shoes', 'A light jacket for the evenings', 'A photo ID'],
                'cancellation_policy' => 'Full refund up to 10 days before departure, 50% up to 5 days before, none after.',
            ],
            'variants' => [
                ['name' => 'Adult — twin sharing', 'price' => 8999, 'sale_price' => 8499, 'is_default' => true],
                ['name' => 'Adult — triple sharing', 'price' => 7999],
                ['name' => 'Child (5–11 years)', 'price' => 4500],
            ],
        ],
        [
            'name'           => 'Kankavli Temples & Bhalchandra Maharaj Math Day Tour',
            'mr_name'        => 'कणकवली मंदिरे आणि भालचंद्र महाराज मठ दर्शन',
            'description'    => 'A quiet day of darshan around Kankavli: the Bhalchandra Maharaj math, the old temples of the town, '
                              . 'and a home-cooked Malvani vegetarian lunch with a local family.',
            'mr_description' => 'भालचंद्र महाराज मठ, कणकवलीतील जुनी मंदिरे आणि घरगुती शाकाहारी मालवणी जेवण.',
            'base_price'     => 1499,
            'sale_price'     => null,
            'unit'           => 'per_person',
            'tax_rate'       => 5,
            'hsn_code'       => '998555',
            'price_includes_tax' => true,
            'available_from' => null,
            'available_to'   => null,
            'photos'         => ['kudal.jpg', 'kankavli.jpg'],
            'attributes'     => [
                'days'                => 1,
                'nights'              => 0,
                'start_point'         => 'Kankavli railway station',
                'pickup_points'       => ['Kankavli railway station', 'Kankavli ST bus stand'],
                'departs'             => ['Daily'],
                'min_group_size'      => 2,
                'group_size'          => 12,
                'includes'            => ['Transport', 'Meals', 'Guide'],
                'itinerary'           => [
                    '9 am — Pickup and the Bhalchandra Maharaj math, then two of the town\'s old temples.',
                    '1 pm — Vegetarian Malvani lunch with a local family, back at the station by 4 pm.',
                ],
                'inclusions'          => ['AC vehicle', 'Vegetarian lunch', 'Local guide'],
                'exclusions'          => ['Temple offerings'],
                'languages'           => ['Marathi', 'Hindi'],
                'difficulty'          => 'Easy',
                'things_to_carry'     => ['Clothes suitable for temples', 'Water bottle'],
                'cancellation_policy' => 'Full refund if cancelled a day ahead.',
            ],
            'variants' => [
                ['name' => 'Adult', 'price' => 1499, 'is_default' => true],
                ['name' => 'Child (5–11 years)', 'price' => 899],
            ],
        ],
    ];
}
