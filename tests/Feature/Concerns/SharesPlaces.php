<?php

namespace Tests\Feature\Concerns;

use App\Models\Category;
use App\Models\Site;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * The world the Share-your-place tests stand in: the platform's taxonomy, a
 * town nearby and one far away, and helpers to share, confirm and list
 * places. For classes extending Tests\ApiTestCase.
 */
trait SharesPlaces
{
    /** A lane in Malvan, about 1.5 km from the town's own pin. */
    protected const HERE = [16.0700, 73.4800];

    protected Site $malvan;
    protected Site $kolhapur;

    /** @var array<string,Category> by code */
    protected array $kinds = [];

    protected function setUpPlaces(): void
    {
        Storage::fake();

        $this->kinds = $this->taxonomy();

        $this->malvan   = $this->town('Malvan');
        // Over the ghats, ~100 km away: not a town anyone in Malvan stands in.
        $this->kolhapur = $this->town('Kolhapur');
        $this->kolhapur->forceFill(['latitude' => 16.7050, 'longitude' => 74.2433])->save();
    }

    /**
     * The production tree, as far as these tests need it: public kinds under
     * their parents, a business kind, the destination kinds, and one retired
     * kind that must not be offered.
     *
     * @return array<string,Category>
     */
    protected function taxonomy(): array
    {
        $parent = fn (string $code, string $name, bool $business = false) => Category::create([
            'name' => $name, 'mr_name' => $name, 'code' => $code, 'icon' => '', 'status' => true,
            'is_business' => $business,
        ]);

        $kokanView   = $parent('kokan_view', 'Kokan View', true);
        $transport   = $parent('transportation', 'Transportation');
        $food        = $parent('food', 'Food', true);
        $destination = $parent('destination', 'Destination');

        $child = fn (Category $under, string $code, string $name, string $mr, bool $live = true, bool $business = false) => Category::create([
            'name' => $name, 'mr_name' => $mr, 'code' => $code, 'icon' => '', 'status' => $live,
            'parent_id' => $under->id, 'is_business' => $business,
        ]);

        return [
            'beach'      => $child($kokanView, 'beach', 'Beach', 'समुद्रकिनारा'),
            'temple'     => $child($kokanView, 'temple', 'Temple', 'मंदिर'),
            'retired'    => $child($kokanView, 'old_view', 'Old View', 'जुने दृश्य', false),
            'msrtc'      => $child($transport, 'msrtc', 'Bus Stop', 'बस थांबा'),
            'restaurant' => $child($food, 'restaurant', 'Restaurant', 'उपहारगृह', business: true),
            // Before ApiTestCase::town(), which reuses whatever `village` exists.
            'village'    => $child($destination, 'village', 'Village', 'गाव'),
            'area'       => $child($destination, 'area', 'Area', 'वाडी'),
        ];
    }

    /** A signed-in traveller: verified, so not one of the app's throwaway guests. */
    protected function member(string $language = 'en'): User
    {
        $user = $this->userWithRole('user');
        $user->forceFill(['isVerified' => true, 'language' => $language])->save();

        return $user->fresh();
    }

    /** What /register with is_guest leaves: a working token and no verified identity. */
    protected function guest(): User
    {
        return User::factory()->create(['isVerified' => false]);
    }

    /** A point this many metres north (and east) of another. */
    protected function moved(array $from, float $northM, float $eastM = 0): array
    {
        return [
            $from[0] + $northM / 111320,
            $from[1] + $eastM / (111320 * cos(deg2rad($from[0]))),
        ];
    }

    protected function photo(string $name = 'place.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 800, 600);
    }

    /** Any site at a point: a listed place by default. */
    protected function listedPlace(
        string $name,
        array $at,
        string $kind = 'msrtc',
        string $status = 'approved',
        ?User $owner = null,
        bool $live = true
    ): Site {
        $site = (new Site)->forceFill([
            'name' => $name, 'mr_name' => null, 'description' => 'A Kokan place used for testing purposes.',
            'mr_description' => '', 'status' => $live, 'submission_status' => $status,
            'latitude' => $at[0], 'longitude' => $at[1], 'parent_id' => $this->malvan->id,
            'user_id' => $owner?->id,
        ]);
        $site->save();
        $site->categories()->attach($this->kinds[$kind]->id);

        return $site;
    }

    /**
     * A community place waiting for review, written the way CommunityPlaces
     * writes one — for tests that are about what happens AFTER sharing.
     *
     * @param  array<int,User>  $confirmers
     */
    protected function sharedPlace(
        User $by,
        string $name,
        array $at = self::HERE,
        array $confirmers = [],
        string $access = 'public',
        int $photos = 1,
        ?CarbonInterface $when = null,
        string $kind = 'msrtc'
    ): Site {
        $when ??= now();

        $site = (new Site)->forceFill([
            'name' => $name, 'mr_name' => null, 'description' => '', 'mr_description' => '',
            'status' => false, 'submission_status' => 'pending',
            'latitude' => $at[0], 'longitude' => $at[1], 'parent_id' => $this->malvan->id, 'user_id' => null,
            'meta_data' => ['community' => [
                'submitted_by'        => $by->id,
                'access'              => $access,
                'accuracy_m'          => 9.5,
                'submitted_at'        => $when->toIso8601String(),
                'confirmations'       => array_map(fn (User $u) => [
                    'user_id' => $u->id, 'latitude' => $at[0], 'longitude' => $at[1],
                    'accuracy_m' => 12, 'at' => $when->toIso8601String(),
                ], $confirmers),
                'confirmer_ids'       => array_map(fn (User $u) => $u->id, $confirmers),
                'possible_duplicates' => [],
                'merged_into'         => null,
                'rewarded_at'         => null,
            ]],
        ]);
        $site->created_at = $when;
        $site->updated_at = $when;
        $site->save();
        $site->categories()->attach($this->kinds[$kind]->id);

        for ($i = 0; $i < $photos; $i++) {
            $path = "testing/sites/{$site->id}-{$i}.jpg";
            Storage::put($path, 'jpeg');
            $site->gallery()->create([
                'title' => $name, 'path' => $path, 'status' => true, 'sort_order' => $i, 'is_cover' => $i === 0,
            ]);
            if ($i === 0) {
                $site->forceFill(['image' => $path])->save();
            }
        }

        return $site->fresh();
    }

    protected function submitPlace(User $as, array $overrides = [], ?array $photos = null): TestResponse
    {
        $at = $overrides['at'] ?? self::HERE;
        unset($overrides['at']);

        return $this->actingAs($as, 'api')->post('/api/v2/community/submit', array_merge([
            'name'        => 'Raut Wadi Bus Stop',
            'category_id' => $this->kinds['msrtc']->id,
            'parent_id'   => $this->malvan->id,
            'access'      => 'public',
            'latitude'    => $at[0],
            'longitude'   => $at[1],
            'accuracy_m'  => 8.5,
            'photos'      => $photos ?? [$this->photo()],
        ], $overrides), ['Accept' => 'application/json']);
    }

    protected function confirmPlace(User $as, Site|int $site, array $at = self::HERE, float $accuracy = 12): TestResponse
    {
        return $this->actingAs($as, 'api')->postJson('/api/v2/community/confirm', [
            'site_id'    => $site instanceof Site ? $site->id : $site,
            'latitude'   => $at[0],
            'longitude'  => $at[1],
            'accuracy_m' => $accuracy,
        ]);
    }

    /** The community block of a site, read back from the database. */
    protected function community(Site $site): array
    {
        return $site->fresh()->meta_data['community'];
    }
}
