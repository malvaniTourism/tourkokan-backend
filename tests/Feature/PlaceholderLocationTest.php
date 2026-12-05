<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\ApiTestCase;

/**
 * The onboarding placeholder location, and the existing accounts that never
 * got a location at all.
 *
 * From April 2026 onboarding stored 17.985222, 48.6658998 (the Yemen–Saudi
 * border) instead of the phone's GPS, and Google sign-in only saved a location
 * for brand-new accounts. These pin the three server-side halves of the fix:
 * the placeholder is never saved, an existing account with no location gets
 * one without losing a location it already has, and the bad rows can be
 * cleaned up.
 */
class PlaceholderLocationTest extends ApiTestCase
{
    private const PLACEHOLDER = ['latitude' => '17.985222', 'longitude' => '48.6658998'];

    private function signInWithGoogle(User $user, array $location)
    {
        config(['services.google.allowed_audiences' => ['test-client']]);

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response([
                'sub'            => 'google-sub-1',
                'aud'            => 'test-client',
                'email'          => $user->email,
                'email_verified' => 'true',
                'name'           => $user->name,
            ]),
        ]);

        return $this->postJson('/api/v2/auth/googleAuth', ['token' => 'a.b.c'] + $location);
    }

    private function addressFor(User $user, string $lat, string $lng): Address
    {
        return $user->address()->create([
            'country' => 'India', 'district' => 'Sindhudurg',
            'latitude' => $lat, 'longitude' => $lng,
        ]);
    }

    public function test_the_placeholder_is_recognised_and_never_geocoded(): void
    {
        $this->assertTrue(isPlaceholderLocation('17.985222', '48.6658998'));
        $this->assertTrue(isPlaceholderLocation(17.9852, 48.6659));
        $this->assertFalse(isPlaceholderLocation('16.06', '73.47'));
        $this->assertFalse(isPlaceholderLocation(null, null));

        // Returns before any call to Google, so this needs no network.
        $this->assertNull(getLocationDetails('17.985222', '48.6658998'));
    }

    public function test_an_existing_account_signing_in_with_the_placeholder_saves_nothing(): void
    {
        $user = $this->userWithRole('user');

        $this->assertApiSuccess($this->signInWithGoogle($user, self::PLACEHOLDER));

        $this->assertSame(0, $user->addresses()->count());
    }

    public function test_an_existing_location_is_never_overwritten_by_where_someone_signs_in(): void
    {
        $user = $this->userWithRole('user');
        $this->addressFor($user, '16.06', '73.47');

        // Somewhere else entirely. The account already has a location, so this
        // is not geocoded at all — and the one they have stays.
        $this->assertApiSuccess($this->signInWithGoogle($user, ['latitude' => '19.07', 'longitude' => '72.88']));

        $addresses = $user->addresses()->get();
        $this->assertCount(1, $addresses);
        $this->assertSame('16.06', (string) $addresses->first()->latitude);
    }

    public function test_the_cleanup_reports_first_and_deletes_only_with_force(): void
    {
        $user = $this->userWithRole('user');
        $other = $this->userWithRole('user');
        $this->addressFor($user, self::PLACEHOLDER['latitude'], self::PLACEHOLDER['longitude']);
        $this->addressFor($other, '16.06', '73.47');

        $this->artisan('addresses:purge-placeholder')
            ->expectsOutputToContain('1 address(es) at the placeholder location')
            ->assertSuccessful();
        $this->assertSame(2, Address::count());

        $this->artisan('addresses:purge-placeholder', ['--force' => true])
            ->expectsOutputToContain('Deleted 1 address(es)')
            ->assertSuccessful();

        // Only the placeholder went; the real one is untouched.
        $this->assertSame(0, $user->addresses()->count());
        $this->assertSame(1, $other->addresses()->count());
    }
}
