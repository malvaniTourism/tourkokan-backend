<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\ApiTestCase;

/**
 * A guest account (name only, no email/mobile) can page through the first two pages of the
 * route lists; asking for page 3+ returns a sign-up nudge instead. A registered user — anyone
 * with an email or mobile on file — is never limited.
 */
class GuestRoutePaginationTest extends ApiTestCase
{
    private function guest(): User
    {
        // Unverified — the state a guest token carries; regular login can't reach it.
        return User::factory()->create(['isVerified' => false]);
    }

    private function registered(): User
    {
        return User::factory()->create(['isVerified' => true]);
    }

    private function hit(User $user, string $endpoint, int $page)
    {
        return $this->actingAs($user, 'api')->postJson("/api/v2/{$endpoint}", ['page' => $page]);
    }

    public function test_the_guest_helper_keys_off_verification(): void
    {
        $this->assertTrue($this->guest()->isGuest(), 'An unverified account is a guest.');
        $this->assertFalse($this->registered()->isGuest(), 'A verified account is not a guest.');
    }

    /**
     * The timetable is open to everyone (TK-07): a guest reads as far as
     * they like, as a signed-in traveller does.
     *
     * @dataProvider endpoints
     */
    public function test_a_guest_can_read_every_page(string $endpoint): void
    {
        $guest = $this->guest();

        foreach ([1, 2, 3, 50] as $page) {
            $this->assertApiSuccess($this->hit($guest, $endpoint, $page));
        }
    }

    /** @dataProvider endpoints */
    public function test_a_registered_user_is_never_walled(string $endpoint): void
    {
        $this->assertApiSuccess($this->hit($this->registered(), $endpoint, 3));
        $this->assertApiSuccess($this->hit($this->registered(), $endpoint, 50));
    }

    public static function endpoints(): array
    {
        return [
            'route search' => ['routes'],
            'route list'   => ['listroutes'],
        ];
    }
}
