<?php

namespace Tests\Feature;

use App\Models\Gallery;
use App\Models\Site;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Community\CommunityMeta;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\ApiTestCase;
use Tests\Feature\Concerns\SharesPlaces;

/**
 * Share your place — the traveller's side (/api/v2/community/*).
 *
 * A signed-in traveller adds a public place they are standing at; someone
 * else standing at the same place confirms it. "Same place" is 25 m, a
 * compatible kind and a similar name. Nothing is paid here — see
 * CommunityReviewTest for approval.
 * Refusals are HTTP 200 with data.reason; malformed input is a 422.
 */
class CommunityPlacesTest extends ApiTestCase
{
    use SharesPlaces;

    private User $asha;
    private User $vijay;
    private User $meera;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPlaces();

        $this->asha  = $this->member();
        $this->vijay = $this->member();
        $this->meera = $this->member();
    }

    private function refusedWith(string $reason, $response)
    {
        $this->assertApiFailure($response, 200);
        $this->assertSame($reason, $response->json('data.reason'), $response->getContent());

        return $response;
    }

    /**
     * Runs `$then` once, right after this person's row is locked: what a
     * parallel request would have committed while this one waited for it.
     */
    private function whenPersonLocked(User $user, Closure $then): void
    {
        $done = false;

        DB::listen(function ($query) use ($user, $then, &$done) {
            if (!$done && str_contains($query->sql, '`users`') && str_contains($query->sql, 'for update')
                && in_array($user->id, $query->bindings)) {
                $done = true;
                $then();
            }
        });
    }

    /** A confirmation of `$site` by `$user`, now, as CommunityPlaces writes one. */
    private function addConfirmation(Site $site, User $user): void
    {
        $block = $this->community($site);
        $block['confirmations'][] = [
            'user_id' => $user->id, 'latitude' => (float) $site->latitude, 'longitude' => (float) $site->longitude,
            'accuracy_m' => 10, 'at' => now()->toIso8601String(),
        ];
        $block['confirmer_ids'][] = $user->id;

        $site->forceFill(['meta_data' => ['community' => $block]])->save();
    }

    // ── Options ───────────────────────────────────────────────────────────

    public function test_options_offer_public_kinds_only_with_raw_names(): void
    {
        // A Marathi reader must still get the English name in `name`.
        $reader = $this->member('mr');

        $categories = collect($this->assertApiSuccess(
            $this->actingAs($reader, 'api')->postJson('/api/v2/community/options')
        )->json('data.categories'))->keyBy('code');

        $this->assertEqualsCanonicalizing(['beach', 'temple', 'msrtc', 'village', 'area'], $categories->keys()->all());
        $this->assertSame([
            'id' => $this->kinds['beach']->id, 'code' => 'beach', 'name' => 'Beach',
            'mr_name' => 'समुद्रकिनारा', 'parent_code' => 'kokan_view',
        ], $categories['beach']);
        $this->assertSame('transportation', $categories['msrtc']['parent_code']);
        $this->assertArrayNotHasKey('restaurant', $categories->all(), 'businesses go through the vendor form');
        $this->assertArrayNotHasKey('old_view', $categories->all(), 'a retired kind is not offered');
    }

    public function test_options_list_towns_nearest_first_when_a_position_is_given(): void
    {
        $data = $this->assertApiSuccess($this->actingAs($this->asha, 'api')->postJson('/api/v2/community/options', [
            'latitude' => self::HERE[0], 'longitude' => self::HERE[1],
        ]))->json('data');

        $this->assertSame(['Malvan', 'Kolhapur'], array_column($data['towns'], 'name'));
        $this->assertSame($this->malvan->id, $data['towns'][0]['id']);
        $this->assertEqualsWithDelta(1.5, $data['towns'][0]['distance_km'], 0.2);
        $this->assertGreaterThan(90, $data['towns'][1]['distance_km']);

        $this->assertSame([
            'min_accuracy_m' => 50, 'nearby_radius_m' => 100, 'match_radius_m' => 25, 'town_radius_km' => 40,
            'max_photos' => 3, 'points' => ['place_contributed' => 250, 'place_confirmed' => 50],
            'daily_submissions' => 10, 'daily_confirmations' => 20,
        ], $data['rules']);
    }

    public function test_options_list_towns_by_name_without_a_position(): void
    {
        $towns = $this->assertApiSuccess(
            $this->actingAs($this->asha, 'api')->postJson('/api/v2/community/options')
        )->json('data.towns');

        $this->assertSame(['Kolhapur', 'Malvan'], array_column($towns, 'name'));
        $this->assertNull($towns[0]['distance_km']);
    }

    public function test_options_take_both_coordinates_or_neither(): void
    {
        $this->assertApiFailure(
            $this->actingAs($this->asha, 'api')->postJson('/api/v2/community/options', ['latitude' => 16.07]),
            422
        );
    }

    public function test_the_community_endpoints_need_a_token(): void
    {
        foreach (['options', 'nearby', 'submit', 'confirm', 'mine'] as $endpoint) {
            $this->postJson("/api/v2/community/{$endpoint}")->assertStatus(401);
        }
    }

    // ── Submit: a new place ───────────────────────────────────────────────

    public function test_a_traveller_shares_a_new_place(): void
    {
        $response = $this->assertApiSuccess($this->submitPlace($this->asha, [
            'mr_name' => 'राऊत वाडी बस थांबा',
            'access'  => 'public',
        ], [$this->photo('front.jpg'), $this->photo('board.png')]));

        $this->assertSame('submitted', $response->json('data.outcome'));
        $this->assertSame("Thanks! We'll check it.", $response->json('message'));

        $site = Site::findOrFail($response->json('data.place.id'));

        // A public place nobody owns, waiting for review.
        $this->assertNull($site->user_id, 'a shared place is not the contributor\'s business');
        $this->assertFalse((bool) $site->status);
        $this->assertSame('pending', $site->submission_status);
        $this->assertFalse((bool) $site->is_primary);
        $this->assertSame($this->malvan->id, $site->parent_id);
        $this->assertSame('राऊत वाडी बस थांबा', $site->mr_name);
        $this->assertSame('', $site->getRawOriginal('description'));
        $this->assertSame('', $site->getRawOriginal('mr_description'));
        $this->assertEqualsWithDelta(self::HERE[0], (float) $site->latitude, 0.000001);
        $this->assertSame(['msrtc'], $site->categories->pluck('code')->all());

        $block = $this->community($site);
        $this->assertSame($this->asha->id, $block['submitted_by']);
        $this->assertSame('public', $block['access']);
        $this->assertEquals(8.5, $block['accuracy_m']);
        $this->assertSame([], $block['confirmations']);
        $this->assertSame([], $block['confirmer_ids']);
        $this->assertNull($block['merged_into']);
        $this->assertNull($block['rewarded_at']);
        $this->assertNotEmpty($block['submitted_at']);

        // Nothing is paid on submit, so made-up places earn nothing.
        $this->assertSame(0, Wallet::count());
    }

    public function test_photos_are_stored_as_the_places_gallery_with_the_first_as_cover(): void
    {
        $id = $this->assertApiSuccess($this->submitPlace(
            $this->asha,
            [],
            [$this->photo('a.jpg'), $this->photo('b.jpg'), $this->photo('c.webp')]
        ))->json('data.place.id');

        $site    = Site::findOrFail($id);
        $gallery = Gallery::where('galleryable_type', $site->getMorphClass())
            ->where('galleryable_id', $id)->orderBy('sort_order')->get();

        $this->assertCount(3, $gallery);
        $this->assertSame([true, false, false], $gallery->pluck('is_cover')->map(fn ($v) => (bool) $v)->all());
        $this->assertSame([0, 1, 2], $gallery->pluck('sort_order')->all());
        $this->assertTrue($gallery->every(fn ($g) => (bool) $g->status && $g->title === 'Raut Wadi Bus Stop'));
        $this->assertSame($gallery[0]->path, $site->getRawOriginal('image'), 'the cover is the site image');

        foreach ($gallery as $photo) {
            $this->assertStringStartsWith(config('constants.upload_path.site') . '/', $photo->path);
            Storage::assertExists($photo->path);
        }
    }

    public function test_the_submitted_contribution_has_the_contract_shape(): void
    {
        $place = $this->assertApiSuccess($this->submitPlace($this->asha, ['access' => 'private']))->json('data.place');

        $this->assertSame([
            'id', 'name', 'mr_name', 'role', 'status', 'access', 'confirmations', 'points', 'points_pending',
            'rejection_reason', 'merged', 'created_at', 'image', 'latitude', 'longitude', 'categories', 'town',
        ], array_keys($place));

        $this->assertSame('Raut Wadi Bus Stop', $place['name']);
        $this->assertNull($place['mr_name']);
        $this->assertSame('added', $place['role']);
        $this->assertSame('pending', $place['status']);
        $this->assertSame('private', $place['access']);
        $this->assertSame(0, $place['confirmations']);
        $this->assertSame(0, $place['points']);
        $this->assertSame(250, $place['points_pending']);
        $this->assertNull($place['rejection_reason']);
        $this->assertFalse($place['merged']);
        $this->assertNotNull($place['image']);
        $this->assertSame([['code' => 'msrtc', 'name' => 'Bus Stop', 'mr_name' => 'बस थांबा']], $place['categories']);
        $this->assertSame(['id' => $this->malvan->id, 'name' => 'Malvan', 'mr_name' => 'Malvan'], $place['town']);
        $this->assertIsFloat($place['latitude']);
    }

    // ── Submit: refusals ──────────────────────────────────────────────────

    public function test_a_guest_is_asked_to_sign_in_before_anything_is_checked(): void
    {
        $guest = $this->guest();
        $this->assertTrue($guest->isGuest());

        $this->refusedWith('sign_in_required', $this->submitPlace($guest));
        // Not field errors for a form a guest cannot send.
        $this->refusedWith('sign_in_required', $this->actingAs($guest, 'api')->post(
            '/api/v2/community/submit', [], ['Accept' => 'application/json']
        ));

        $this->assertSame(0, Site::whereNull('user_id')->where('submission_status', 'pending')->count());
    }

    public function test_a_rough_gps_fix_is_refused(): void
    {
        $this->refusedWith('inaccurate_location', $this->submitPlace($this->asha, ['accuracy_m' => 51]));

        $this->assertApiSuccess($this->submitPlace($this->asha, ['accuracy_m' => 50]));
    }

    public function test_a_business_kind_is_refused(): void
    {
        $this->refusedWith('invalid_category', $this->submitPlace($this->asha, [
            'category_id' => $this->kinds['restaurant']->id,
        ]));
        $this->refusedWith('invalid_category', $this->submitPlace($this->asha, [
            'category_id' => $this->kinds['retired']->id,
        ]));
        $this->refusedWith('invalid_category', $this->submitPlace($this->asha, ['category_id' => 999999]));
    }

    public function test_village_and_area_may_be_shared(): void
    {
        $this->assertApiSuccess($this->submitPlace($this->asha, [
            'name' => 'Raut Wadi', 'category_id' => $this->kinds['area']->id,
        ]));
        $this->assertApiSuccess($this->submitPlace($this->vijay, [
            'name' => 'Kandalgaon', 'category_id' => $this->kinds['village']->id, 'at' => $this->moved(self::HERE, 500),
        ]));
    }

    public function test_a_town_far_from_the_point_is_refused(): void
    {
        $this->refusedWith('town_too_far', $this->submitPlace($this->asha, ['parent_id' => $this->kolhapur->id]));
    }

    public function test_a_parent_that_is_not_a_live_town_is_a_refusal_not_a_validation_error(): void
    {
        // Hidden by an admin after the form loaded its options.
        $hidden = $this->town('Kandalgaon');
        $hidden->forceFill(['status' => false])->save();
        // A place, not a town.
        $temple = $this->listedPlace('Rameshwar Temple', $this->moved(self::HERE, 500), 'temple');

        foreach ([$hidden->id, $temple->id, 999999] as $parent) {
            // A fresh traveller each time: submit is throttled as an upload.
            $this->refusedWith('town_too_far', $this->submitPlace($this->member(), ['parent_id' => $parent]));
        }
    }

    public function test_malformed_input_is_a_validation_error(): void
    {
        $cases = [
            'no photos'      => ['photos' => []],
            'four photos'    => ['photos' => [$this->photo(), $this->photo(), $this->photo(), $this->photo()]],
            'a pdf'          => ['photos' => [\Illuminate\Http\UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')]],
            'too big'        => ['photos' => [\Illuminate\Http\UploadedFile::fake()->image('big.jpg')->size(6000)]],
            'no name'        => ['name' => ''],
            'long name'      => ['name' => str_repeat('a', 101)],
            'bad access'     => ['access' => 'secret'],
            'not an id'      => ['parent_id' => 'Malvan'],
            'no accuracy'    => ['accuracy_m' => ''],
            'bad latitude'   => ['latitude' => 120],
            'long story'     => ['description' => str_repeat('a', 1001)],
        ];

        foreach ($cases as $label => $override) {
            // A fresh traveller each time: submit is throttled as an upload.
            $response = $this->submitPlace($this->member(), $override);
            $this->assertSame(422, $response->status(), "{$label}: " . $response->getContent());
            $this->assertFalse($response->json('success'));
        }
    }

    public function test_submitting_is_throttled_as_an_upload(): void
    {
        foreach (range(1, 5) as $n) {
            $this->submitPlace($this->asha, ['accuracy_m' => 99]);
        }

        $this->submitPlace($this->asha, ['accuracy_m' => 99])->assertStatus(429);
    }

    // ── Submit: same place ────────────────────────────────────────────────

    public function test_a_place_already_listed_here_is_refused_with_that_place(): void
    {
        $listed = $this->listedPlace('Rautwadi Stop', $this->moved(self::HERE, 10));

        $response = $this->refusedWith('already_listed', $this->submitPlace($this->asha));

        $this->assertSame(
            ['id' => $listed->id, 'name' => 'Rautwadi Stop', 'mr_name' => null],
            $response->json('data.place')
        );
        $this->assertSame(1, Site::where('name', 'like', 'Raut%')->count(), 'nothing new was created');
    }

    public function test_a_listed_place_with_another_name_here_is_only_a_possible_duplicate(): void
    {
        $temple = $this->listedPlace('Rameshwar Temple', $this->moved(self::HERE, 15), 'temple');
        $far    = $this->listedPlace('Raut Wadi Bus Stop', $this->moved(self::HERE, 40));

        $id = $this->assertApiSuccess($this->submitPlace($this->asha))->json('data.place.id');

        $this->assertSame([$temple->id], $this->community(Site::find($id))['possible_duplicates']);
        $this->assertNotContains($far->id, $this->community(Site::find($id))['possible_duplicates'], '40 m is another place');
    }

    public function test_a_vendors_pending_business_here_is_not_a_listed_place(): void
    {
        $vendor   = $this->userWithRole('vendor');
        $business = $this->listedPlace('Raut Wadi Stop', $this->moved(self::HERE, 5), 'msrtc', 'pending', $vendor, false);

        $response = $this->assertApiSuccess($this->submitPlace($this->asha));

        $this->assertSame('submitted', $response->json('data.outcome'), 'not confirmed into a vendor\'s business');
        $this->assertSame([$business->id], $this->community(Site::find($response->json('data.place.id')))['possible_duplicates']);
    }

    public function test_a_village_pin_here_does_not_swallow_the_places_named_after_it(): void
    {
        // Village pins sit at the temple, the square or the ST stand.
        $village = $this->listedPlace('Kunkeshwar', $this->moved(self::HERE, 10), 'village');
        $village->forceFill(['mr_name' => 'कुणकेश्वर'])->save();

        $temple = $this->assertApiSuccess($this->submitPlace($this->asha, [
            'name' => 'Kunkeshwar Temple', 'mr_name' => 'कुणकेश्वर मंदिर', 'category_id' => $this->kinds['temple']->id,
        ]));
        $this->assertSame('submitted', $temple->json('data.outcome'), 'the temple, not the village');
        $this->assertSame(
            [$village->id],
            $this->community(Site::find($temple->json('data.place.id')))['possible_duplicates'],
            'the village is still shown to the admin'
        );

        $stand = $this->assertApiSuccess($this->submitPlace($this->vijay, [
            'name' => 'Kunkeshwar ST Stand', 'at' => $this->moved(self::HERE, 5),
        ]));
        $this->assertSame('submitted', $stand->json('data.outcome'), 'nor the temple beside it');

        // The village itself is on Tourkokan already.
        $this->refusedWith('already_listed', $this->submitPlace($this->meera, [
            'name' => 'Kunkeshwar', 'category_id' => $this->kinds['village']->id,
        ]));
    }

    public function test_a_bus_stand_beside_a_temple_is_a_place_of_its_own(): void
    {
        $temple = $this->sharedPlace($this->vijay, 'Kunkeshwar Mandir', $this->moved(self::HERE, 20), [], 'public', 1, null, 'temple');
        $listed = $this->listedPlace('Rameshwar Temple', $this->moved(self::HERE, 15), 'temple');

        $response = $this->assertApiSuccess($this->submitPlace($this->asha, [
            'name' => 'Kunkeshwar Bus Stand',
        ], [$this->photo('stand.jpg')]));

        $this->assertSame('submitted', $response->json('data.outcome'), 'not a confirmation of the temple');
        $this->assertSame([], $this->community($temple)['confirmer_ids']);
        $this->assertSame(1, $temple->gallery()->count(), 'the bus stand\'s photo is not the temple\'s');
        $this->assertEqualsCanonicalizing(
            [$temple->id, $listed->id],
            $this->community(Site::find($response->json('data.place.id')))['possible_duplicates']
        );

        // Nor is a stop named after a listed temple "already listed".
        $this->assertSame('submitted', $this->assertApiSuccess($this->submitPlace($this->vijay, [
            'name' => 'Rameshwar Bus Stop', 'at' => $this->moved(self::HERE, 12),
        ]))->json('data.outcome'));
    }

    public function test_a_rejected_place_never_blocks_a_new_one(): void
    {
        $rejected = $this->sharedPlace($this->vijay, 'Raut Wadi Bus Stop');
        $rejected->forceFill(['submission_status' => 'rejected', 'rejection_reason' => 'Blurry'])->save();
        $old = $this->listedPlace('Raut Wadi Bus Stop', $this->moved(self::HERE, 3), 'msrtc', 'rejected', null, false);

        $response = $this->assertApiSuccess($this->submitPlace($this->asha));

        $this->assertSame('submitted', $response->json('data.outcome'));
        $this->assertSame([], $this->community(Site::find($response->json('data.place.id')))['possible_duplicates']);
        $this->assertNotNull($old);
    }

    public function test_sharing_a_place_someone_else_shared_confirms_it(): void
    {
        $place = $this->sharedPlace($this->vijay, 'Raut Wadi Bus Stop', $this->moved(self::HERE, 12));

        $response = $this->assertApiSuccess($this->submitPlace($this->asha, ['name' => 'Rautwadi Stop', 'accuracy_m' => 14]));

        $this->assertSame('confirmed', $response->json('data.outcome'));
        $this->assertSame('Someone already added this — we counted you as confirming it.', $response->json('message'));
        $this->assertSame($place->id, $response->json('data.place.id'));
        $this->assertSame('confirmed', $response->json('data.place.role'));
        $this->assertSame(1, $response->json('data.place.confirmations'));
        $this->assertSame(50, $response->json('data.place.points_pending'));

        $block = $this->community($place);
        $this->assertSame([$this->asha->id], $block['confirmer_ids']);
        $this->assertSame($this->asha->id, $block['confirmations'][0]['user_id']);
        $this->assertEquals(14, $block['confirmations'][0]['accuracy_m']);
        $this->assertEqualsWithDelta(self::HERE[0], $block['confirmations'][0]['latitude'], 0.000001);

        // Their photo joins the place's gallery, behind the existing cover.
        $gallery = $place->gallery()->orderBy('sort_order')->get();
        $this->assertCount(2, $gallery);
        $this->assertFalse((bool) $gallery[1]->is_cover);
        $this->assertSame(1, Site::whereNotNull('meta_data->community')->count(), 'no second place');
        $this->assertSame(0, Wallet::count());
    }

    public function test_sharing_your_own_place_again_is_refused(): void
    {
        $this->assertApiSuccess($this->submitPlace($this->asha));

        $this->refusedWith('already_submitted', $this->submitPlace($this->asha, ['name' => 'Raut Wadi Stop']));
    }

    public function test_sharing_a_place_you_already_confirmed_is_refused(): void
    {
        $this->sharedPlace($this->vijay, 'Raut Wadi Bus Stop', self::HERE, [$this->asha]);

        $this->refusedWith('already_confirmed', $this->submitPlace($this->asha));
    }

    public function test_a_places_gallery_stops_at_ten_photos(): void
    {
        $place = $this->sharedPlace($this->vijay, 'Raut Wadi Bus Stop', self::HERE, [], 'public', 9);

        $this->assertApiSuccess($this->submitPlace($this->asha, [], [$this->photo('1.jpg'), $this->photo('2.jpg'), $this->photo('3.jpg')]));

        $this->assertSame(10, $place->gallery()->count());
        // The two that did not fit are not left behind in storage.
        $this->assertCount(10, Storage::allFiles());
    }

    // ── Daily caps ────────────────────────────────────────────────────────

    public function test_ten_new_places_a_day(): void
    {
        foreach (range(1, 10) as $n) {
            $this->sharedPlace($this->asha, "Old Well {$n}", $this->moved(self::HERE, 300 + $n * 50), [], 'public', 0);
        }

        $this->refusedWith('daily_limit', $this->submitPlace($this->asha));

        // Yesterday's do not count.
        Site::whereNull('user_id')->update(['created_at' => now()->subDay()]);

        $this->assertApiSuccess($this->submitPlace($this->asha));
    }

    public function test_twenty_confirmations_a_day(): void
    {
        foreach (range(1, 20) as $n) {
            $this->sharedPlace($this->vijay, "Spring {$n}", $this->moved(self::HERE, 300 + $n * 50), [$this->asha], 'public', 0);
        }
        $target = $this->sharedPlace($this->meera, 'Raut Wadi Bus Stop');

        $this->refusedWith('daily_limit', $this->confirmPlace($this->asha, $target));
        $this->refusedWith('daily_limit', $this->submitPlace($this->asha));
        $this->assertSame([], $this->community($target)['confirmer_ids']);
    }

    public function test_confirmations_made_yesterday_do_not_count_towards_todays_cap(): void
    {
        foreach (range(1, 20) as $n) {
            $site = $this->sharedPlace($this->vijay, "Spring {$n}", $this->moved(self::HERE, 300 + $n * 50), [$this->asha], 'public', 0, now()->subDay());
            // Half were confirmed by someone else today: the place changed
            // today, Asha's part in it did not.
            if ($n % 2) {
                $site->touch();
            }
        }
        $target = $this->sharedPlace($this->meera, 'Raut Wadi Bus Stop');

        $this->assertApiSuccess($this->confirmPlace($this->asha, $target));
    }

    public function test_the_confirmation_cap_is_counted_again_under_the_persons_lock(): void
    {
        foreach (range(1, 19) as $n) {
            $this->sharedPlace($this->vijay, "Spring {$n}", $this->moved(self::HERE, 300 + $n * 50), [$this->asha], 'public', 0);
        }
        $spare  = $this->sharedPlace($this->vijay, 'Spring 20', $this->moved(self::HERE, 2000), [], 'public', 0);
        $target = $this->sharedPlace($this->meera, 'Raut Wadi Bus Stop');

        // Her 20th, from a parallel request, lands while this one waits.
        $this->whenPersonLocked($this->asha, fn () => $this->addConfirmation($spare, $this->asha));

        $this->refusedWith('daily_limit', $this->confirmPlace($this->asha, $target));
        $this->assertSame([], $this->community($target)['confirmer_ids']);
    }

    public function test_the_submission_cap_is_counted_again_under_the_persons_lock(): void
    {
        foreach (range(1, 9) as $n) {
            $this->sharedPlace($this->asha, "Old Well {$n}", $this->moved(self::HERE, 300 + $n * 50), [], 'public', 0);
        }

        // Her 10th, from a parallel request, lands while this one waits.
        $this->whenPersonLocked(
            $this->asha,
            fn () => $this->sharedPlace($this->asha, 'Old Well 10', $this->moved(self::HERE, 1000), [], 'public', 0)
        );

        $this->refusedWith('daily_limit', $this->submitPlace($this->asha));
        $this->assertSame(0, Site::where('name', 'Raut Wadi Bus Stop')->count());
        $this->assertSame([], Storage::allFiles(), 'the photo sent with it is not kept');
    }

    public function test_confirmations_carried_over_by_a_merge_do_not_count_towards_the_cap(): void
    {
        foreach (range(1, 20) as $n) {
            $site  = $this->sharedPlace($this->vijay, "Spring {$n}", $this->moved(self::HERE, 300 + $n * 50), [$this->asha], 'public', 0);
            $block = $this->community($site);
            $block['confirmations'][0]['via'] = 'merge';
            $site->forceFill(['meta_data' => ['community' => $block]])->save();
        }
        $target = $this->sharedPlace($this->meera, 'Raut Wadi Bus Stop');

        $this->assertApiSuccess($this->confirmPlace($this->asha, $target));
    }

    // ── Confirm ───────────────────────────────────────────────────────────

    public function test_a_traveller_standing_at_a_shared_place_confirms_it(): void
    {
        $place = $this->sharedPlace($this->vijay, 'Raut Wadi Bus Stop');

        $response = $this->assertApiSuccess($this->confirmPlace($this->asha, $place, $this->moved(self::HERE, 60), 20));

        $this->assertSame($place->id, $response->json('data.place.id'));
        $this->assertSame('confirmed', $response->json('data.place.role'));
        $this->assertSame(1, $response->json('data.place.confirmations'));
        $this->assertSame(0, $response->json('data.place.points'));
        $this->assertSame(50, $response->json('data.place.points_pending'));
        $this->assertSame([$this->asha->id], $this->community($place)['confirmer_ids']);
        $this->assertSame('pending', $place->fresh()->submission_status, 'auto-approval is off by default');
    }

    public function test_only_a_shared_place_waiting_for_review_can_be_confirmed(): void
    {
        $vendor   = $this->userWithRole('vendor');
        $listed   = $this->listedPlace('Malvan ST Stand', self::HERE);
        $business = $this->listedPlace('Sagar Stores', self::HERE, 'msrtc', 'pending', $vendor, false);
        $rejected = $this->sharedPlace($this->vijay, 'Old Jetty');
        $rejected->forceFill(['submission_status' => 'rejected'])->save();
        $approved = $this->sharedPlace($this->vijay, 'New Jetty');
        $approved->forceFill(['submission_status' => 'approved', 'status' => true])->save();

        foreach ([$listed, $business, $rejected, $approved, 999999] as $site) {
            $this->refusedWith('not_found', $this->confirmPlace($this->asha, $site));
        }
    }

    public function test_you_cannot_confirm_your_own_place(): void
    {
        $place = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop');

        $this->refusedWith('own_place', $this->confirmPlace($this->asha, $place));
    }

    public function test_you_confirm_a_place_once(): void
    {
        $place = $this->sharedPlace($this->vijay, 'Raut Wadi Bus Stop');

        $this->assertApiSuccess($this->confirmPlace($this->asha, $place));
        $this->refusedWith('already_confirmed', $this->confirmPlace($this->asha, $place));

        $this->assertSame([$this->asha->id], $this->community($place)['confirmer_ids']);
    }

    public function test_you_must_be_within_a_hundred_metres_to_confirm(): void
    {
        $place = $this->sharedPlace($this->vijay, 'Raut Wadi Bus Stop');

        $this->refusedWith('too_far', $this->confirmPlace($this->asha, $place, $this->moved(self::HERE, 110)));
        $this->assertApiSuccess($this->confirmPlace($this->asha, $place, $this->moved(self::HERE, 90)));
    }

    public function test_a_rough_fix_cannot_confirm(): void
    {
        $place = $this->sharedPlace($this->vijay, 'Raut Wadi Bus Stop');

        $this->refusedWith('inaccurate_location', $this->confirmPlace($this->asha, $place, self::HERE, 51));
    }

    public function test_a_guest_cannot_confirm(): void
    {
        $place = $this->sharedPlace($this->vijay, 'Raut Wadi Bus Stop');

        $this->refusedWith('sign_in_required', $this->confirmPlace($this->guest(), $place));
        $this->refusedWith('sign_in_required', $this->actingAs($this->guest(), 'api')->postJson('/api/v2/community/confirm'));
        $this->assertSame([], $this->community($place)['confirmer_ids']);
    }

    public function test_confirm_input_is_validated(): void
    {
        $this->assertApiFailure($this->actingAs($this->asha, 'api')->postJson('/api/v2/community/confirm', [
            'site_id' => 1, 'latitude' => self::HERE[0],
        ]), 422);
    }

    // ── Nearby ────────────────────────────────────────────────────────────

    public function test_nearby_lists_listed_places_and_shared_places_waiting_nearest_first(): void
    {
        $vendor = $this->userWithRole('vendor');

        $stop      = $this->listedPlace('Malvan ST Stand', $this->moved(self::HERE, 40));
        $others    = $this->sharedPlace($this->vijay, 'Raut Wadi Bus Stop', $this->moved(self::HERE, 10), [$this->meera]);
        $mine      = $this->sharedPlace($this->asha, 'Gaonkar Wadi', $this->moved(self::HERE, 20));
        $confirmed = $this->sharedPlace($this->meera, 'Kolamb Bridge', $this->moved(self::HERE, 30), [$this->asha]);
        // Never listed: a vendor's pending business, a rejected place, an unpublished one, a far one.
        $this->listedPlace('Sagar Stores', $this->moved(self::HERE, 5), 'msrtc', 'pending', $vendor, false);
        $this->listedPlace('Closed Hotel', $this->moved(self::HERE, 6), 'msrtc', 'approved', null, false);
        $rejected = $this->sharedPlace($this->vijay, 'Bad Pin', $this->moved(self::HERE, 7));
        $rejected->forceFill(['submission_status' => 'rejected'])->save();
        $this->listedPlace('Tarkarli Beach', $this->moved(self::HERE, 150), 'beach');

        $places = $this->assertApiSuccess($this->actingAs($this->asha, 'api')->postJson('/api/v2/community/nearby', [
            'latitude' => self::HERE[0], 'longitude' => self::HERE[1],
        ]))->json('data.places');

        $this->assertSame([$others->id, $mine->id, $confirmed->id, $stop->id], array_column($places, 'id'));

        $this->assertSame([
            'id' => $others->id, 'name' => 'Raut Wadi Bus Stop', 'mr_name' => null, 'distance_m' => 10,
            'status' => 'pending', 'community' => true, 'can_confirm' => true, 'mine' => false,
            'already_confirmed' => false, 'confirmations' => 1,
            'categories' => [['code' => 'msrtc', 'name' => 'Bus Stop', 'mr_name' => 'बस थांबा']],
            'image' => $others->image,
        ], $places[0]);
        $this->assertNotNull($places[0]['image']);

        $this->assertTrue($places[1]['mine']);
        $this->assertFalse($places[1]['can_confirm'], 'not your own');
        $this->assertTrue($places[2]['already_confirmed']);
        $this->assertFalse($places[2]['can_confirm'], 'not twice');

        $this->assertSame('listed', $places[3]['status']);
        $this->assertFalse($places[3]['community']);
        $this->assertFalse($places[3]['can_confirm']);
        $this->assertSame(40, $places[3]['distance_m']);
    }

    public function test_a_business_never_passes_for_a_shared_place(): void
    {
        $vendor = $this->userWithRole('vendor');
        // However its meta_data came to name people to pay.
        $business = $this->listedPlace('Raut Wadi Stop', $this->moved(self::HERE, 5), 'msrtc', 'pending', $vendor, false);
        $business->forceFill(['meta_data' => ['community' => [
            'submitted_by' => $vendor->id, 'confirmer_ids' => [$this->vijay->id],
        ]]])->save();

        $places = $this->assertApiSuccess($this->actingAs($this->asha, 'api')->postJson('/api/v2/community/nearby', [
            'latitude' => self::HERE[0], 'longitude' => self::HERE[1],
        ]))->json('data.places');
        $this->assertSame([], $places, 'a vendor\'s pending business is never offered for confirming');

        $this->refusedWith('not_found', $this->confirmPlace($this->asha, $business));

        $response = $this->assertApiSuccess($this->submitPlace($this->asha));
        $this->assertSame('submitted', $response->json('data.outcome'), 'not confirmed into the business');
    }

    public function test_a_vendors_form_cannot_write_a_community_block(): void
    {
        $vendor = $this->userWithRole('vendor');
        $block  = ['submitted_by' => $vendor->id, 'confirmer_ids' => [$this->asha->id, $this->vijay->id]];
        $form   = [
            'name' => 'Sagar Resort', 'description' => 'A sea-facing resort in Malvan with AC rooms.',
            'categories' => [$this->kinds['restaurant']->id], 'parent_id' => $this->malvan->id,
            'latitude' => self::HERE[0], 'longitude' => self::HERE[1],
        ];

        $id = $this->assertApiSuccess($this->actingAs($vendor, 'api')->postJson('/api/v2/addSite', $form + [
            'meta_data' => ['community' => $block, 'note' => 'kept'],
        ]))->json('data.id');

        // meta_data is not a field the business form writes at all (see
        // Site::VENDOR_FIELDS), so nothing of what was sent is stored.
        $site = Site::findOrFail($id);
        $this->assertNull($site->meta_data);

        // Nor on an edit, as a JSON string, while also trying to drop the owner.
        $this->assertApiSuccess($this->actingAs($vendor, 'api')->postJson('/api/v2/updateMySubmission', [
            'id' => $id, 'user_id' => '', 'meta_data' => json_encode(['community' => $block]),
        ]));
        $site = $site->fresh();
        $this->assertSame($vendor->id, (int) $site->user_id);
        $this->assertArrayNotHasKey('community', CommunityMeta::all($site));

        // Nor through the website's first-time wizard.
        $newcomer = User::factory()->create();
        $this->assertApiSuccess($this->actingAs($newcomer, 'api')->withHeader('X-App-Source', 'web')
            ->postJson('/api/v2/vendorOnboard', $form + ['meta_data' => ['community' => $block]]));
        $this->assertNull(Site::where('user_id', $newcomer->id)->firstOrFail()->meta_data);
    }

    public function test_who_shared_and_confirmed_a_place_is_never_in_a_site_payload(): void
    {
        $place = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop', self::HERE, [$this->vijay]);
        // Anything else the place carries is still sent.
        $place->forceFill(['meta_data' => [
            'community' => $this->community($place), 'how_to_reach' => 'Walk up from the ST stand.',
        ]])->save();
        $bare = $this->sharedPlace($this->vijay, 'Gaonkar Wadi', $this->moved(self::HERE, 300));

        $getSite = fn (Site $site) => $this->assertApiSuccess(
            $this->actingAs($this->meera, 'api')->postJson('/api/v2/getSite', ['id' => $site->id])
        );

        // Until approved, getSite does not open a shared place at all (see
        // PublicSiteVisibilityTest); once it is live, the block stays out.
        foreach ([$place, $bare] as $site) {
            $site->forceFill(['submission_status' => 'approved', 'status' => true])->save();
        }

        $live = $getSite($place);
        $this->assertSame(['how_to_reach' => 'Walk up from the ST stand.'], $live->json('data.meta_data'));
        $this->assertNull($getSite($bare)->json('data.meta_data'));

        // In its kind's list.
        $list = $this->assertApiSuccess($this->actingAs($this->meera, 'api')->postJson('/api/v2/sites', [
            'apitype' => 'list', 'category' => 'msrtc',
        ]));
        $this->assertSame(
            ['how_to_reach' => 'Walk up from the ST stand.'],
            collect($list->json('data.data'))->firstWhere('id', $place->id)['meta_data']
        );

        foreach ([$live, $list] as $response) {
            foreach (['submitted_by', 'confirmer_ids', 'confirmations', 'accuracy_m'] as $key) {
                $this->assertStringNotContainsString("\"{$key}\"", $response->getContent());
            }
        }
    }

    public function test_nearby_returns_at_most_ten(): void
    {
        foreach (range(1, 12) as $n) {
            $this->listedPlace("Stop {$n}", $this->moved(self::HERE, $n * 5));
        }

        $places = $this->assertApiSuccess($this->actingAs($this->asha, 'api')->postJson('/api/v2/community/nearby', [
            'latitude' => self::HERE[0], 'longitude' => self::HERE[1],
        ]))->json('data.places');

        $this->assertCount(10, $places);
        $this->assertSame('Stop 1', $places[0]['name']);
    }

    public function test_a_guest_sees_nearby_places_but_cannot_confirm_them(): void
    {
        $this->sharedPlace($this->vijay, 'Raut Wadi Bus Stop');

        $places = $this->assertApiSuccess($this->actingAs($this->guest(), 'api')->postJson('/api/v2/community/nearby', [
            'latitude' => self::HERE[0], 'longitude' => self::HERE[1],
        ]))->json('data.places');

        $this->assertCount(1, $places);
        $this->assertFalse($places[0]['can_confirm']);
    }

    public function test_nearby_needs_a_position(): void
    {
        $this->assertApiFailure($this->actingAs($this->asha, 'api')->postJson('/api/v2/community/nearby'), 422);
    }

    // ── Mine ──────────────────────────────────────────────────────────────

    public function test_mine_lists_places_added_and_confirmed_newest_first(): void
    {
        $older = $this->sharedPlace($this->asha, 'Gaonkar Wadi', $this->moved(self::HERE, 300), [], 'public', 1, now()->subDays(3));
        $confirmedPlace = $this->sharedPlace($this->vijay, 'Kolamb Bridge', $this->moved(self::HERE, 600), [], 'public', 1, now()->subDays(5));
        $this->travelTo(now()->subDay());
        $this->assertApiSuccess($this->confirmPlace($this->asha, $confirmedPlace, $this->moved(self::HERE, 600)));
        $this->travelBack();
        $newest = $this->assertApiSuccess($this->submitPlace($this->asha))->json('data.place.id');
        // Someone else's place this person never touched.
        $this->sharedPlace($this->meera, 'Devbag Jetty', $this->moved(self::HERE, 900));

        $data = $this->assertApiSuccess($this->actingAs($this->asha, 'api')->postJson('/api/v2/community/mine'))->json('data');

        $this->assertSame([$newest, $confirmedPlace->id, $older->id], array_column($data['places'], 'id'));
        $this->assertSame(['added', 'confirmed', 'added'], array_column($data['places'], 'role'));
        $this->assertSame(0, $data['points_earned']);
        $this->assertSame(250 + 50 + 250, $data['points_pending']);
    }

    public function test_mine_lists_by_my_part_in_each_place_and_counts_every_pending_reward(): void
    {
        config(['community.mine_limit' => 2]);

        // Two places shared two days ago, which Asha confirmed then.
        foreach (['Kolamb Bridge', 'Devbag Jetty'] as $i => $name) {
            $this->sharedPlace($this->vijay, $name, $this->moved(self::HERE, 300 + $i * 300), [$this->asha], 'public', 0, now()->subDays(2));
        }
        // A place shared two months ago, which she confirms today.
        $old = $this->sharedPlace($this->meera, 'Gaonkar Wadi', self::HERE, [], 'public', 0, now()->subMonths(2));
        $this->assertApiSuccess($this->confirmPlace($this->asha, $old));

        $data = $this->assertApiSuccess($this->actingAs($this->asha, 'api')->postJson('/api/v2/community/mine'))->json('data');

        $this->assertCount(2, $data['places'], 'the newest mine_limit are listed');
        $this->assertSame($old->id, $data['places'][0]['id'], 'confirmed today, so first, however old the place');
        $this->assertSame(3 * 50, $data['points_pending'], 'every place waiting counts, listed or not');
    }

    public function test_mine_for_someone_who_has_shared_nothing(): void
    {
        $this->assertSame(
            ['places' => [], 'points_earned' => 0, 'points_pending' => 0],
            $this->assertApiSuccess($this->actingAs($this->asha, 'api')->postJson('/api/v2/community/mine'))->json('data')
        );
    }

    // ── Old rows ──────────────────────────────────────────────────────────

    public function test_old_rows_holding_meta_data_as_a_json_string_do_not_break_anything(): void
    {
        // How older imported rows hold meta_data: a JSON string inside the JSON column.
        foreach ([['Old Taluka', 'approved', 1, 8], ['Old Pending', 'pending', 0, 4]] as [$name, $status, $live, $north]) {
            [$lat, $lng] = $this->moved(self::HERE, $north);
            DB::table('sites')->insert([
                'name' => $name, 'mr_name' => $name, 'description' => '', 'mr_description' => '',
                'status' => $live, 'submission_status' => $status, 'latitude' => $lat, 'longitude' => $lng,
                'meta_data' => json_encode('{"type": "taluka", "coord": "approx"}'),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->assertIsString(Site::where('name', 'Old Taluka')->first()->meta_data, 'the shape this test is about');

        $places = $this->assertApiSuccess($this->actingAs($this->asha, 'api')->postJson('/api/v2/community/nearby', [
            'latitude' => self::HERE[0], 'longitude' => self::HERE[1],
        ]))->json('data.places');
        $this->assertSame(['Old Taluka'], array_column($places, 'name'), 'listed, and the old pending row is no community place');
        $this->assertFalse($places[0]['community']);

        $this->assertApiSuccess($this->submitPlace($this->asha));
        $this->assertApiSuccess($this->actingAs($this->asha, 'api')->postJson('/api/v2/community/mine'));
        $this->assertApiSuccess($this->actingAs($this->asha, 'api')->postJson('/api/v2/community/options'));
        $this->refusedWith('not_found', $this->confirmPlace($this->vijay, Site::where('name', 'Old Pending')->first()));
    }
}
