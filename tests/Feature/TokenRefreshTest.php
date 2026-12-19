<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Carbon;
use Tests\ApiTestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Renewing a sign-in.
 *
 * A token lasts a week (JWT_TTL). The app renews it when it is getting old, or
 * when a request is refused because it has run out, so someone who opens the
 * app at least once a month (JWT_REFRESH_TTL) is never signed out. Renewing
 * used to sit behind the same check as every other request, so an expired
 * token could not be renewed at all.
 */
class TokenRefreshTest extends ApiTestCase
{
    private function tokenIssued(User $user, Carbon $at): string
    {
        Carbon::setTestNow($at);
        $token = JWTAuth::fromUser($user);
        Carbon::setTestNow();

        return $token;
    }

    private function refresh(string $token)
    {
        // Each real request starts clean; in a test the app (and the token the
        // JWT service last held) carries over between requests.
        JWTAuth::unsetToken();
        app('tymon.jwt')->unsetToken();
        auth()->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer ' . $token)->postJson('/api/v2/auth/refresh');
    }

    public function test_a_valid_token_is_renewed(): void
    {
        $user = User::factory()->create();
        $old = $this->tokenIssued($user, now()->subDay());

        $res = $this->refresh($old);

        $this->assertApiSuccess($res);
        $new = $res->json('data.access_token');
        $this->assertNotEmpty($new);
        $this->assertNotSame($old, $new);
        $this->assertSame($user->id, JWTAuth::setToken($new)->authenticate()->id);
    }

    public function test_an_expired_token_is_renewed_within_the_refresh_window(): void
    {
        $user = User::factory()->create();
        $old = $this->tokenIssued($user, now()->subDays(10));

        // The week is over: an ordinary request is refused.
        $this->withHeader('Authorization', 'Bearer ' . $old)->postJson('/api/v2/user-profile')->assertStatus(401);

        $res = $this->refresh($old);

        $this->assertApiSuccess($res);
        $this->assertSame($user->id, JWTAuth::setToken($res->json('data.access_token'))->authenticate()->id);
    }

    public function test_a_token_older_than_the_refresh_window_is_refused(): void
    {
        $user = User::factory()->create();
        $old = $this->tokenIssued($user, now()->subDays(31));

        $this->refresh($old)->assertStatus(401);
    }

    public function test_no_token_is_refused(): void
    {
        $this->postJson('/api/v2/auth/refresh')->assertStatus(401);
    }

    public function test_renewing_keeps_working_past_the_first_month(): void
    {
        $user = User::factory()->create();
        $token = $this->tokenIssued($user, now()->subDays(25));

        // Renew every 20 days for two months: each renewal starts a new window.
        $start = now()->startOfDay();
        foreach ([0, 20, 40, 60] as $day) {
            Carbon::setTestNow($start->copy()->addDays($day));
            $res = $this->refresh($token);
            $this->assertSame(200, $res->status(), "day {$day}: " . $res->getContent());
            $this->assertApiSuccess($res);
            $token = $res->json('data.access_token');
            $this->assertSame(now()->timestamp, JWTAuth::setToken($token)->getPayload()->get('iat'));
        }
        Carbon::setTestNow();
    }

    public function test_a_renewed_token_cannot_be_renewed_again_after_the_grace_period(): void
    {
        $user = User::factory()->create();
        $old = $this->tokenIssued($user, now()->subDay());
        $this->assertApiSuccess($this->refresh($old));

        Carbon::setTestNow(now()->addMinute());
        $this->refresh($old)->assertStatus(401);
        Carbon::setTestNow();
    }
}
