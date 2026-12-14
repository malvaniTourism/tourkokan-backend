<?php

namespace Tests\Feature;

use App\Models\AdminMessage;
use App\Models\BonusTypes;
use App\Models\Site;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Community\CommunityReview;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\ApiTestCase;
use Tests\Feature\Concerns\SharesPlaces;

/**
 * Share your place — the admin's side: approve (which pays, once), reject
 * (which pays nothing), merge a duplicate, auto-approval, and what the
 * review screen is told. A vendor's business keeps its own approval path.
 */
class CommunityReviewTest extends ApiTestCase
{
    use SharesPlaces;

    private User $admin;
    private User $asha;
    private User $vijay;
    private User $meera;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPlaces();

        $this->admin = $this->userWithRole('admin');
        $this->asha  = $this->member();
        $this->vijay = $this->member();
        $this->meera = $this->member();
    }

    private function admin(string $endpoint, array $body = [])
    {
        return $this->actingAs($this->admin, 'api')->postJson("/admin/v2/{$endpoint}", $body);
    }

    private function approve(Site $site)
    {
        return $this->assertApiSuccess($this->admin('approveSite', ['id' => $site->id]));
    }

    /** @return array<int,int> user id => total paid for shared places */
    private function ledger(): array
    {
        $ids = BonusTypes::whereIn('code', ['place_contributed', 'place_confirmed'])->pluck('id');

        return Wallet::whereIn('bonus_id', $ids)->get()
            ->groupBy('user_id')
            ->map(fn ($rows) => (int) $rows->sum('amount'))
            ->sortKeys()
            ->all();
    }

    private function inbox(User $user, ?string $type = null)
    {
        return AdminMessage::where('user_id', $user->id)->when($type, fn ($q) => $q->where('type', $type))->get();
    }

    // ── Approve ───────────────────────────────────────────────────────────

    public function test_the_rewards_are_seeded_as_bonus_types(): void
    {
        $this->assertEquals(250, BonusTypes::where('code', 'place_contributed')->value('amount'));
        $this->assertEquals(50, BonusTypes::where('code', 'place_confirmed')->value('amount'));
    }

    public function test_approval_pays_the_contributor_and_every_confirmer_exactly_once(): void
    {
        $place = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop', self::HERE, [$this->vijay, $this->meera]);

        $this->approve($place);
        // A double click, or two admins at once.
        $this->approve($place);

        $this->assertSame([
            $this->asha->id  => 250,
            $this->vijay->id => 50,
            $this->meera->id => 50,
        ], $this->ledger());

        $rows = Wallet::orderBy('id')->get();
        $this->assertCount(3, $rows);
        $this->assertSame([
            "community:added:{$place->id}",
            "community:confirmed:{$place->id}",
            "community:confirmed:{$place->id}",
        ], $rows->pluck('description')->all());

        $site = $place->fresh();
        $this->assertSame('approved', $site->submission_status);
        $this->assertTrue((bool) $site->status);
        $this->assertNull($site->user_id);
        $this->assertNotNull($this->community($site)['rewarded_at']);

        // Told once each, in the right words, on the first approval only.
        $this->assertCount(1, $this->inbox($this->asha));
        $this->assertStringContainsString('you earned 250 points', $this->inbox($this->asha, 'community_place_approved')->first()->message);
        $this->assertCount(1, $this->inbox($this->vijay, 'community_place_confirmed'));
        $this->assertStringContainsString('which you confirmed', $this->inbox($this->vijay)->first()->message);
        $this->assertStringContainsString('you earned 50 points', $this->inbox($this->meera)->first()->message);
    }

    public function test_approving_a_shared_place_makes_nobody_a_vendor(): void
    {
        $place = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop');

        $this->approve($place);

        $this->assertFalse((bool) $place->fresh()->is_primary);
        $this->assertSame(0, Site::ownedBy($this->asha->id)->count());
        $this->assertCount(0, AdminMessage::where('type', 'site_approved')->get(), 'no vendor message');
    }

    public function test_the_amount_is_whatever_the_bonus_type_says_when_it_is_paid(): void
    {
        BonusTypes::where('code', 'place_contributed')->update(['amount' => 300]);
        $place = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop');

        $this->approve($place);

        $this->assertSame([$this->asha->id => 300], $this->ledger());
    }

    public function test_after_approval_mine_shows_the_points_paid(): void
    {
        $place = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop', self::HERE, [$this->vijay]);
        $this->approve($place);

        $mine = $this->assertApiSuccess($this->actingAs($this->asha, 'api')->postJson('/api/v2/community/mine'))->json('data');
        $this->assertSame(250, $mine['points_earned']);
        $this->assertSame(0, $mine['points_pending']);
        $this->assertSame('approved', $mine['places'][0]['status']);
        $this->assertSame(250, $mine['places'][0]['points']);
        $this->assertSame(0, $mine['places'][0]['points_pending']);

        $theirs = $this->assertApiSuccess($this->actingAs($this->vijay, 'api')->postJson('/api/v2/community/mine'))->json('data');
        $this->assertSame(50, $theirs['points_earned']);
        $this->assertSame('confirmed', $theirs['places'][0]['role']);
        $this->assertSame(50, $theirs['places'][0]['points']);
    }

    public function test_an_approved_place_is_listed_in_nearby(): void
    {
        $place = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop');
        $this->approve($place);

        $places = $this->assertApiSuccess($this->actingAs($this->vijay, 'api')->postJson('/api/v2/community/nearby', [
            'latitude' => self::HERE[0], 'longitude' => self::HERE[1],
        ]))->json('data.places');

        $this->assertSame('listed', $places[0]['status']);
        $this->assertTrue($places[0]['community']);
        $this->assertFalse($places[0]['can_confirm']);

        // And sharing it again is "already listed", not a new place.
        $this->assertSame('already_listed', $this->submitPlace($this->vijay)->json('data.reason'));
    }

    // ── Reject ────────────────────────────────────────────────────────────

    public function test_rejection_pays_nothing_and_tells_the_contributor_why(): void
    {
        $place = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop', self::HERE, [$this->vijay]);

        $this->assertApiSuccess($this->admin('rejectSite', ['id' => $place->id, 'rejection_reason' => 'The photo is of a shop.']));

        $this->assertSame([], $this->ledger());
        $this->assertSame('rejected', $place->fresh()->submission_status);
        $this->assertSame('The photo is of a shop.', $place->fresh()->rejection_reason);

        $message = $this->inbox($this->asha, 'community_place_rejected')->first();
        $this->assertNotNull($message);
        $this->assertStringContainsString('The photo is of a shop.', $message->message);
        $this->assertCount(0, AdminMessage::where('type', 'site_rejected')->get(), 'no vendor message');

        $mine = $this->assertApiSuccess($this->actingAs($this->asha, 'api')->postJson('/api/v2/community/mine'))->json('data');
        $this->assertSame('rejected', $mine['places'][0]['status']);
        $this->assertSame('The photo is of a shop.', $mine['places'][0]['rejection_reason']);
        $this->assertSame(0, $mine['points_pending']);
    }

    // ── Vendor path unchanged ─────────────────────────────────────────────

    public function test_a_vendors_business_is_still_approved_the_vendor_way(): void
    {
        $vendor   = $this->userWithRole('vendor');
        $business = $this->listedPlace('Sagar Resort', self::HERE, 'msrtc', 'pending', $vendor, false);

        $this->approve($business);

        $this->assertTrue((bool) $business->fresh()->is_primary, 'the first approved site is the primary business');
        $this->assertCount(1, $this->inbox($vendor, 'site_approved'));
        $this->assertSame(0, Wallet::count());

        $other = $this->listedPlace('Sagar Cafe', self::HERE, 'msrtc', 'pending', $vendor, false);
        $this->assertApiSuccess($this->admin('rejectSite', ['id' => $other->id, 'rejection_reason' => 'Duplicate']));
        $this->assertCount(1, $this->inbox($vendor, 'site_rejected'));
    }

    public function test_a_business_naming_people_to_pay_is_still_approved_the_vendor_way(): void
    {
        $vendor   = $this->userWithRole('vendor');
        $business = $this->listedPlace('Sagar Resort', self::HERE, 'msrtc', 'pending', $vendor, false);
        // However the block got there: a form, an import, an old bug.
        $business->forceFill(['meta_data' => ['community' => [
            'submitted_by' => $vendor->id, 'confirmer_ids' => [$this->asha->id, $this->vijay->id],
        ]]])->save();

        $rows = collect($this->assertApiSuccess($this->admin('pendingSites'))->json('data.data'))->keyBy('id');
        $this->assertArrayNotHasKey('community', $rows[$business->id], 'not reviewed as a shared place');

        $this->approve($business);

        $this->assertSame([], $this->ledger(), 'nobody it names is paid');
        $this->assertTrue((bool) $business->fresh()->is_primary);
        $this->assertCount(1, $this->inbox($vendor, 'site_approved'));
        $this->assertCount(0, AdminMessage::where('type', 'like', 'community_%')->get());

        $this->assertApiSuccess($this->admin('rejectSite', ['id' => $business->id, 'rejection_reason' => 'Closed']));
        $this->assertCount(1, $this->inbox($vendor, 'site_rejected'));
    }

    // ── Merge ─────────────────────────────────────────────────────────────

    public function test_merging_into_a_place_waiting_for_review_moves_its_people_and_photos(): void
    {
        $target    = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop', self::HERE, [$this->vijay], 'public', 2);
        $duplicate = $this->sharedPlace($this->meera, 'Raut Stop', $this->moved(self::HERE, 30), [$this->vijay, $this->asha], 'public', 3);

        $response = $this->assertApiSuccess($this->admin('mergeSite', ['site_id' => $duplicate->id, 'into_site_id' => $target->id]));
        $this->assertSame($duplicate->id, $response->json('data.site.id'));
        $this->assertSame($target->id, $response->json('data.into.id'));

        $source = $duplicate->fresh();
        $this->assertSame('rejected', $source->submission_status);
        $this->assertSame('Duplicate of Raut Wadi Bus Stop', $source->rejection_reason);
        $this->assertSame($target->id, $this->community($source)['merged_into']);

        // Meera (who shared the duplicate) now confirms the target. Vijay is
        // not added twice; Asha owns the target and is never her own confirmer.
        $block = $this->community($target);
        $this->assertSame([$this->vijay->id, $this->meera->id], $block['confirmer_ids']);
        $carried = collect($block['confirmations'])->firstWhere('user_id', $this->meera->id);
        $this->assertSame('merge', $carried['via']);
        $this->assertSame($duplicate->id, $carried['merged_from']);

        $this->assertSame(5, $target->gallery()->count(), 'the duplicate\'s photos joined');
        $this->assertSame(1, $target->gallery()->where('is_cover', true)->count(), 'one cover, the target\'s own');
        $this->assertSame(0, $source->gallery()->count());

        $this->assertStringContainsString('counted you as confirming', $this->inbox($this->meera, 'community_place_merged')->first()->message);
        $this->assertSame([], $this->ledger(), 'a merge pays nothing by itself');

        // Approval of the target pays the people the merge brought across.
        $this->approve($target);
        $this->assertSame([
            $this->asha->id  => 250,
            $this->vijay->id => 50,
            $this->meera->id => 50,
        ], $this->ledger());
    }

    public function test_merged_photos_stop_at_the_gallery_limit(): void
    {
        $target    = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop', self::HERE, [], 'public', 9);
        $duplicate = $this->sharedPlace($this->meera, 'Raut Stop', self::HERE, [], 'public', 3);

        $this->assertApiSuccess($this->admin('mergeSite', ['site_id' => $duplicate->id, 'into_site_id' => $target->id]));

        $this->assertSame(10, $target->gallery()->count());
        $this->assertSame(2, $duplicate->gallery()->count());

        // Its cover moved; it keeps a photo that stayed behind, so removing
        // the place it joined leaves it a picture.
        $image = $duplicate->fresh()->getRawOriginal('image');
        $this->assertContains($image, $duplicate->gallery()->pluck('path')->all());
        $this->assertSame(0, $target->gallery()->where('path', $image)->count());

        $this->assertApiSuccess($this->admin('deleteSite', ['id' => $target->id]));
        Storage::assertExists($image);
    }

    public function test_a_merged_duplicate_shares_no_photo_file_with_the_place_it_joined(): void
    {
        $target    = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop', self::HERE, [], 'public', 1);
        $duplicate = $this->sharedPlace($this->meera, 'Raut Stop', self::HERE, [], 'public', 2);
        $cover     = $duplicate->getRawOriginal('image');

        $this->assertApiSuccess($this->admin('mergeSite', ['site_id' => $duplicate->id, 'into_site_id' => $target->id]));

        $this->assertNull($duplicate->fresh()->getRawOriginal('image'), 'its cover went with its gallery');
        $this->assertSame(1, $target->gallery()->where('path', $cover)->count());

        // Clearing the duplicate away leaves the place it joined every photo.
        $this->assertApiSuccess($this->admin('deleteSite', ['id' => $duplicate->id]));

        $this->assertSame(3, $target->gallery()->count());
        foreach ($target->gallery()->pluck('path') as $path) {
            Storage::assertExists($path);
        }
    }

    public function test_a_duplicate_merged_into_another_place_cannot_be_approved(): void
    {
        $target    = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop', self::HERE, [$this->vijay]);
        $duplicate = $this->sharedPlace($this->meera, 'Raut Stop', $this->moved(self::HERE, 10));
        $this->assertApiSuccess($this->admin('mergeSite', ['site_id' => $duplicate->id, 'into_site_id' => $target->id]));

        // A stale review screen, a second admin, or a direct call.
        $response = $this->assertApiFailure($this->admin('approveSite', ['id' => $duplicate->id]), 422);
        $this->assertSame('merged', $response->json('data.reason'));

        $source = $duplicate->fresh();
        $this->assertSame('rejected', $source->submission_status);
        $this->assertFalse((bool) $source->status);
        $this->assertSame('Duplicate of Raut Wadi Bus Stop', $source->rejection_reason);
        $this->assertSame([], $this->ledger());
        $this->assertCount(0, $this->inbox($this->meera, 'community_place_approved'));

        // Meera is paid once: as a confirmer of the place it was merged into.
        $this->approve($target);
        $this->assertSame([
            $this->asha->id  => 250,
            $this->vijay->id => 50,
            $this->meera->id => 50,
        ], $this->ledger());
    }

    public function test_merging_into_a_listed_place_pays_nobody(): void
    {
        $listed    = $this->listedPlace('Malvan ST Stand', self::HERE);
        $duplicate = $this->sharedPlace($this->meera, 'ST Stand', self::HERE, [$this->vijay]);

        $this->assertApiSuccess($this->admin('mergeSite', ['site_id' => $duplicate->id, 'into_site_id' => $listed->id]));

        $this->assertSame('rejected', $duplicate->fresh()->submission_status);
        $this->assertSame('Duplicate of Malvan ST Stand', $duplicate->fresh()->rejection_reason);
        $this->assertNull($listed->fresh()->meta_data, 'the listed place is not touched');

        $this->assertStringContainsString('already on Tourkokan', $this->inbox($this->meera, 'community_place_merged')->first()->message);
        $this->assertCount(0, $this->inbox($this->vijay), 'only the person who shared the duplicate is told');
        $this->assertSame([], $this->ledger());

        $mine = $this->assertApiSuccess($this->actingAs($this->meera, 'api')->postJson('/api/v2/community/mine'))->json('data');
        $this->assertTrue($mine['places'][0]['merged']);
        $this->assertSame(0, $mine['points_pending']);
    }

    public function test_only_a_pending_shared_place_can_be_merged_into_a_live_or_pending_one(): void
    {
        $vendor   = $this->userWithRole('vendor');
        $business = $this->listedPlace('Sagar Stores', self::HERE, 'msrtc', 'pending', $vendor, false);
        $place    = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop');
        $other    = $this->sharedPlace($this->vijay, 'Raut Stop');
        $rejected = $this->sharedPlace($this->meera, 'Bad Pin');
        $rejected->forceFill(['submission_status' => 'rejected'])->save();
        $approved = $this->sharedPlace($this->meera, 'Gaonkar Wadi');
        $approved->forceFill(['submission_status' => 'approved', 'status' => true])->save();

        $refused = fn (int $from, int $into, string $reason) => $this->assertSame(
            $reason,
            $this->assertApiFailure($this->admin('mergeSite', ['site_id' => $from, 'into_site_id' => $into]), 422)->json('data.reason')
        );

        $refused($business->id, $place->id, 'not_pending_community');
        $refused($approved->id, $place->id, 'not_pending_community');
        $refused($place->id, $rejected->id, 'invalid_target');

        // Malformed: the same place twice, a missing one.
        $this->assertApiFailure($this->admin('mergeSite', ['site_id' => $place->id, 'into_site_id' => $place->id]), 422);
        $this->assertApiFailure($this->admin('mergeSite', ['site_id' => $place->id, 'into_site_id' => 999999]), 422);

        $this->assertSame('pending', $place->fresh()->submission_status);
        $this->assertNotNull($other);
    }

    public function test_merge_is_for_admins_only(): void
    {
        $place = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop');
        $other = $this->sharedPlace($this->vijay, 'Raut Stop');

        $this->actingAs($this->asha, 'api')
            ->postJson('/admin/v2/mergeSite', ['site_id' => $place->id, 'into_site_id' => $other->id])
            ->assertStatus(403);
    }

    // ── Auto-approval ─────────────────────────────────────────────────────

    public function test_auto_approval_when_enough_people_stand_behind_a_public_place(): void
    {
        config(['community.auto_approve_at' => 3]);

        $place = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop');

        $this->assertApiSuccess($this->confirmPlace($this->vijay, $place));
        $this->assertSame('pending', $place->fresh()->submission_status, 'two people are not enough');

        $response = $this->assertApiSuccess($this->confirmPlace($this->meera, $place));

        $this->assertSame('approved', $place->fresh()->submission_status);
        $this->assertTrue((bool) $place->fresh()->status);
        $this->assertSame('approved', $response->json('data.place.status'));
        $this->assertSame(50, $response->json('data.place.points'), 'the confirmer who tipped it over is paid at once');
        $this->assertSame([
            $this->asha->id  => 250,
            $this->vijay->id => 50,
            $this->meera->id => 50,
        ], $this->ledger());
    }

    public function test_private_property_is_never_auto_approved(): void
    {
        config(['community.auto_approve_at' => 2]);

        $place = $this->sharedPlace($this->asha, 'Gaonkar Orchard', self::HERE, [$this->vijay], 'private');

        $this->assertApiSuccess($this->confirmPlace($this->meera, $place));

        $this->assertSame('pending', $place->fresh()->submission_status);
        $this->assertSame([], $this->ledger());
    }

    public function test_auto_approval_does_not_overturn_a_rejection_made_meanwhile(): void
    {
        $place = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop', self::HERE, [$this->vijay, $this->meera]);
        // An admin's rejection lands between the confirmation that tipped
        // the place over and its approval.
        $this->assertApiSuccess($this->admin('rejectSite', ['id' => $place->id, 'rejection_reason' => 'Not a bus stop.']));

        $result = app(CommunityReview::class)->approve($place, auto: true);

        $this->assertFalse($result['ok']);
        $this->assertSame('not_pending', $result['reason']);
        $this->assertSame('rejected', $place->fresh()->submission_status);
        $this->assertSame('Not a bus stop.', $place->fresh()->rejection_reason);
        $this->assertSame([], $this->ledger());

        // An admin may still change their mind.
        $this->approve($place);
        $this->assertSame('approved', $place->fresh()->submission_status);
        $this->assertSame(250, $this->ledger()[$this->asha->id]);
    }

    public function test_auto_approval_is_off_by_default(): void
    {
        $this->assertSame(0, config('community.auto_approve_at'));

        $place = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop', self::HERE, [$this->vijay, $this->meera]);
        $this->assertApiSuccess($this->confirmPlace($this->member(), $place));

        $this->assertSame('pending', $place->fresh()->submission_status);
    }

    // ── The review screen ─────────────────────────────────────────────────

    public function test_submissions_carry_a_community_block_for_shared_places_only(): void
    {
        $vendor   = $this->userWithRole('vendor');
        $business = $this->listedPlace('Sagar Stores', $this->moved(self::HERE, 40), 'msrtc', 'pending', $vendor, false);
        $listed   = $this->listedPlace('Malvan ST Stand', $this->moved(self::HERE, 15));
        $gone     = $this->listedPlace('Old Stop', $this->moved(self::HERE, 5), 'msrtc', 'rejected', null, false);
        $this->listedPlace('Tarkarli Beach', $this->moved(self::HERE, 150), 'beach');

        $place = $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop', self::HERE, [$this->vijay], 'private', 2);
        $block = $this->community($place);
        $block['possible_duplicates'] = [$listed->id];
        $place->forceFill(['meta_data' => ['community' => $block]])->save();

        foreach (['pendingSites' => [], 'allSubmissions' => ['submission_status' => 'pending']] as $endpoint => $body) {
            $rows = collect($this->assertApiSuccess($this->admin($endpoint, $body))->json('data.data'))->keyBy('id');

            $community = $rows[$place->id]['community'];
            $this->assertSame(['id' => $this->asha->id, 'name' => $this->asha->name], $community['submitted_by']);
            $this->assertSame('private', $community['access']);
            $this->assertEquals(9.5, $community['accuracy_m']);
            $this->assertSame(1, $community['confirmations']);
            $this->assertSame([['id' => $this->vijay->id, 'name' => $this->vijay->name]], $community['confirmers']);
            $this->assertCount(2, $community['photos']);
            $this->assertStringContainsString("testing/sites/{$place->id}-0.jpg", $community['photos'][0]);
            $this->assertSame([
                ['id' => $listed->id, 'name' => 'Malvan ST Stand', 'distance_m' => 15, 'status' => 'approved'],
                ['id' => $business->id, 'name' => 'Sagar Stores', 'distance_m' => 40, 'status' => 'pending'],
            ], $community['nearby'], "{$endpoint}: rejected and far places are left out");
            $this->assertSame([$listed->id], $community['possible_duplicates']);
            $this->assertNull($community['merged_into']);

            $this->assertArrayNotHasKey('community', $rows[$business->id], 'a vendor business has no community block');
        }

        $this->assertNotNull($gone);
    }

    public function test_old_rows_with_meta_data_as_a_json_string_list_without_error(): void
    {
        DB::table('sites')->insert([
            'name' => 'Old Pending', 'mr_name' => 'Old Pending', 'description' => '', 'mr_description' => '',
            'status' => 0, 'submission_status' => 'pending', 'latitude' => self::HERE[0], 'longitude' => self::HERE[1],
            'meta_data' => json_encode('{"type": "taluka"}'), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->sharedPlace($this->asha, 'Raut Wadi Bus Stop');

        $rows = collect($this->assertApiSuccess($this->admin('pendingSites'))->json('data.data'))->keyBy('name');

        $this->assertArrayNotHasKey('community', $rows['Old Pending']);
        $this->assertSame('Old Pending', $rows['Raut Wadi Bus Stop']['community']['nearby'][0]['name']);

        // And approving it goes the old way, untouched by any of this.
        $this->approve(Site::where('name', 'Old Pending')->first());
        $this->assertSame([], $this->ledger());
    }
}
