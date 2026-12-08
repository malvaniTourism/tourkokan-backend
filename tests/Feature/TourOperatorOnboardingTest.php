<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Gallery;
use App\Models\Plan;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLead;
use App\Models\Roles;
use App\Models\Site;
use App\Models\User;
use App\Models\UserRoleRequest;
use Database\Seeders\BonusTypeSeeder;
use Database\Seeders\Demo\TourOperatorDemo;
use Database\Seeders\PlanSeeder;
use Database\Seeders\ProductCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\VendorCategorySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\ApiTestCase;

/**
 * Onboarding a tour operator, end to end, through the API only.
 *
 * The first test is the whole journey a real operator takes, in order:
 *
 *   sign up → verify OTP → add a mobile → ask to become a vendor → admin approves
 *   → register the business under Tour & Travel › Tour Operator
 *   → add tour packages (every attribute, price tiers, photos) → submit
 *   → admin approves the business, verifies its registration, approves and features packages
 *   → a traveller finds the packages, opens one, enquires
 *   → the operator sees the enquiry and the numbers
 *
 * It runs on the real seeded taxonomy (VendorCategorySeeder + ProductCategorySeeder) and
 * the operator in Database\Seeders\Demo\TourOperatorDemo — the same data
 * `php artisan demo:tour-operator` loads for looking at in the app.
 *
 * The tests after it take each rule on its own: every attribute's validation, who may list
 * a tour, the review cycle, the season window, plan limits and ownership.
 */
class TourOperatorOnboardingTest extends ApiTestCase
{
    private User $admin;

    private Category $tourOperator;

    private ProductCategory $tourPackage;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake();
        Carbon::setTestNow('2026-12-08 10:00:00');

        // One operator adding four packages with tiers and photos is well over the
        // 30-writes and 5-uploads per minute limits; those are tested elsewhere.
        $this->withoutMiddleware(ThrottleRequests::class);

        $this->seed([
            RoleSeeder::class,
            BonusTypeSeeder::class,
            PlanSeeder::class,
            ProductCategorySeeder::class,
            VendorCategorySeeder::class,
        ]);

