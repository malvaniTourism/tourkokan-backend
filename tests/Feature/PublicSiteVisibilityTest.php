<?php

namespace Tests\Feature;

use App\Models\Comment;
use App\Models\Site;
use App\Models\User;
use Tests\ApiTestCase;
use Tests\Feature\Concerns\SharesPlaces;

/**
 * The public single-site endpoints open only what is public.
 *
 * POST /api/v2/getSite returned any site by id — a business still under
 * review, one an admin rejected, a shared place nobody has checked — with its
 * exact position and its gallery, the unreviewed photos included. The public
 * gallery feed and a site's comments did the same. Now (Site::visibleTo):
 * approved and live for everyone, and the owner's own business in any state.
 */
class PublicSiteVisibilityTest extends ApiTestCase
{
    use SharesPlaces;

    private User $tourist;
    private User $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPlaces();

        $this->tourist = $this->member();
        $this->vendor  = $this->userWithRole('vendor');
    }

    private function business(string $status, bool $live): Site
    {
        $site = $this->listedPlace('Sagar Kinara', self::HERE, 'restaurant', $status, $this->vendor, $live);
        $site->gallery()->create([
            'title' => 'Dining room', 'path' => 'testing/sites/dining.jpg', 'is_url' => false, 'status' => true,
        ]);

        return $site;
    }

    private function getSite(User $as, int $id)
    {
        return $this->actingAs($as, 'api')->postJson('/api/v2/getSite', ['id' => $id]);
    }

    /** Refused exactly as an id that does not exist is — not even its existence is confirmed. */
    private function assertRefusedAsMissing($response): void
    {
        $missing = $this->getSite($this->tourist, 999999);

        $this->assertApiFailure($response);
        $this->assertSame($missing->json(), $response->json());
        $this->assertStringNotContainsString('Sagar Kinara', $response->getContent());
    }

    // ── getSite ──────────────────────────────────────────────────────────────

    public function test_an_approved_live_site_is_open_to_everyone(): void
    {
        $site = $this->business('approved', true);

        $response = $this->assertApiSuccess($this->getSite($this->tourist, $site->id));

        $this->assertSame($site->id, $response->json('data.id'));
        $this->assertCount(1, $response->json('data.gallery'));
    }

    public function test_a_pending_business_is_not_public(): void
    {
        $this->assertRefusedAsMissing($this->getSite($this->tourist, $this->business('pending', false)->id));
    }

    public function test_a_rejected_business_is_not_public(): void
    {
        $this->assertRefusedAsMissing($this->getSite($this->tourist, $this->business('rejected', false)->id));
    }

    public function test_an_approved_business_switched_off_is_not_public(): void
    {
        $this->assertRefusedAsMissing($this->getSite($this->tourist, $this->business('approved', false)->id));
    }

    public function test_the_owner_can_open_their_own_pending_and_rejected_business(): void
    {
        // The app's edit screen and My Submissions open a business this way.
        foreach (['pending', 'rejected'] as $status) {
            $site = $this->business($status, false);

            $response = $this->assertApiSuccess($this->getSite($this->vendor, $site->id));
            $this->assertSame($site->id, $response->json('data.id'));
        }
    }

    public function test_another_vendor_cannot_open_someone_elses_pending_business(): void
    {
        $rival = $this->userWithRole('vendor');

        $this->assertRefusedAsMissing($this->getSite($rival, $this->business('pending', false)->id));
    }

    public function test_a_pending_shared_place_is_not_public_even_to_its_contributor(): void
    {
        $place = $this->sharedPlace($this->tourist, 'Raut Wadi Bus Stop', self::HERE, [], 'public', 2);
        $place->forceFill(['name' => 'Sagar Kinara'])->save();

        // Its contributor follows it through community/mine, not getSite.
        $this->assertRefusedAsMissing($this->getSite($this->tourist, $place->id));
        $this->assertRefusedAsMissing($this->getSite($this->member(), $place->id));

        $place->forceFill(['submission_status' => 'approved', 'status' => true])->save();
        $this->assertApiSuccess($this->getSite($this->member(), $place->id));
    }

    public function test_a_towns_page_does_not_list_a_business_under_review(): void
    {
        $this->business('pending', false);
        $live = $this->business('approved', true);
        $live->forceFill(['name' => 'Malvan Khanaval'])->save();

        $response = $this->assertApiSuccess($this->getSite($this->tourist, $this->malvan->id));

        $children = collect($response->json('data.sites'))->pluck('name')->all();
        $this->assertSame(['Malvan Khanaval'], $children);
        $this->assertSame(1, $response->json('data.sites_count'));
    }

    // ── getGallery ───────────────────────────────────────────────────────────

    public function test_a_pending_sites_photos_are_not_in_the_public_gallery(): void
    {
        $pending = $this->sharedPlace($this->tourist, 'Raut Wadi Bus Stop');
        $live    = $this->business('approved', true);

        $feed = collect($this->assertApiSuccess(
            $this->actingAs($this->member(), 'api')->postJson('/api/v2/getGallery')
        )->json('data.data'));

        $this->assertContains('Dining room', $feed->pluck('title')->all());
        $this->assertNotContains($pending->id, $feed->pluck('galleryable_id')->all(), 'unreviewed photos stay out of the feed');

        // Nor by asking for that site by id.
        $this->assertApiFailure(
            $this->actingAs($this->member(), 'api')->postJson('/api/v2/getGallery', ['site_id' => $pending->id])
        );
        $this->assertApiSuccess(
            $this->actingAs($this->member(), 'api')->postJson('/api/v2/getGallery', ['site_id' => $live->id])
        );
    }

    public function test_the_owner_can_see_their_own_pending_business_photos_by_id(): void
    {
        $site = $this->business('pending', false);

        $titles = collect($this->assertApiSuccess(
            $this->actingAs($this->vendor, 'api')->postJson('/api/v2/getGallery', ['site_id' => $site->id])
        )->json('data.data'))->pluck('title')->all();

        $this->assertSame(['Dining room'], $titles);
    }

    // ── comments ─────────────────────────────────────────────────────────────

    public function test_a_pending_sites_comments_are_not_public(): void
    {
        $pending = $this->business('pending', false);
        $live    = $this->business('approved', true);

        foreach ([$pending, $live] as $site) {
            $site->comment()->create(['user_id' => $this->tourist->id, 'comment' => 'Lovely place', 'status' => true]);
        }

        $comments = fn (User $as, Site $site) => $this->actingAs($as, 'api')->postJson('/api/v2/comments', [
            'commentable_type' => 'Site', 'commentable_id' => $site->id,
        ]);

        $this->assertApiFailure($comments($this->member(), $pending), 400);
        $this->assertSame(1, $this->assertApiSuccess($comments($this->member(), $live))->json('data.total'));
        $this->assertApiSuccess($comments($this->vendor, $pending));
    }
}
