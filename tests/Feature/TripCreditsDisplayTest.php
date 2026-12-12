<?php

namespace Tests\Feature;

use App\Models\AiConfig;
use App\Models\Category;
use App\Models\Site;
use App\Models\User;
use App\Services\Credits\CreditLedger;
use Tests\ApiTestCase;

/**
 * One plan count on every traveller screen, and the guest told up front.
 *
 * The signup grant is lazy — written on the first generation, behind the
 * verified-email gate — so the raw ledger sum reads 0 for a guest and for a
 * verified account that has never planned. The review screen (trip/cart,
 * trip/questionSet) said "3 free plans left" while My Trips (trip/myTrips)
 * said "0", because the two halves of the API read different numbers under
 * the same `credits` key.
 *
 * And a guest was shown "This plan is free" and then refused by
 * VerifiedEmailMiddleware. `needs_account` tells the app before they tap.
 */
class TripCreditsDisplayTest extends ApiTestCase
{
    private Site $malvan;

    protected function setUp(): void
    {
        parent::setUp();

        $destination = Category::create([
            'name' => 'Destination', 'code' => 'destination', 'icon' => '', 'status' => true,
        ]);
        $city = Category::create([
            'name' => 'City', 'code' => 'city', 'icon' => '', 'status' => true,
            'parent_id' => $destination->id,
        ]);

        $this->malvan = Site::create([
            'name' => 'Malvan', 'description' => 'A Konkan town used for testing credits.',
            'status' => true, 'submission_status' => 'approved',
            'latitude' => 16.06, 'longitude' => 73.47,
        ]);
        $this->malvan->categories()->attach($city->id);
    }

    /** Exactly what /register with is_guest leaves: a working JWT, no verified email. */
    private function guest(): User
    {
        $guest = User::factory()->create(['isVerified' => false]);
        $guest->forceFill(['email_verified_at' => null])->save();

        return $guest->fresh();
    }

    private function verifiedUser(): User
    {
        $user = $this->userWithRole('user');
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user->fresh();
    }

    /** @return array<string,int> endpoint => the credits it reported */
    private function creditsOnEveryScreen(User $user): array
    {
        $call = fn (string $uri, array $body = []) => $this->assertApiSuccess(
            $this->actingAs($user, 'api')->postJson($uri, $body)
        )->json('data.credits');

        return [
            'trip/questionSet' => $call('/api/v2/trip/questionSet'),
            'trip/cart'        => $call('/api/v2/trip/cart'),
            'trip/quote'       => $call('/api/v2/trip/quote', ['town_site_ids' => [$this->malvan->id], 'days' => 1]),
            'trip/myTrips'     => $call('/api/v2/trip/myTrips'),
        ];
    }

    private function freePlans(): int
    {
        return (int) AiConfig::get('free_plans_on_signup', 3);
    }

    // ── One number ───────────────────────────────────────────────────────────

    public function test_a_guest_sees_the_same_plan_count_on_every_screen(): void
    {
        $guest = $this->guest();

        $credits = $this->creditsOnEveryScreen($guest);

        $this->assertSame(
            array_fill_keys(array_keys($credits), $this->freePlans()),
            $credits,
            'Every traveller screen must show the same number'
        );
        $this->assertSame(0, app(CreditLedger::class)->balance($guest), 'and nothing was granted to read it');
    }

    public function test_a_verified_user_who_has_never_planned_sees_the_same_count_everywhere(): void
    {
        $user = $this->verifiedUser();

        $credits = $this->creditsOnEveryScreen($user);

        $this->assertSame(array_fill_keys(array_keys($credits), $this->freePlans()), $credits);
        $this->assertSame(0, app(CreditLedger::class)->balance($user), 'reading the count grants nothing');
    }

    public function test_once_the_grant_is_made_every_screen_still_agrees(): void
    {
        $user   = $this->verifiedUser();
        $ledger = app(CreditLedger::class);
        $ledger->grantSignupCredits($user);
        $ledger->grant($user, 2, 'referral');

        $credits = $this->creditsOnEveryScreen($user);

        $this->assertSame(array_fill_keys(array_keys($credits), $this->freePlans() + 2), $credits);
    }

    // ── needs_account ────────────────────────────────────────────────────────

    public function test_a_guest_is_told_up_front_that_planning_needs_an_account(): void
    {
        $guest = $this->guest();

        foreach (['/api/v2/trip/cart', '/api/v2/trip/questionSet'] as $uri) {
            $this->assertTrue(
                $this->assertApiSuccess($this->actingAs($guest, 'api')->postJson($uri))->json('data.needs_account'),
                "{$uri} should flag the guest"
            );
        }

        // The flag and the gate are the same rule: the guest is refused.
        $refusal = $this->actingAs($guest, 'api')->postJson('/api/v2/trip/plan', [
            'town_site_ids' => [$this->malvan->id], 'days' => 1,
        ]);
        $this->assertApiFailure($refusal);
        $this->assertSame('verification_required', $refusal->json('data.reason'));
    }

    public function test_a_verified_user_needs_no_account(): void
    {
        $user = $this->verifiedUser();

        foreach (['/api/v2/trip/cart', '/api/v2/trip/questionSet'] as $uri) {
            $this->assertFalse(
                $this->assertApiSuccess($this->actingAs($user, 'api')->postJson($uri))->json('data.needs_account'),
                "{$uri} should not flag a verified user"
            );
        }
    }
}
