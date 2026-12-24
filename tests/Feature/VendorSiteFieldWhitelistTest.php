<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Site;
use App\Models\User;
use Tests\ApiTestCase;

/**
 * A vendor's business form writes only what the form fills in.
 *
 * addSite, updateMySubmission and the web's vendorOnboard passed
 * `$request->except([...])` straight into create()/update(), and review state
 * is fillable — so a vendor could send `submission_status=approved&status=1`
 * and be live without anyone looking. They now take an explicit whitelist
 * (Site::VENDOR_FIELDS); review state, verification, the owner and meta_data
 * stay the server's.
 */
class VendorSiteFieldWhitelistTest extends ApiTestCase
{
    private User $vendor;
    private Category $restaurant;
    private Site $malvan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vendor     = $this->userWithRole('vendor');
        $this->malvan     = $this->town('Malvan');
        $this->restaurant = Category::create([
            'name' => 'Restaurant', 'mr_name' => 'उपहारगृह', 'code' => 'restaurant', 'icon' => '', 'status' => true, 'is_business' => true,
        ]);
    }

    /** What the app's SubmitPlaceScreen and the website's business form send. */
    private function form(array $extra = []): array
    {
        return $extra + [
            'name'        => 'Sagar Kinara',
            'description' => 'Malvani thali and fresh catch, a minute from the jetty.',
            'categories'  => [$this->restaurant->id],
            'parent_id'   => $this->malvan->id,
            'latitude'    => 16.0612,
            'longitude'   => 73.4636,
            'tag_line'    => 'Fish thali since 1998',
            'phone'       => '9876543210',
        ];
    }

    /** Everything a vendor must not be able to set on their own business. */
    private function forged(User $someoneElse): array
    {
        return [
            'submission_status'   => 'approved',
            'status'              => 1,
            'is_primary'          => 1,
            'is_hot_place'        => 1,
            'verification_status' => 'verified',
            'verified_at'         => '2026-01-01 00:00:00',
            'rejection_reason'    => 'forged',
            'meta_data'           => ['note' => 'forged'],
            'user_id'             => $someoneElse->id,
            'bus_stop_type'       => 'Stop',
        ];
    }

    private function assertUnforged(Site $site, string $status = 'pending'): void
    {
        $this->assertSame($status, $site->submission_status, 'review state is the server\'s');
        $this->assertFalse((bool) $site->status, 'a business under review is not live');
        $this->assertFalse($site->is_primary, 'primary is set through setPrimarySite, on an approved site');
        $this->assertFalse((bool) $site->is_hot_place);
        $this->assertNotSame('verified', $site->verification_status);
        $this->assertNull($site->verified_at);
        $this->assertNull($site->rejection_reason);
        $this->assertNull($site->bus_stop_type);
        $this->assertArrayNotHasKey('note', (array) $site->meta_data);
        $this->assertSame($this->vendor->id, (int) $site->user_id, 'the owner is the caller');
    }

    private function update(array $body)
    {
        return $this->actingAs($this->vendor, 'api')->postJson('/api/v2/updateMySubmission', $body);
    }

    // ── addSite ──────────────────────────────────────────────────────────────

    public function test_a_vendor_cannot_submit_a_business_that_is_already_approved(): void
    {
        $id = $this->assertApiSuccess(
            $this->actingAs($this->vendor, 'api')->postJson('/api/v2/addSite', $this->form($this->forged(User::factory()->create())))
        )->json('data.id');

        $site = Site::findOrFail($id);
        $this->assertUnforged($site);
        $this->assertSame(0, Site::approved()->whereKey($id)->count());

        // What the form fills in is all kept.
        $this->assertSame('Sagar Kinara', $site->getRawOriginal('name'));
        $this->assertSame('Fish thali since 1998', $site->getRawOriginal('tag_line'));
        $this->assertSame('9876543210', $site->phone);
        $this->assertSame($this->malvan->id, (int) $site->parent_id);
    }

    // ── updateMySubmission ───────────────────────────────────────────────────

    public function test_a_vendor_cannot_approve_their_own_pending_business(): void
    {
        $id = $this->assertApiSuccess(
            $this->actingAs($this->vendor, 'api')->postJson('/api/v2/addSite', $this->form())
        )->json('data.id');

        $this->assertApiSuccess($this->update(['id' => $id] + $this->forged(User::factory()->create())));

        $this->assertUnforged(Site::findOrFail($id));
    }

    public function test_a_rejected_business_edited_goes_back_to_review_not_live(): void
    {
        $site = Site::create([
            'name' => 'Sagar Kinara', 'description' => 'Malvani thali and fresh catch.',
            'user_id' => $this->vendor->id, 'parent_id' => $this->malvan->id,
            'status' => false, 'submission_status' => 'rejected', 'rejection_reason' => 'Blurry photo',
            'latitude' => 16.0612, 'longitude' => 73.4636,
        ]);

        $this->assertApiSuccess($this->update(['id' => $site->id] + $this->forged(User::factory()->create())));

        $this->assertUnforged($site->fresh());
    }

    public function test_normal_edits_still_work(): void
    {
        $id = $this->assertApiSuccess(
            $this->actingAs($this->vendor, 'api')->postJson('/api/v2/addSite', $this->form())
        )->json('data.id');

        $this->assertApiSuccess($this->update([
            'id'          => $id,
            'name'        => 'Sagar Kinara Malvan',
            'description' => 'Malvani thali, fresh catch and sol kadhi by the jetty.',
            'tag_line'    => 'Since 1998',
            'whatsapp'    => '9876500000',
            'pin_code'    => '416606',
        ]));

        $site = Site::findOrFail($id);
        $this->assertSame('Sagar Kinara Malvan', $site->getRawOriginal('name'));
        $this->assertSame('Malvani thali, fresh catch and sol kadhi by the jetty.', $site->getRawOriginal('description'));
        $this->assertSame('Since 1998', $site->getRawOriginal('tag_line'));
        $this->assertSame('9876500000', $site->whatsapp);
        $this->assertSame('416606', (string) $site->pin_code);
        // Left out of the edit, so left as it was.
        $this->assertSame('9876543210', $site->phone);
        $this->assertSame('pending', $site->submission_status);
    }

    public function test_an_edit_of_an_approved_business_still_goes_back_for_review(): void
    {
        $site = Site::create([
            'name' => 'Sagar Kinara', 'description' => 'Malvani thali and fresh catch.',
            'user_id' => $this->vendor->id, 'parent_id' => $this->malvan->id,
            'status' => true, 'submission_status' => 'approved',
            'latitude' => 16.0612, 'longitude' => 73.4636,
        ]);

        // Even while asking to stay approved and live.
        $response = $this->assertApiSuccess($this->update([
            'id'                => $site->id,
            'tag_line'          => 'Now open for dinner',
            'submission_status' => 'approved',
            'status'            => 1,
        ]));

        $site = $site->fresh();
        $this->assertSame('Now open for dinner', $site->getRawOriginal('tag_line'));
        $this->assertSame('pending', $site->submission_status);
        $this->assertFalse((bool) $site->status);
        $this->assertSame('approved', data_get($site->meta_data, 'resubmission.previous_status'));
        $this->assertSame('Your place has been updated and sent for re-approval.', $response->json('message'));
    }

    // ── vendorOnboard (web) ──────────────────────────────────────────────────

    public function test_the_web_wizard_cannot_onboard_a_business_straight_to_live(): void
    {
        $newcomer = User::factory()->create();
        $this->vendor = $newcomer;

        $this->assertApiSuccess(
            $this->actingAs($newcomer, 'api')->withHeader('X-App-Source', 'web')
                ->postJson('/api/v2/vendorOnboard', $this->form($this->forged(User::factory()->create())))
        );

        $site = Site::where('user_id', $newcomer->id)->firstOrFail();
        $this->assertUnforged($site);
        $this->assertSame('Fish thali since 1998', $site->getRawOriginal('tag_line'));
    }
}