        $this->admin        = $this->userWithRole('admin');
        $this->tourOperator = Category::where('code', 'tour_operator')->firstOrFail();
        $this->tourPackage  = ProductCategory::where('code', 'tour_package')->firstOrFail();
        // The town the operator picks in the form (and the demo command registers it in)
        $this->town(TourOperatorDemo::BUSINESS['town']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ═════════════════════════════════════════════════════════════════════════════
    //  The journey
    // ═════════════════════════════════════════════════════════════════════════════

    public function test_a_tour_operator_goes_from_sign_up_to_live_packages_a_traveller_can_enquire_about(): void
    {
        $owner    = TourOperatorDemo::OWNER;
        $business = TourOperatorDemo::BUSINESS;

        // ── 1. Sign up with an email ───────────────────────────────────────────────
        $registered = $this->assertApiSuccess($this->postJson('/api/v2/auth/register', [
            'name'                  => $owner['name'],
            'email'                 => $owner['email'],
            'password'              => $owner['password'],
            'password_confirmation' => $owner['password'],
        ]));

        $user = User::findByEmail($owner['email']);
        $this->assertNotNull($user, 'the account exists');
        $this->assertSame($owner['name'], $user->name);
        $this->assertFalse((bool) $user->isVerified, 'not verified until the OTP is entered');
        $this->assertTrue($user->hasRole('tourist'), 'everyone starts as a tourist');
        $this->assertFalse($user->hasRole('vendor'));
        $this->assertSame($user->id, $registered->json('data.user.id') ?? $registered->json('data.id'));

        // ── 2. Verify the OTP (the SMS/email itself is not sent in tests) ─────────
        $user->update(['otp' => User::hashOtp('482913'), 'otp_created_at' => now()]);

        $this->assertApiFailure($this->postJson('/api/v2/auth/verifyOtp', [
            'email' => $owner['email'], 'otp' => '000000',
        ]));

        $verified = $this->assertApiSuccess($this->postJson('/api/v2/auth/verifyOtp', [
            'email' => $owner['email'], 'otp' => '482913',
        ]));

        $token = $verified->json('data.access_token');
        $this->assertNotEmpty($token, 'verifying returns a JWT');
        $this->assertTrue((bool) $user->fresh()->isVerified);
        $this->assertNull($user->fresh()->getRawOriginal('otp'), 'the OTP is single-use');

        // From here the operator uses their own token, exactly as the app does.
        $this->withToken($token);

        $profile = $this->assertApiSuccess($this->postJson('/api/v2/user-profile'));
        $this->assertSame($user->id, $profile->json('data.id'));

        // ── 3. Not a vendor yet: every vendor endpoint is closed ─────────────────
        foreach (['addSite', 'mySites', 'myProducts', 'addProduct', 'myLeads', 'myUsageStats'] as $endpoint) {
            $this->assertApiFailure($this->postJson("/api/v2/{$endpoint}"), 403);
        }

        // ── 4. Ask to become a vendor — refused until the profile has a mobile ───
        $gated = $this->assertApiFailure($this->postJson('/api/v2/requestRole', [
            'role_code' => 'vendor', 'reason' => TourOperatorDemo::ROLE_REASON,
        ]), 403);
        $this->assertContains('mobile', $gated->json('data.missing_profile_fields'));

        $this->assertApiSuccess($this->postJson('/api/v2/updateProfile', ['mobile' => $owner['mobile']]));
        $this->assertSame($owner['mobile'], $user->fresh()->mobile);

        $requested = $this->assertApiSuccess($this->postJson('/api/v2/requestRole', [
            'role_code' => 'vendor', 'reason' => TourOperatorDemo::ROLE_REASON,
        ]));
        $this->assertSame('pending', $requested->json('data.status'));
        $this->assertSame('vendor', $requested->json('data.role.code'));

        // asking twice while one is pending is refused
        $this->assertApiFailure($this->postJson('/api/v2/requestRole', ['role_code' => 'vendor']), 422);

        $mine = $this->assertApiSuccess($this->getJson('/api/v2/myRoleRequests'));
        $this->assertSame('pending', $mine->json('data.data.0.status'));

        // ── 5. Admin sees the request and approves it ────────────────────────────
        $roleRequest = UserRoleRequest::where('user_id', $user->id)->firstOrFail();

        $queue = $this->assertApiSuccess(
            $this->actingAs($this->admin, 'api')->postJson('/admin/v2/userRoleRequests', ['status' => 'pending'])
        );
        $this->assertContains($roleRequest->id, array_column($queue->json('data.data'), 'id'));

        $this->assertApiSuccess($this->actingAs($this->admin, 'api')->postJson('/admin/v2/approveRoleRequest', [
            'id' => $roleRequest->id, 'admin_note' => 'Welcome aboard.',
        ]));

        $roleRequest->refresh();
        $this->assertSame('approved', $roleRequest->status);
        $this->assertSame($this->admin->id, $roleRequest->reviewed_by);
        $this->assertNotNull($roleRequest->reviewed_at);
        $this->assertTrue($user->fresh()->hasRole('vendor'));

        // ...which also starts the free plan
        $this->actingAs($user->fresh(), 'api');

        $subscription = $this->assertApiSuccess($this->postJson('/api/v2/mySubscription'));
        $this->assertSame('free', $subscription->json('data.plan.code'));
        $this->assertSame('active', $subscription->json('data.subscription.status'));

        // ── 6. Register the business ─────────────────────────────────────────────
        $picker = $this->assertApiSuccess($this->postJson('/api/v2/businessCategories'));
        $tourTravel = collect($picker->json('data'))->firstWhere('code', 'tour_travel');
        $this->assertNotNull($tourTravel, '"Tour & Travel" is offered when registering a business');
        $children = collect($tourTravel['sub_categories'] ?? $tourTravel['subCategories'] ?? []);
        $this->assertContains($this->tourOperator->id, $children->pluck('id')->all(), '"Tour Operator" sits under it');

        $siteResponse = $this->assertApiSuccess($this->postJson('/api/v2/addSite', [
            'name'         => $business['name'],
            'tag_line'     => $business['tag_line'],
            'categories'   => [$this->tourOperator->id],
            'parent_id'    => Site::towns()->where('name', $business['town'])->value('id'),
            'description'  => $business['description'],
            'latitude'     => $business['latitude'],
            'longitude'    => $business['longitude'],
            'pin_code'     => $business['pin_code'],
            'phone'        => $business['phone'],
            'whatsapp'     => $business['whatsapp'],
            'domain_name'  => $business['domain_name'],
            'social_media' => json_encode($business['social_media']),
            'reg_type'     => $business['reg_type'],
            'reg_number'   => $business['reg_number'],
            'consent'      => true,
        ]));

        $site = Site::where('user_id', $user->id)->firstOrFail();
        $this->assertSame($site->id, $siteResponse->json('data.id'));

        // every column the operator sent is stored as sent
        $this->assertSame($business['name'], $site->name);
        $this->assertSame($business['tag_line'], $site->tag_line);
        $this->assertSame($business['description'], $site->description);
        $this->assertSame($business['town'], $site->site->getRawOriginal('name'), 'in the town the operator picked');
        $this->assertEqualsWithDelta($business['latitude'], (float) $site->latitude, 0.000001);
        $this->assertEqualsWithDelta($business['longitude'], (float) $site->longitude, 0.000001);
        $this->assertSame($business['pin_code'], (string) $site->pin_code);
        $this->assertSame($business['phone'], $site->phone);
        $this->assertSame($business['whatsapp'], $site->whatsapp);
        $this->assertSame($business['domain_name'], $site->domain_name);
        $this->assertSame($business['reg_type'], $site->reg_type);
        $this->assertSame($business['reg_number'], $site->reg_number, 'stored encrypted, read back in full');
        $this->assertNotSame($business['reg_number'], $site->getRawOriginal('reg_number'), 'not stored in plain text');
        $this->assertSame('pending', $site->verification_status, 'a registration number puts it in the verification queue');
        $this->assertSame('pending', $site->submission_status);
        $this->assertFalse((bool) $site->status, 'not public yet');
        $this->assertEquals([$this->tourOperator->id], $site->categories()->pluck('categories.id')->all());
        $this->assertArrayNotHasKey('reg_number', $siteResponse->json('data'), 'the registration number never leaves the server');

        $mySites = $this->assertApiSuccess($this->postJson('/api/v2/mySites'));
        $mySite = collect($mySites->json('data.data') ?? $mySites->json('data'))->firstWhere('id', $site->id);
        $this->assertNotNull($mySite, 'the business is in "my businesses"');
        $this->assertSame('pending', $mySite['submission_status']);

        // ── 7. What may a tour operator sell, and what does the form look like ───
        $allowed = $this->assertApiSuccess($this->postJson('/api/v2/allowedProductCategories', ['site_id' => $site->id]));
        $allowedCodes = array_column($allowed->json('data'), 'code');
        $this->assertContains('tour_package', $allowedCodes);
        $this->assertContains('guide_service', $allowedCodes);

        $schema = $this->assertApiSuccess($this->postJson('/api/v2/categoryAttributeSchema', [
            'product_category_id' => $this->tourPackage->id,
        ]))->json('data.attribute_schema');

        $this->assertSame(
            ['days', 'nights', 'start_point', 'pickup_points', 'departs', 'min_group_size', 'group_size', 'includes',
             'itinerary', 'inclusions', 'exclusions', 'languages', 'difficulty', 'things_to_carry', 'cancellation_policy'],
            array_keys($schema),
            'the form renders these fields, in this order'
        );
        foreach ($schema as $key => $field) {
            $this->assertNotEmpty($field['label'], "{$key} has a label");
            $this->assertNotEmpty($field['mr_label'] ?? null, "{$key} has a Marathi label");
        }
        $this->assertSame('list', $schema['itinerary']['type']);
        $this->assertTrue($schema['days']['required']);

        // ── 8. Add every package: a draft, its price tiers, its photos ───────────
        $packageIds = [];

        foreach (TourOperatorDemo::PACKAGES as $i => $package) {
            $added = $this->assertApiSuccess($this->postJson('/api/v2/addProduct', $this->productPayload($site, $package)));

            $product = Product::findOrFail($added->json('data.id'));
            $packageIds[] = $product->id;

            $this->assertProductStoredAsSent($product, $package);
            $this->assertSame('draft', $product->status, 'a new package is a draft');
            $this->assertSame($site->id, $product->site_id);
            $this->assertSame($this->tourPackage->id, $product->product_category_id);
            $this->assertSame('INR', $product->currency);
            $this->assertSame('enquiry', $product->fulfilment_type, 'tours are enquiry-only until booking exists');
            $this->assertFalse((bool) $product->is_bookable);
            $this->assertFalse((bool) $product->is_featured);
            $this->assertSame(0, (int) $product->views_count);
            $this->assertSame(0, (int) $product->leads_count);

            // the implicit "Standard" tier becomes the first real tier
            $standard = $product->variants()->sole();
            $this->assertSame('Standard', $standard->name);
            $this->assertTrue((bool) $standard->is_default);

            foreach ($package['variants'] as $sort => $tier) {
                $this->assertApiSuccess($this->postJson('/api/v2/saveProductVariant', array_filter([
                    'id'         => $product->id,
                    'variant_id' => $sort === 0 ? $standard->id : null,
                    'name'       => $tier['name'],
                    'price'      => $tier['price'],
                    'sale_price' => $tier['sale_price'] ?? null,
                    'is_default' => ($tier['is_default'] ?? false) ? 'true' : null, // multipart sends strings
                    'sort_order' => $sort,
                ], fn ($v) => $v !== null)));
            }

            $tiers = $product->variants()->orderBy('sort_order')->get();
            $this->assertSame(array_column($package['variants'], 'name'), $tiers->pluck('name')->all());
            $this->assertSame(1, $tiers->where('is_default', true)->count(), 'exactly one default tier');
            $this->assertSame($package['variants'][0]['name'], $tiers->firstWhere('is_default', true)->name);

            // photos: the first becomes the cover
            foreach (['cover', 'second'] as $n) {
                $this->assertApiSuccess($this->post('/api/v2/uploadProductMedia', [
                    'id'    => $product->id,
                    'image' => UploadedFile::fake()->image("{$n}.jpg", 1440, 1080),
                    'title' => "{$package['name']} — {$n}",
                ]));
            }
            $photos = $product->gallery()->orderBy('sort_order')->get();
            $this->assertCount(2, $photos);
            $this->assertSame([1, 0], $photos->pluck('is_cover')->map(fn ($c) => (int) $c)->all());
            Storage::assertExists($photos->first()->path);

            // ...and the operator can choose another cover and reorder
            if ($i === 0) {
                $this->assertApiSuccess($this->postJson('/api/v2/setProductCover', ['id' => $product->id, 'media_id' => $photos[1]->id]));
                $this->assertApiSuccess($this->postJson('/api/v2/reorderProductMedia', [
                    'id' => $product->id, 'media_ids' => [$photos[1]->id, $photos[0]->id],
                ]));
                $this->assertSame($photos[1]->id, $product->gallery()->where('is_cover', true)->value('id'));
                $this->assertSame($photos[1]->id, $product->gallery()->orderBy('sort_order')->value('id'));
            }

            $this->assertApiSuccess($this->postJson('/api/v2/submitProductForReview', ['id' => $product->id]));
            $this->assertSame('pending', $product->fresh()->status);
        }

        $mine = $this->assertApiSuccess($this->postJson('/api/v2/myProducts'));
        $this->assertEqualsCanonicalizing($packageIds, array_column($mine->json('data.data'), 'id'));

        $this->assertSame(0, Product::live()->count(), 'nothing is public while the business is pending');

        // ── 9. Admin: a package cannot go live before its business ───────────────
        $this->actingAs($this->admin, 'api');

        $pending = $this->assertApiSuccess($this->postJson('/admin/v2/pendingProducts'));
        $this->assertEqualsCanonicalizing($packageIds, array_column($pending->json('data.data'), 'id'));

        $this->assertApiFailure($this->postJson('/admin/v2/approveProduct', ['id' => $packageIds[0]]), 422);

        $review = $this->assertApiSuccess($this->postJson('/admin/v2/getProductAdmin', ['id' => $packageIds[0]]));
        $this->assertSameAttributes(TourOperatorDemo::PACKAGES[0]['attributes'], $review->json('data.attributes'));
        $this->assertSame('list', $review->json('data.product_category.attribute_schema.itinerary.type'));

        // the business: approve the listing, then verify the registration
        $this->assertApiSuccess($this->postJson('/admin/v2/pendingSites'));
        $this->assertApiSuccess($this->postJson('/admin/v2/approveSite', ['id' => $site->id]));

        $verificationQueue = $this->assertApiSuccess($this->postJson('/admin/v2/pendingVerifications'));
        $this->assertContains($site->id, array_column($verificationQueue->json('data.data'), 'id'));
        $this->assertApiSuccess($this->postJson('/admin/v2/verifySiteRegistration', ['id' => $site->id, 'decision' => 'verified']));

        $site->refresh();
        $this->assertSame('approved', $site->submission_status);
        $this->assertTrue((bool) $site->status);
        $this->assertTrue((bool) $site->is_primary, 'the first approved business is the primary one');
        $this->assertSame('verified', $site->verification_status);
        $this->assertNotNull($site->verified_at);

        foreach ($packageIds as $id) {
            $this->assertApiSuccess($this->postJson('/admin/v2/approveProduct', ['id' => $id]));
            $this->assertSame('approved', Product::find($id)->status);
        }

        $this->assertApiSuccess($this->postJson('/admin/v2/featureProduct', ['id' => $packageIds[0], 'is_featured' => true]));

        $vendorRow = collect($this->assertApiSuccess($this->postJson('/admin/v2/getVendor', ['id' => $user->id]))->json('data'));
        $this->assertNotEmpty($vendorRow);

        // ── 10. A traveller finds the packages ───────────────────────────────────
        $traveller = $this->userWithRole('tourist');
        $this->actingAs($traveller, 'api');

        $list = $this->assertApiSuccess($this->postJson('/api/v2/listProducts', ['category_code' => 'tour_package']));
        $rows = collect($list->json('data.data'));
        $this->assertEqualsCanonicalizing($packageIds, $rows->pluck('id')->all(), 'all four packages are public');

        $first = $rows->firstWhere('id', $packageIds[0]);
        $this->assertSame(2, $first['attributes']['days'], 'a card can show 2D / 1N without opening the package');
        $this->assertSame(1, $first['attributes']['nights']);
        $this->assertSame('per_person', $first['unit']);
        $this->assertTrue((bool) $first['is_featured']);
        $this->assertEquals(4499, $first['default_variant']['price']);
        $this->assertEquals(3999, $first['default_variant']['sale_price']);
        $this->assertNotNull($first['cover']);
        $this->assertSame('tour_package', $first['product_category']['code']);
        $this->assertSame($business['whatsapp'], $first['site']['whatsapp']);

        // the browse tabs and filters find them too
        $experiences = $this->assertApiSuccess($this->postJson('/api/v2/listProducts', ['group' => 'experience']));
        $this->assertEqualsCanonicalizing($packageIds, array_column($experiences->json('data.data'), 'id'));

        $search = $this->assertApiSuccess($this->postJson('/api/v2/listProducts', ['search' => 'Sindhudurg']));
        $this->assertContains($packageIds[0], array_column($search->json('data.data'), 'id'));

        $cheapFirst = $this->assertApiSuccess($this->postJson('/api/v2/listProducts', [
            'category_code' => 'tour_package', 'sort' => 'price_asc',
        ]));
        $this->assertSame($packageIds[3], $cheapFirst->json('data.data.0.id'), 'the ₹1,499 day tour is the cheapest');

        $underTwoThousand = $this->assertApiSuccess($this->postJson('/api/v2/listProducts', [
            'category_code' => 'tour_package', 'max_price' => 2000,
        ]));
        $this->assertSame([$packageIds[3]], array_column($underTwoThousand->json('data.data'), 'id'));

        $featured = $this->assertApiSuccess($this->postJson('/api/v2/featuredProducts'));
        $this->assertContains($packageIds[0], array_column($featured->json('data.data') ?? $featured->json('data'), 'id'));

        $bySite = $this->assertApiSuccess($this->postJson('/api/v2/productsBySite', ['site_id' => $site->id]));
        $this->assertEqualsCanonicalizing($packageIds, array_column($bySite->json('data.data') ?? $bySite->json('data'), 'id'));

        // ── 11. ...opens one, and sees everything the operator entered ───────────
        $detail = $this->assertApiSuccess($this->postJson('/api/v2/productDetail', ['id' => $packageIds[0]]))->json('data');
        $package = TourOperatorDemo::PACKAGES[0];

        $this->assertSame($package['name'], $detail['name']);
        $this->assertSame($package['mr_name'], $detail['mr_name']);
        $this->assertSame($package['description'], $detail['description']);
        $this->assertSame($package['mr_description'], $detail['mr_description']);
        $this->assertSameAttributes($package['attributes'], $detail['attributes']);
        $this->assertSame('per_person', $detail['unit']);
        $this->assertEquals(3999, $detail['price'], 'the price shown is the default tier\'s sale price');
        $this->assertStringStartsWith($package['available_from'], $detail['available_from']);
        $this->assertStringStartsWith($package['available_to'], $detail['available_to']);
        $this->assertSame(
            array_column($package['variants'], 'name'),
            array_column(collect($detail['variants'])->sortBy('sort_order')->values()->all(), 'name'),
            'every price tier'
        );
        $this->assertCount(2, $detail['gallery']);
        $this->assertSame('list', $detail['product_category']['attribute_schema']['itinerary']['type'], 'labels for every field');
        $this->assertSame('Pickup points', $detail['product_category']['attribute_schema']['pickup_points']['label']);
        $this->assertSame($user->id, $detail['site']['user_id'], 'the app can open the operator\'s profile');
        $this->assertSame('verified', $detail['site']['verification_status']);

        $bySlug = $this->assertApiSuccess($this->postJson('/api/v2/productDetail', ['slug' => $detail['slug']]));
        $this->assertSame($packageIds[0], $bySlug->json('data.id'));

        // the operator's public profile and the directory
        $vendor = $this->assertApiSuccess($this->postJson('/api/v2/vendorProfile', ['id' => $user->id]))->json('data');
        $this->assertSame($business['name'], $vendor['vendor']['business_name']);
        $this->assertTrue((bool) $vendor['vendor']['verified_business']);
        $this->assertEqualsCanonicalizing($packageIds, array_column($vendor['products']['data'], 'id'));

        $directory = $this->assertApiSuccess($this->postJson('/api/v2/listVendors', ['category_code' => 'tour_operator']));
        $this->assertContains($user->id, array_column($directory->json('data.data'), 'id'));

        // ── 12. ...and enquires ──────────────────────────────────────────────────
        $this->assertApiSuccess($this->postJson('/api/v2/recordProductView', ['id' => $packageIds[0], 'platform' => 'android']));
        $lead = $this->assertApiSuccess($this->postJson('/api/v2/recordProductLead', [
            'id'        => $packageIds[0],
            'lead_type' => 'enquiry',
            'message'   => 'Two adults and a child, 20–21 December. Is the homestay sea-facing?',
            'platform'  => 'android',
        ]));
        $this->assertApiSuccess($this->postJson('/api/v2/recordProductLead', ['id' => $packageIds[0], 'lead_type' => 'whatsapp']));

        $product = Product::find($packageIds[0]);
        $this->assertSame(1, (int) $product->views_count);
        $this->assertSame(2, (int) $product->leads_count);

        $enquiries = $this->assertApiSuccess($this->postJson('/api/v2/myEnquiries'));
        $this->assertContains($packageIds[0], array_column($enquiries->json('data.data'), 'product_id'));

        // ── 13. The operator sees the enquiry and the numbers ────────────────────
        $this->actingAs($user->fresh(), 'api');

        $leads = $this->assertApiSuccess($this->postJson('/api/v2/myLeads'));
        $enquiry = collect($leads->json('data.data'))->firstWhere('id', $lead->json('data.id'));
        $this->assertSame('enquiry', $enquiry['lead_type']);
        $this->assertSame('Two adults and a child, 20–21 December. Is the homestay sea-facing?', $enquiry['message']);
        $this->assertSame($traveller->id, $enquiry['user']['id']);

        $this->assertApiSuccess($this->postJson('/api/v2/markLeadRead', ['id' => $lead->json('data.id')]));
        $this->assertTrue((bool) ProductLead::find($lead->json('data.id'))->is_read);

        $stats = $this->assertApiSuccess($this->postJson('/api/v2/myUsageStats'))->json('data');
        $this->assertSame(4, $stats['listings']['total']);
        $this->assertSame(4, $stats['listings']['live']);
        $this->assertSame(1, $stats['views']['total'], 'today\'s view counts before the nightly roll-up');
        $this->assertSame(2, $stats['leads']['total']);
        $this->assertSame(1, $stats['leads']['enquiry']);
        $this->assertSame(1, $stats['leads']['whatsapp']);
        $this->assertEquals(200, $stats['conversion_rate'], 'two leads from one view');

        $analytics = $this->assertApiSuccess($this->postJson('/api/v2/productAnalytics', ['id' => $packageIds[0]]))->json('data');
        $this->assertEquals(1, $analytics['leads_by_type']['enquiry'] ?? null);
        $this->assertEquals(1, $analytics['leads_by_type']['whatsapp'] ?? null);

        $usage = $this->assertApiSuccess($this->postJson('/api/v2/mySubscription'))->json('data.usage');
        $this->assertNotEmpty($usage);
    }

    // ═════════════════════════════════════════════════════════════════════════════
    //  Every tour attribute, on its own
    // ═════════════════════════════════════════════════════════════════════════════

    public function test_a_draft_may_be_half_filled_but_cannot_be_submitted_without_the_required_days(): void
    {
        [$vendor, $site] = $this->operatorWithLiveBusiness();

        $draft = $this->assertApiSuccess($this->actingAs($vendor, 'api')->postJson('/api/v2/addProduct', [
            'site_id' => $site->id, 'product_category_id' => $this->tourPackage->id,
            'name' => 'Half-written tour', 'base_price' => 2000,
            'attributes' => ['start_point' => 'Malvan'],
        ]));

        $id = $draft->json('data.id');

        $refused = $this->assertApiFailure($this->postJson('/api/v2/submitProductForReview', ['id' => $id]), 422);
        $this->assertStringContainsString('Days', json_encode($refused->json('message')));

        $this->assertApiSuccess($this->postJson('/api/v2/updateProduct', ['id' => $id, 'attributes' => ['days' => 1, 'start_point' => 'Malvan']]));
        $this->assertApiSuccess($this->postJson('/api/v2/submitProductForReview', ['id' => $id]));
    }

    /**
     * @dataProvider invalidAttributes
     */
    public function test_each_tour_attribute_is_validated(array $attributes, string $field): void
    {
        [$vendor, $site] = $this->operatorWithLiveBusiness();

        $response = $this->assertApiFailure($this->actingAs($vendor, 'api')->postJson('/api/v2/addProduct', [
            'site_id' => $site->id, 'product_category_id' => $this->tourPackage->id,
            'name' => 'Edge case tour', 'base_price' => 2000,
            'attributes' => $attributes + ['days' => 2], // the case's own value wins
        ]), 422);

        $errors = json_encode($response->json('message'));
        $this->assertStringContainsString($field, $errors, "the error names {$field}");
        $this->assertSame(0, Product::count(), 'nothing is saved');
    }

    public static function invalidAttributes(): array
    {
        return [
            'zero days'                 => [['days' => 0], 'attributes.days'],
            'more than 30 days'         => [['days' => 31], 'attributes.days'],
            'days as words'             => [['days' => 'two'], 'attributes.days'],
            'negative nights'           => [['nights' => -1], 'attributes.nights'],
            'group of zero'             => [['group_size' => 0], 'attributes.group_size'],
            'min group over 100'        => [['min_group_size' => 101], 'attributes.min_group_size'],
            'start point too long'      => [['start_point' => str_repeat('x', 151)], 'attributes.start_point'],
            'unknown include'           => [['includes' => ['Helicopter']], 'attributes.includes'],
            'include in the wrong case' => [['includes' => ['transport']], 'attributes.includes'],
            'unknown departure day'     => [['departs' => ['Funday']], 'attributes.departs'],
            'unknown language'          => [['languages' => ['French']], 'attributes.languages'],
            'unknown difficulty'        => [['difficulty' => 'Extreme'], 'attributes.difficulty'],
            'itinerary over 30 days'    => [['itinerary' => array_fill(0, 31, 'A day')], 'attributes.itinerary'],
            'itinerary line too long'   => [['itinerary' => [str_repeat('x', 1001)]], 'attributes.itinerary'],
            'eleven pickup points'      => [['pickup_points' => array_fill(0, 11, 'Stop')], 'attributes.pickup_points'],
            'inclusion not text'        => [['inclusions' => [['nested' => true]]], 'attributes.inclusions'],
            'policy over 2000'          => [['cancellation_policy' => str_repeat('x', 2001)], 'attributes.cancellation_policy'],
            'unknown key'               => [['seats_left' => 4], 'seats_left'],
        ];
    }

    public function test_lists_accept_json_strings_and_one_line_per_entry_from_a_multipart_form(): void
    {
        [$vendor, $site] = $this->operatorWithLiveBusiness();

        $response = $this->assertApiSuccess($this->actingAs($vendor, 'api')->post('/api/v2/addProduct', [
            'site_id' => $site->id, 'product_category_id' => $this->tourPackage->id,
            'name' => 'Multipart tour', 'base_price' => '2500', 'unit' => 'per_person',
            'price_includes_tax' => 'true',
            // the app sends attributes as one JSON string; lists inside it may be arrays or text
            'attributes' => json_encode([
                'days'          => '2',
                'includes'      => '["Transport","Meals"]',
                'itinerary'     => "Day 1 — Fort\r\n\r\nDay 2 — Beach\n",
                'pickup_points' => '["Malvan","  Kudal  "]',
            ]),
        ]));

        $product = Product::find($response->json('data.id'));
        $attributes = $product->getAttribute('attributes');

        $this->assertSame(2, $attributes['days']);
        $this->assertSame(['Transport', 'Meals'], $attributes['includes']);
        $this->assertSame(['Day 1 — Fort', 'Day 2 — Beach'], $attributes['itinerary'], 'blank lines dropped');
        $this->assertSame(['Malvan', 'Kudal'], $attributes['pickup_points'], 'trimmed');
        $this->assertTrue((bool) $product->price_includes_tax);
    }

    public function test_an_itinerary_saved_as_text_before_lists_existed_is_read_as_lines(): void
    {
        [$vendor, $site] = $this->operatorWithLiveBusiness();
        $product = $this->tour($site, ['attributes' => ['days' => 2]]);

        // the old app sent one textarea
        $this->assertApiSuccess($this->actingAs($vendor, 'api')->postJson('/api/v2/updateProduct', [
            'id' => $product->id, 'attributes' => ['days' => 2, 'itinerary' => "Day 1: Sindhudurg fort\nDay 2: Tarkarli"],
        ]));

        $this->assertSame(['Day 1: Sindhudurg fort', 'Day 2: Tarkarli'], $product->fresh()->getAttribute('attributes')['itinerary']);
    }

    // ═════════════════════════════════════════════════════════════════════════════
    //  Who may list a tour
    // ═════════════════════════════════════════════════════════════════════════════

    public function test_only_tour_and_travel_businesses_that_sell_tours_may_list_one(): void
    {
        $may    = ['tour_operator', 'travel_agency', 'tour_guide'];
        $mayNot = ['taxi_service', 'boat_operator', 'vehicle_rental'];

        foreach (array_merge($may, $mayNot) as $code) {
            [$vendor, $site] = $this->operatorWithLiveBusiness(Category::where('code', $code)->firstOrFail());

            $response = $this->actingAs($vendor, 'api')->postJson('/api/v2/addProduct', [
                'site_id' => $site->id, 'product_category_id' => $this->tourPackage->id,
                'name' => "A tour by a {$code}", 'base_price' => 1000, 'attributes' => ['days' => 1],
            ]);

            in_array($code, $may, true)
                ? $this->assertApiSuccess($response)
                : $this->assertApiFailure($response, 422);
        }
    }

    public function test_one_operator_cannot_see_or_change_anothers_packages(): void
    {
        [$owner, $site] = $this->operatorWithLiveBusiness();
        [$rival]        = $this->operatorWithLiveBusiness();
        $product        = $this->tour($site);
        $variant        = $product->variants()->first();

        $this->actingAs($rival, 'api');

        $this->assertApiFailure($this->postJson('/api/v2/getProduct', ['id' => $product->id]), 404);
        $this->assertApiFailure($this->postJson('/api/v2/updateProduct', ['id' => $product->id, 'name' => 'Hijacked']), 404);
        $this->assertApiFailure($this->postJson('/api/v2/saveProductVariant', ['id' => $product->id, 'variant_id' => $variant->id, 'name' => 'Free', 'price' => 0]), 404);
        $this->assertApiFailure($this->postJson('/api/v2/deleteProduct', ['id' => $product->id]), 404);
        $this->assertApiFailure($this->post('/api/v2/uploadProductMedia', ['id' => $product->id, 'image' => UploadedFile::fake()->image('x.jpg')]), 404);
        $this->assertApiFailure($this->postJson('/api/v2/addProduct', [
            'site_id' => $site->id, 'product_category_id' => $this->tourPackage->id,
            'name' => 'On someone else\'s business', 'base_price' => 1, 'attributes' => ['days' => 1],
        ]), 403);

        $this->assertSame($product->name, $product->fresh()->name);
        $this->assertEquals(2000, $variant->fresh()->price, 'the price was not touched');

        // and an operator cannot approve or feature their own
        $this->actingAs($owner, 'api');
        $this->assertApiFailure($this->postJson('/admin/v2/approveProduct', ['id' => $product->id]), 403);
        $this->assertApiFailure($this->postJson('/admin/v2/featureProduct', ['id' => $product->id, 'is_featured' => true]), 403);
    }

    // ═════════════════════════════════════════════════════════════════════════════
    //  The review cycle
    // ═════════════════════════════════════════════════════════════════════════════

    public function test_a_rejected_package_is_fixed_resubmitted_and_approved(): void
    {
        [$vendor, $site] = $this->operatorWithLiveBusiness();
        $product = $this->tour($site, ['status' => 'pending']);

        $this->assertApiFailure($this->actingAs($this->admin, 'api')->postJson('/admin/v2/rejectProduct', ['id' => $product->id]), 422);
        $this->assertApiSuccess($this->postJson('/admin/v2/rejectProduct', [
            'id' => $product->id, 'rejection_reason' => 'Add what is not included.',
        ]));

        $mine = $this->assertApiSuccess($this->actingAs($vendor, 'api')->postJson('/api/v2/myProducts', ['status' => 'rejected']));
        $this->assertSame('Add what is not included.', collect($mine->json('data.data'))->firstWhere('id', $product->id)['rejection_reason']);

        $this->assertApiSuccess($this->postJson('/api/v2/updateProduct', [
            'id' => $product->id, 'attributes' => ['days' => 1, 'exclusions' => ['Lunch']],
        ]));
        $this->assertSame('pending', $product->fresh()->status, 'editing a rejected package resubmits it');
        $this->assertNull($product->fresh()->rejection_reason);

        $this->assertApiSuccess($this->actingAs($this->admin, 'api')->postJson('/admin/v2/approveProduct', ['id' => $product->id]));
        $this->assertSame(1, Product::live()->count());
    }

    public function test_changing_a_live_package_or_its_prices_sends_it_back_for_review(): void
    {
        [$vendor, $site] = $this->operatorWithLiveBusiness();
        $this->actingAs($vendor, 'api');

        $product = $this->tour($site, ['status' => 'approved']);
        $this->assertApiSuccess($this->postJson('/api/v2/updateProduct', ['id' => $product->id, 'description' => 'Now with a sunset cruise.']));
        $this->assertSame('pending', $product->fresh()->status);
        $this->assertSame(0, Product::live()->count(), 'hidden until approved again');

        $priced = $this->tour($site, ['status' => 'approved']);
        $variant = $priced->variants()->first();
        $this->assertApiSuccess($this->postJson('/api/v2/saveProductVariant', ['id' => $priced->id, 'variant_id' => $variant->id, 'name' => 'Adult', 'price' => 99]));
        $this->assertSame('pending', $priced->fresh()->status, 'a new price is reviewed too');

        $tiered = $this->tour($site, ['status' => 'approved']);
        $this->assertApiSuccess($this->postJson('/api/v2/saveProductVariant', ['id' => $tiered->id, 'name' => 'Child', 'price' => 500]));
        $this->assertApiSuccess($this->actingAs($this->admin, 'api')->postJson('/admin/v2/approveProduct', ['id' => $tiered->id]));
        $this->assertApiSuccess($this->actingAs($vendor, 'api')->postJson('/api/v2/deleteProductVariant', [
            'id' => $tiered->id, 'variant_id' => $tiered->variants()->where('name', 'Child')->value('id'),
        ]));
        $this->assertSame('pending', $tiered->fresh()->status, 'removing a tier is reviewed too');

        // updating a draft keeps it a draft
        $draft = $this->tour($site);
        $this->assertApiSuccess($this->postJson('/api/v2/saveProductVariant', ['id' => $draft->id, 'name' => 'Child', 'price' => 500]));
        $this->assertSame('draft', $draft->fresh()->status);
    }

    public function test_a_named_tier_keeps_its_price_when_the_headline_price_changes(): void
    {
        [$vendor, $site] = $this->operatorWithLiveBusiness();
        $product = $this->tour($site, ['base_price' => 3000]);
        $tier    = $product->variants()->sole();

        $this->actingAs($vendor, 'api');
        $this->assertApiSuccess($this->postJson('/api/v2/saveProductVariant', ['id' => $product->id, 'variant_id' => $tier->id, 'name' => 'Adult — twin sharing', 'price' => 3500]));
        $this->assertApiSuccess($this->postJson('/api/v2/updateProduct', ['id' => $product->id, 'base_price' => 3200]));

        $this->assertEquals(3500, $tier->fresh()->price);
    }

    public function test_a_package_can_be_paused_and_resumed(): void
    {
        [$vendor, $site] = $this->operatorWithLiveBusiness();
        $product = $this->tour($site, ['status' => 'approved']);

        $this->actingAs($vendor, 'api');
        $this->assertApiSuccess($this->postJson('/api/v2/toggleProductStatus', ['id' => $product->id]));
        $this->assertSame('paused', $product->fresh()->status);
        $this->assertSame(0, Product::live()->count());

        $this->assertApiSuccess($this->postJson('/api/v2/toggleProductStatus', ['id' => $product->id]));
        $this->assertSame('approved', $product->fresh()->status);
        $this->assertSame(1, Product::live()->count());
    }

    public function test_a_deleted_package_is_hidden_and_cannot_be_moderated(): void
    {
        [$vendor, $site] = $this->operatorWithLiveBusiness();
        $product = $this->tour($site, ['status' => 'pending']);

        $this->assertApiSuccess($this->actingAs($vendor, 'api')->postJson('/api/v2/deleteProduct', ['id' => $product->id]));
        $this->assertSoftDeleted($product);

        $this->actingAs($this->admin, 'api');
        $this->assertApiFailure($this->postJson('/admin/v2/approveProduct', ['id' => $product->id]), 422);
        $this->assertApiFailure($this->postJson('/admin/v2/rejectProduct', ['id' => $product->id, 'rejection_reason' => 'x']), 422);
        $this->assertApiFailure($this->actingAs($vendor, 'api')->postJson('/api/v2/updateProduct', ['id' => $product->id, 'name' => 'Back']), 422);
    }

    // ═════════════════════════════════════════════════════════════════════════════
    //  Prices and the season
    // ═════════════════════════════════════════════════════════════════════════════

    public function test_a_sale_price_can_be_changed_on_its_own_but_never_above_the_price(): void
    {
        [$vendor, $site] = $this->operatorWithLiveBusiness();
        $product = $this->tour($site, ['base_price' => 4000]);

        $this->actingAs($vendor, 'api');
        $this->assertApiSuccess($this->postJson('/api/v2/updateProduct', ['id' => $product->id, 'sale_price' => 3500]));
        $this->assertEquals(3500, $product->fresh()->sale_price);

        $this->assertApiFailure($this->postJson('/api/v2/updateProduct', ['id' => $product->id, 'sale_price' => 4500]), 422);
        $this->assertApiFailure($this->postJson('/api/v2/addProduct', [
            'site_id' => $site->id, 'product_category_id' => $this->tourPackage->id,
            'name' => 'Sale above price', 'base_price' => 1000, 'sale_price' => 1200, 'attributes' => ['days' => 1],
        ]), 422);
        $this->assertApiFailure($this->postJson('/api/v2/saveProductVariant', ['id' => $product->id, 'name' => 'Child', 'price' => 500, 'sale_price' => 600]), 422);
        $this->assertApiFailure($this->postJson('/api/v2/updateProduct', ['id' => $product->id, 'unit' => 'per_seat']), 422);
        $this->assertApiFailure($this->postJson('/api/v2/updateProduct', ['id' => $product->id, 'tax_rate' => 7]), 422);
    }

    public function test_a_package_is_public_only_during_its_season_including_the_last_day(): void
    {
        [$vendor, $site] = $this->operatorWithLiveBusiness();

        $upcoming = $this->tour($site, ['status' => 'approved', 'available_from' => '2026-12-09', 'available_to' => '2027-03-31']);
        $lastDay  = $this->tour($site, ['status' => 'approved', 'available_from' => '2026-10-01', 'available_to' => '2026-12-08']);
        $over     = $this->tour($site, ['status' => 'approved', 'available_from' => '2026-10-01', 'available_to' => '2026-12-07']);
        $always   = $this->tour($site, ['status' => 'approved']);

        // late on the last day of the season
        Carbon::setTestNow('2026-12-08 22:30:00');

        $this->assertEqualsCanonicalizing([$lastDay->id, $always->id], Product::live()->pluck('id')->all());

        Carbon::setTestNow('2026-12-09 08:00:00');
        $this->assertEqualsCanonicalizing([$upcoming->id, $always->id], Product::live()->pluck('id')->all());
        $this->assertNotContains($over->id, Product::live()->pluck('id')->all());
    }

    public function test_a_season_cannot_end_before_it_starts(): void
    {
        [$vendor, $site] = $this->operatorWithLiveBusiness();
        $product = $this->tour($site, ['available_from' => '2027-01-10']);

        $this->actingAs($vendor, 'api');
        $this->assertApiFailure($this->postJson('/api/v2/updateProduct', ['id' => $product->id, 'available_to' => '2027-01-09']), 422);
        $this->assertApiSuccess($this->postJson('/api/v2/updateProduct', ['id' => $product->id, 'available_to' => '2027-01-10']));
        $this->assertApiFailure($this->postJson('/api/v2/addProduct', [
            'site_id' => $site->id, 'product_category_id' => $this->tourPackage->id, 'name' => 'Backwards season',
            'base_price' => 1000, 'available_from' => '2027-02-01', 'available_to' => '2027-01-01', 'attributes' => ['days' => 1],
        ]), 422);
    }

    // ═════════════════════════════════════════════════════════════════════════════
    //  Plan limits and the vendor role
    // ═════════════════════════════════════════════════════════════════════════════

    public function test_the_plan_caps_how_many_packages_and_photos_an_operator_has(): void
    {
        Plan::where('code', 'free')->update(['limits' => json_encode([
            'max_sites' => 1, 'max_products' => 2, 'max_images_per_product' => 1, 'featured_slots' => 0,
        ])]);

        [$vendor, $site] = $this->operatorWithLiveBusiness();
        $this->actingAs($vendor, 'api');

        $add = fn (string $name) => $this->postJson('/api/v2/addProduct', [
            'site_id' => $site->id, 'product_category_id' => $this->tourPackage->id,
            'name' => $name, 'base_price' => 1000, 'attributes' => ['days' => 1],
        ]);

        $first = $this->assertApiSuccess($add('First'));
        $this->assertApiSuccess($add('Second'));
        $third = $this->assertApiFailure($add('Third'));
        $this->assertSame(2, $third->json('data.limit.limit'));

        $id = $first->json('data.id');
        $this->assertApiSuccess($this->post('/api/v2/uploadProductMedia', ['id' => $id, 'image' => UploadedFile::fake()->image('a.jpg')]));
        $this->assertApiFailure($this->post('/api/v2/uploadProductMedia', ['id' => $id, 'image' => UploadedFile::fake()->image('b.jpg')]));

        $this->assertApiFailure($this->postJson('/api/v2/addSite', [
            'name' => 'Second branch', 'categories' => [$this->tourOperator->id], 'parent_id' => Site::towns()->value('id'),
            'description' => 'A second office in Vengurla for the northern tours.', 'latitude' => 15.86, 'longitude' => 73.63,
        ]));
    }

    public function test_a_role_request_can_be_rejected_more_than_once_and_then_approved(): void
    {
        $user = $this->userWithRole('tourist');

        foreach (['Tell us about your tours.', 'Add your registration details.'] as $note) {
            $this->assertApiSuccess($this->actingAs($user, 'api')->postJson('/api/v2/requestRole', ['role_code' => 'vendor']));
            $id = UserRoleRequest::where('user_id', $user->id)->where('status', 'pending')->value('id');

            $this->assertApiFailure($this->actingAs($this->admin, 'api')->postJson('/admin/v2/rejectRoleRequest', ['id' => $id]), 422);
            $this->assertApiSuccess($this->postJson('/admin/v2/rejectRoleRequest', ['id' => $id, 'admin_note' => $note]));
        }

        $history = $this->assertApiSuccess($this->actingAs($user, 'api')->getJson('/api/v2/myRoleRequests'));
        $this->assertSame(['rejected', 'rejected'], array_column($history->json('data.data'), 'status'));

        $this->assertApiSuccess($this->postJson('/api/v2/requestRole', ['role_code' => 'vendor']));
        $id = UserRoleRequest::where('user_id', $user->id)->where('status', 'pending')->value('id');
        $this->assertApiSuccess($this->actingAs($this->admin, 'api')->postJson('/admin/v2/approveRoleRequest', ['id' => $id]));

        $this->assertTrue($user->fresh()->hasRole('vendor'));
        $this->assertSame(3, UserRoleRequest::where('user_id', $user->id)->count(), 'the history is kept');
    }

    // ═════════════════════════════════════════════════════════════════════════════
    //  The demo command never touches production
    // ═════════════════════════════════════════════════════════════════════════════

    /**
     * @dataProvider forbiddenInstalls
     */
    public function test_the_demo_command_refuses_anything_but_a_test_or_dev_install(string $env, string $url): void
    {
        $this->app['env'] = $env;
        config(['app.url' => $url]);

        foreach ([[], ['--purge' => true]] as $options) {
            $this->artisan('demo:tour-operator', $options)
                ->expectsOutputToContain('Refused:')
                ->assertExitCode(1);
        }

        $this->assertNull(User::findByEmail(TourOperatorDemo::OWNER['email']), 'nothing was created');
    }

    public static function forbiddenInstalls(): array
    {
        return [
            'production'                         => ['production', 'https://api.tourkokan.com'],
            'production, but on a dev-looking URL' => ['production', 'http://localhost:8000'],
            'an unknown environment name'        => ['prod', 'http://localhost:8000'],
            'no environment name at all'         => ['', 'http://localhost:8000'],
            'labelled development, prod API URL' => ['development', 'https://api.tourkokan.com'],
            'labelled local, prod website URL'   => ['local', 'https://www.tourkokan.com'],
            'labelled testing, prod admin URL'   => ['testing', 'https://admin.tourkokan.com/'],
        ];
    }

    public function test_the_demo_command_is_allowed_on_test_and_dev_installs(): void
    {
        foreach ([
            ['local', 'http://localhost:8000'],
            ['development', 'https://api-test.tourkokan.com'],
            ['testing', 'http://localhost'],
            ['staging', 'https://staging.tourkokan.com'],
        ] as [$env, $url]) {
            $this->app['env'] = $env;
            config(['app.url' => $url]);

            $this->assertNull(\App\Console\Commands\SeedDemoTourOperator::refusal(), "{$env} at {$url} is allowed");
        }
    }

    // ═════════════════════════════════════════════════════════════════════════════
    //  Helpers
    // ═════════════════════════════════════════════════════════════════════════════

    /** The addProduct payload for one of the demo packages. */
    private function productPayload(Site $site, array $package): array
    {
        return array_filter([
            'site_id'             => $site->id,
            'product_category_id' => $this->tourPackage->id,
            'name'                => $package['name'],
            'mr_name'             => $package['mr_name'],
            'description'         => $package['description'],
            'mr_description'      => $package['mr_description'],
            'base_price'          => $package['base_price'],
            'sale_price'          => $package['sale_price'],
            'unit'                => $package['unit'],
            'tax_rate'            => $package['tax_rate'],
            'hsn_code'            => $package['hsn_code'],
            'price_includes_tax'  => $package['price_includes_tax'],
            'available_from'      => $package['available_from'],
            'available_to'        => $package['available_to'],
            'attributes'          => $package['attributes'],
        ], fn ($v) => $v !== null);
    }

    /**
     * Same keys, same values, same types — in any key order. MySQL's JSON type re-sorts
     * object keys, so the order they were sent in is not kept (the schema's `order` is
     * what the app displays by).
     */
    private function assertSameAttributes(array $expected, ?array $actual): void
    {
        $this->assertNotNull($actual);
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual, 'every attribute, with its type');
    }

