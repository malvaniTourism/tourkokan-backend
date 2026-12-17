<?php

namespace Tests\Feature;

use App\Models\BonusTypes;
use App\Models\Roles;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Facades\Http;
use Tests\ApiTestCase;

/**
 * A referral code at Google sign-in.
 *
 * The app keeps the code from the intro screen (or a referral link) and sends
 * it with every sign-in. A wrong code used to fail the whole request, so the
 * person could not sign in again until they cleared the app's data — and a new
 * account was created before the error, left without its joining bonus. A code
 * now never stops a sign-in; `data.referral` says what became of it.
 */
class GoogleReferralTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google.allowed_audiences' => ['test-client']]);
        Roles::firstOrCreate(['code' => 'tourist'], ['name' => 'Tourist']);
        BonusTypes::firstOrCreate(['code' => 'joining_bonus_coins'], ['name' => 'Joining bonus', 'amount' => 100]);
        BonusTypes::firstOrCreate(['code' => 'referral_bonus_coins'], ['name' => 'Referral bonus', 'amount' => 50]);
    }

    private function signIn(string $email, ?string $code)
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response([
                'sub' => 'google-sub-' . md5($email), 'aud' => 'test-client',
                'email' => $email, 'email_verified' => 'true', 'name' => 'New Traveller',
            ]),
        ]);

        return $this->postJson('/api/v2/auth/googleAuth', array_filter([
            'token' => 'a.b.c',
            'referral_code' => $code,
        ], fn ($v) => $v !== null));
    }

    public function test_an_existing_account_signs_in_with_a_wrong_code(): void
    {
        $user = $this->userWithRole('user');

        $res = $this->assertApiSuccess($this->signIn($user->email, 'NOSUCHCODE'));

        $this->assertNotEmpty($res->json('data.access_token'));
        $this->assertSame('not_applicable', $res->json('data.referral'));
    }

    public function test_a_new_account_is_made_whole_with_a_wrong_code(): void
    {
        $res = $this->assertApiSuccess($this->signIn('first.time@example.com', 'NOSUCHCODE'));

        $this->assertSame('not_found', $res->json('data.referral'));
        $user = User::findByEmail('first.time@example.com');
        $this->assertNotNull($user);
        // The joining bonus, with no referrer — the account is not half-made.
        $wallet = Wallet::where('user_id', $user->id)->sole();
        $this->assertSame(100, (int) $wallet->amount);
        $this->assertNull($wallet->referrer_id);
    }

    public function test_a_valid_code_still_credits_the_referrer(): void
    {
        $referrer = $this->userWithRole('user');
        $referrer->forceFill(['uid' => 'FRIEND1234'])->save();

        $res = $this->assertApiSuccess($this->signIn('invited@example.com', 'FRIEND1234'));

        $this->assertSame('applied', $res->json('data.referral'));
        $newUser = User::findByEmail('invited@example.com');
        $this->assertSame($referrer->id, (int) Wallet::where('user_id', $newUser->id)->sole()->referrer_id);
        $this->assertSame(50, (int) Wallet::where('user_id', $referrer->id)->where('referee_id', $newUser->id)->sole()->amount);
    }

    public function test_no_code_reports_nothing(): void
    {
        $res = $this->assertApiSuccess($this->signIn('plain@example.com', null));

        $this->assertNull($res->json('data.referral'));
    }
}
