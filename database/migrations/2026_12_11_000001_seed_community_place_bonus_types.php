<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The rewards for sharing a place, booked on the existing `wallets` ledger.
 *
 * Like trip credits, there is no rewards table: a reward is a `wallets` row,
 * and `wallets.bonus_id` is NOT NULL, so each kind of reward needs its
 * `bonus_types` row. The amount lives here as data so an admin can change it
 * without a deploy; App\Services\Community\CommunityRewards reads it at the
 * moment of payment.
 *
 * Nothing is paid on submit — only when an admin approves the place — so the
 * rewards cannot be farmed by adding made-up places.
 */
class SeedCommunityPlaceBonusTypes extends Migration
{
    private const TYPES = [
        [
            'name'        => 'Place contributed',
            'code'        => 'place_contributed',
            // A quarter of the joining bonus (1000), half a referral (500).
            'amount'      => 250.00,
            'description' => 'Coins for adding a public place to Tourkokan, paid when an admin approves it.',
        ],
        [
            'name'        => 'Place confirmed',
            'code'        => 'place_confirmed',
            'amount'      => 50.00,
            'description' => 'Coins for confirming a place someone else added, paid when an admin approves it.',
        ],
    ];

    public function up()
    {
        foreach (self::TYPES as $type) {
            if (DB::table('bonus_types')->where('code', $type['code'])->exists()) {
                continue;
            }

            DB::table('bonus_types')->insert($type + [
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down()
    {
        DB::table('bonus_types')->whereIn('code', array_column(self::TYPES, 'code'))->delete();
    }
}
