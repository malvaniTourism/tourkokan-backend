<?php

namespace Tests\Feature;

use App\Models\AppVersion;
use App\Models\User;
use Tests\ApiTestCase;

/**
 * Each store's app is told its own newest version, so a release can be made
 * required on Android (3.0.0 over 2.x forces the update) while iPhones, whose
 * 3.0.0 is not out yet, keep working.
 */
class AppVersionPerPlatformTest extends ApiTestCase
{
    private User $traveller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->traveller = $this->userWithRole('user');

        // The base class made android 1.0.0. Newest overall: iOS 2.1.3.
        $this->version('android', '3.0.0', now()->addMinute());
        $this->version('ios', '2.1.3', now()->addMinutes(2));
    }

    private function version(string $platform, string $number, $at): void
    {
        AppVersion::create([
            'platform' => $platform, 'version_number' => $number, 'release_date' => now()->toDateString(),
        ])->forceFill(['created_at' => $at])->save();
    }

    private function landingVersion(array $headers = []): ?string
    {
        return $this->assertApiSuccess(
            $this->actingAs($this->traveller, 'api')->withHeaders($headers)->postJson('/api/v2/landingpage')
        )->json('data.version.version_number');
    }

    public function test_an_app_that_says_its_platform_gets_that_platforms_version(): void
    {
        $this->assertSame('3.0.0', $this->landingVersion(['X-Platform' => 'android']));
        $this->assertSame('2.1.3', $this->landingVersion(['X-Platform' => 'ios']));
    }

    public function test_builds_that_say_nothing_are_known_by_their_http_client(): void
    {
        $this->assertSame('3.0.0', $this->landingVersion(['User-Agent' => 'okhttp/4.9.2']));
        $this->assertSame('2.1.3', $this->landingVersion(['User-Agent' => 'tourkokan/66 CFNetwork/1494.0.7 Darwin/23.4.0']));
    }

    public function test_an_unknown_client_gets_the_newest_of_any_as_before(): void
    {
        $this->assertSame('2.1.3', $this->landingVersion(['User-Agent' => 'Mozilla/5.0']));
    }

    public function test_the_same_version_may_be_entered_once_per_platform(): void
    {
        $admin = $this->userWithRole('admin');
        $add   = fn (string $platform) => $this->actingAs($admin, 'api')->postJson('/admin/v2/addAppVersion', [
            'platform' => $platform, 'version_number' => '3.0.0', 'release_date' => now()->format('Y-m-d H:i:s'),
        ]);

        $this->assertApiSuccess($add('ios'));
        $this->assertApiFailure($add('android'), 200);
    }
}
