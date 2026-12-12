<?php

namespace Tests\Feature;

use App\Models\BonusTypes;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Credits\CreditLedger;
use Tests\ApiTestCase;

/**
 * "Wallet Points" on the profile (`wallets_sum_amount`) are coins.
 *
 * AI trip credits are booked on the same `wallets` ledger (CreditLedger,
 * bonus type `trip_credit`), and the profile used to sum every row — so three
 * free plans showed up as three extra points.
 */
class ProfileWalletPointsTest extends ApiTestCase
{
    private function points(User $user): float
    {
        return (float) $this->assertApiSuccess(
            $this->actingAs($user, 'api')->postJson('/api/v2/user-profile')
        )->json('data.wallets_sum_amount');
    }

    public function test_wallet_points_count_coins_and_not_trip_credits(): void
    {
        $user    = $this->userWithRole('user');
        $joining = BonusTypes::create([
            'name' => 'Joining Bonus coins', 'code' => 'joining_bonus_coins', 'amount' => 1000,
            'description' => 'On first registration.',
        ]);
        Wallet::create(['user_id' => $user->id, 'bonus_id' => $joining->id, 'amount' => 1000, 'description' => 'joining']);

        app(CreditLedger::class)->grant($user, 3, 'signup');
        $this->assertSame(3, app(CreditLedger::class)->balance($user), 'the credits are on the same ledger');

        $this->assertEquals(1000, $this->points($user));
    }

    public function test_points_for_a_shared_place_are_coins(): void
    {
        $user = $this->userWithRole('user');
        Wallet::create([
            'user_id' => $user->id,
            'bonus_id' => BonusTypes::where('code', 'place_contributed')->value('id'),
            'amount' => 250,
            'description' => 'community:added:1',
        ]);
        app(CreditLedger::class)->grant($user, 3, 'signup');

        $this->assertEquals(250, $this->points($user));
    }

    public function test_someone_with_only_trip_credits_has_no_points(): void
    {
        $user = $this->userWithRole('user');
        app(CreditLedger::class)->grant($user, 3, 'signup');

        $this->assertEquals(0, $this->points($user));
    }
}