    /** Every column a package is created with, as stored. */
    private function assertProductStoredAsSent(Product $product, array $package): void
    {
        $this->assertSame($package['name'], $product->name);
        $this->assertSame($package['mr_name'], $product->mr_name);
        $this->assertSame($package['description'], $product->description);
        $this->assertSame($package['mr_description'], $product->mr_description);
        $this->assertEquals($package['base_price'], $product->base_price);
        $this->assertEquals($package['sale_price'], $product->sale_price);
        $this->assertSame($package['unit'], $product->unit);
        $this->assertEquals($package['tax_rate'], $product->tax_rate);
        $this->assertSame($package['hsn_code'], $product->hsn_code);
        $this->assertSame($package['price_includes_tax'], (bool) $product->price_includes_tax);
        $this->assertSame($package['available_from'], $product->available_from?->toDateString());
        $this->assertSame($package['available_to'], $product->available_to?->toDateString());
        $this->assertSameAttributes($package['attributes'], $product->getAttribute('attributes'));
        $this->assertNotEmpty($product->slug);
    }

    /**
     * A vendor whose business (Tour Operator by default) is approved and live.
     *
     * @return array{0: User, 1: Site}
     */
    private function operatorWithLiveBusiness(?Category $category = null): array
    {
        $vendor = $this->userWithRole('vendor');

        $site = Site::create([
            'name'              => 'Operator ' . $vendor->id,
            'description'       => 'A tour business on the Malvan coast running day trips.',
            'user_id'           => $vendor->id,
            'latitude'          => 16.06,
            'longitude'         => 73.46,
            'status'            => true,
            'submission_status' => 'approved',
            'is_primary'        => true,
        ]);
        $site->categories()->attach(($category ?? $this->tourOperator)->id);

        return [$vendor, $site];
    }

    /** A tour package on the given business, created directly. */
    private function tour(Site $site, array $overrides = []): Product
    {
        $product = Product::create($overrides + [
            'site_id'             => $site->id,
            'product_category_id' => $this->tourPackage->id,
            'name'                => 'Tour ' . uniqid(),
            'slug'                => 'tour-' . uniqid(),
            'base_price'          => 2000,
            'unit'                => 'per_person',
            'attributes'          => ['days' => 1],
            'status'              => 'draft',
        ]);

        app(\App\Services\ProductService::class)->syncDefaultVariant($product);

        return $product->fresh();
    }
}
