<?php

namespace App\Console\Commands;

use App\Models\Gallery;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Site;
use App\Models\User;
use App\Models\UserRoleRequest;
use Database\Seeders\Demo\TourOperatorDemo;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Onboards the demo tour operator (Database\Seeders\Demo\TourOperatorDemo) through the
 * real API, one request at a time, exactly as the app and the admin panel would:
 *
 *   register → (OTP skipped) sign in → add mobile → request vendor role → admin approves
 *   → add the business → admin approves it and verifies its registration
 *   → add each package, its price tiers and photos → submit → admin approves
 *   → the first package is featured
 *
 * Everything goes through the API except marking the email verified: OTP is skipped
 * for now (see the note at that step), so the account is marked verified directly, as
 * verifyOtp would, and the operator then signs in through auth/login.
 *
 *   php artisan demo:tour-operator
 *   php artisan demo:tour-operator --photos=/path/to/folder   real photos (else generated)
 *   php artisan demo:tour-operator --purge                     remove it again
 *
 * Runs only on a test or development install — see refusal(). It refuses everywhere
 * else, --purge included, and writes nothing before deciding.
 */
class SeedDemoTourOperator extends Command
{
    protected $signature = 'demo:tour-operator
                            {--photos= : Folder holding the photos each package names; generated images are used when absent}
                            {--admin= : Email of the admin who approves; defaults to the first admin or superadmin}
                            {--town= : The town or village the business is in; defaults to Malvan}
                            {--purge : Remove the demo operator and everything it created, then stop}';

    protected $description = 'Onboard a demo tour operator with four tour packages through the API';

    /** The only APP_ENV values it runs under. Anything else — "production" or a typo — is refused. */
    public const ALLOWED_ENVIRONMENTS = ['local', 'development', 'dev', 'testing', 'test', 'qa', 'staging'];

    /** Hosts that are production whatever APP_ENV says. */
    public const PRODUCTION_HOSTS = ['tourkokan.com', 'www.tourkokan.com', 'api.tourkokan.com', 'admin.tourkokan.com'];

    /** addSite's limit on a business photo (`image` max:2048, in KB). */
    private const COVER_MAX_BYTES = 2048 * 1024;

    private Kernel $kernel;

    /**
     * Why this install must not get demo data, or null when it may.
     *
     * Two independent checks, so a production server mislabelled as "development" is
     * still refused by its own URL: the environment must be one of the test/dev names,
     * and APP_URL must not be a production host.
     */
    public static function refusal(): ?string
    {
        $env = (string) app()->environment();

        if (!in_array($env, self::ALLOWED_ENVIRONMENTS, true)) {
            return "APP_ENV is \"{$env}\". Demo data is only for test and development installs ("
                . implode(', ', self::ALLOWED_ENVIRONMENTS) . ').';
        }

        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        if (in_array($host, self::PRODUCTION_HOSTS, true)) {
            return "APP_URL points at {$host}, a production host. Demo data is never written there.";
        }

        return null;
    }

    public function handle(Kernel $kernel): int
    {
        if ($reason = self::refusal()) {
            $this->error('Refused: ' . $reason);

            return self::FAILURE;
        }

        $this->kernel = $kernel;

        if ($this->option('purge')) {
            return $this->purge();
        }

        if (User::findByEmail(TourOperatorDemo::OWNER['email'])) {
            $this->error('The demo operator already exists. Run with --purge first to start again.');

            return self::FAILURE;
        }

        $admin = $this->admin();
        if (!$admin) {
            $this->error('No admin or superadmin user to approve with. Pass --admin=<email>.');

            return self::FAILURE;
        }

        $tourPackage = ProductCategory::where('code', 'tour_package')->first();
        $tourOperator = \App\Models\Category::where('code', 'tour_operator')->first();
        if (!$tourPackage || !$tourOperator || empty($tourPackage->attribute_schema['itinerary'])) {
            $this->error('The tour taxonomy is missing or out of date. Run:');
            $this->line('    php artisan migrate');
            $this->line('    php artisan db:seed --class=ProductCategorySeeder --force');
            $this->line('    php artisan db:seed --class=VendorCategorySeeder --force');

            return self::FAILURE;
        }

        // The town the business is registered in, as the form asks for one
        $townName = $this->option('town') ?: TourOperatorDemo::BUSINESS['town'];
        $town     = Site::towns()->where('name', $townName)->first();
        if (!$town) {
            $this->error("There is no live town or village called \"{$townName}\" to register the business in. Pass --town=<name>.");

            return self::FAILURE;
        }

        // A real operator would spread this over minutes; one run would trip the
        // per-minute write and upload limits. They are lifted for this process only.
        foreach (['auth', 'otp', 'writes', 'uploads', 'api', 'admin'] as $limiter) {
            RateLimiter::for($limiter, fn () => Limit::none());
        }

        $owner    = TourOperatorDemo::OWNER;
        $business = TourOperatorDemo::BUSINESS;
        $adminToken = JWTAuth::fromUser($admin);

        // 1. sign up and verify
        $this->step('Register', $this->call_('auth/register', [
            'name' => $owner['name'], 'email' => $owner['email'],
            'password' => $owner['password'], 'password_confirmation' => $owner['password'],
        ]));

        // OTP verification is switched off for the demo: OTP is not dependable on every
        // install yet (users.otp was too narrow for its hash until
        // 2026_12_08_000003, and SMS/email delivery is not wired on test). Mark the
        // account verified the way a successful verifyOtp does, then sign in through
        // the real login endpoint with the password.
        //
        // $user->update(['otp' => User::hashOtp('482913'), 'otp_created_at' => now()]);
        // $verified = $this->step('Verify OTP', $this->call_('auth/verifyOtp', ['email' => $owner['email'], 'otp' => '482913']));
        // $token = $verified['data']['access_token'];
        $user = User::findByEmail($owner['email']);
        $user->forceFill(['isVerified' => true, 'email_verified_at' => now(), 'otp' => null])->save();
        $this->line('<fg=green>✓</> Mark the email verified (OTP skipped)');

        $signedIn = $this->step('Sign in', $this->call_('auth/login', ['email' => $owner['email'], 'password' => $owner['password']]));
        $token = $signedIn['data']['access_token'];

        // 2. become a vendor
        $this->step('Add mobile number', $this->call_('updateProfile', ['mobile' => $owner['mobile']], $token));
        $this->step('Request the vendor role', $this->call_('requestRole', ['role_code' => 'vendor', 'reason' => TourOperatorDemo::ROLE_REASON], $token));

        $requestId = UserRoleRequest::where('user_id', $user->id)->where('status', 'pending')->value('id');
        $this->step('Admin approves the vendor role', $this->call_('approveRoleRequest', ['id' => $requestId, 'admin_note' => 'Welcome to Tourkokan.'], $adminToken, admin: true));

        // 3. the business — its cover is the first package's first photo, so its card
        // in the place lists is not blank
        $photos = $this->option('photos');
        $cover  = $this->photo($photos, TourOperatorDemo::PACKAGES[0]['photos'][0], 'cover');
        if ($cover->getSize() > self::COVER_MAX_BYTES) {
            $this->line('<fg=yellow>!</> ' . TourOperatorDemo::PACKAGES[0]['photos'][0]
                . ' is over addSite\'s 2 MB limit; the business gets no cover photo.');
            $cover = null;
        }

        $site = $this->step('Register the business', $this->call_('addSite', [
            'name' => $business['name'], 'tag_line' => $business['tag_line'],
            'categories' => [$tourOperator->id], 'parent_id' => $town->id, 'description' => $business['description'],
            'latitude' => $business['latitude'], 'longitude' => $business['longitude'],
            'pin_code' => $business['pin_code'], 'phone' => $business['phone'], 'whatsapp' => $business['whatsapp'],
            'domain_name' => $business['domain_name'], 'social_media' => json_encode($business['social_media']),
            'reg_type' => $business['reg_type'], 'reg_number' => $business['reg_number'], 'consent' => true,
        ], $token, files: $cover ? ['image' => $cover] : []))['data'];

        $this->step('Admin approves the business', $this->call_('approveSite', ['id' => $site['id']], $adminToken, admin: true));
        $this->step('Admin verifies the registration', $this->call_('verifySiteRegistration', ['id' => $site['id'], 'decision' => 'verified'], $adminToken, admin: true));

        // 4. the packages
        $made = [];

        foreach (TourOperatorDemo::PACKAGES as $i => $package) {
            $product = $this->step("Add \"{$package['name']}\"", $this->call_('addProduct', array_filter([
                'site_id' => $site['id'], 'product_category_id' => $tourPackage->id,
                'name' => $package['name'], 'mr_name' => $package['mr_name'],
                'description' => $package['description'], 'mr_description' => $package['mr_description'],
                'base_price' => $package['base_price'], 'sale_price' => $package['sale_price'], 'unit' => $package['unit'],
                'tax_rate' => $package['tax_rate'], 'hsn_code' => $package['hsn_code'],
                'price_includes_tax' => $package['price_includes_tax'],
                'available_from' => $package['available_from'], 'available_to' => $package['available_to'],
                'attributes' => $package['attributes'],
            ], fn ($v) => $v !== null), $token))['data'];

            $standardId = collect($product['variants'])->firstWhere('is_default', true)['id'];

            foreach ($package['variants'] as $sort => $tier) {
                $this->step("  price tier \"{$tier['name']}\"", $this->call_('saveProductVariant', array_filter([
                    'id' => $product['id'], 'variant_id' => $sort === 0 ? $standardId : null,
                    'name' => $tier['name'], 'price' => $tier['price'], 'sale_price' => $tier['sale_price'] ?? null,
                    'is_default' => ($tier['is_default'] ?? false) ? true : null, 'sort_order' => $sort,
                ], fn ($v) => $v !== null), $token));
            }

            foreach ($package['photos'] as $n => $file) {
                $upload = $this->photo($photos, $file, "{$i}-{$n}");
                $this->step("  photo {$file}", $this->call_('uploadProductMedia', [
                    'id' => $product['id'], 'title' => $package['name'],
                ], $token, files: ['image' => $upload]));
            }

            $this->step('  submit for review', $this->call_('submitProductForReview', ['id' => $product['id']], $token));
            $this->step('  admin approves', $this->call_('approveProduct', ['id' => $product['id']], $adminToken, admin: true));

            $made[] = $product['id'];
        }

        $this->step('Admin features the first package', $this->call_('featureProduct', ['id' => $made[0], 'is_featured' => true], $adminToken, admin: true));

        $this->newLine();
        $this->info('Done. The demo tour operator is live:');
        $this->table(['', ''], [
            ['Owner', "{$owner['name']} — user #{$user->id}"],
            ['Sign in', "{$owner['email']} / {$owner['password']}"],
            ['Business', "{$business['name']} — site #{$site['id']}"],
            ['Packages', implode(', ', array_map(fn ($id) => "#{$id}", $made)) . ' (all approved, first featured)'],
        ]);

        return self::SUCCESS;
    }

    /**
     * One API request through the HTTP kernel, with the token the app or admin panel would
     * send. Returns the decoded envelope.
     */
    private function call_(string $endpoint, array $data, ?string $token = null, bool $admin = false, array $files = []): array
    {
        $uri = ($admin ? '/admin/v2/' : '/api/v2/') . $endpoint;

        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_APP_SOURCE' => $admin ? 'admin' : 'mobile'];
        if ($token) {
            $server['HTTP_AUTHORIZATION'] = "Bearer {$token}";
        }

        $request = $files
            ? Request::create($uri, 'POST', $data, [], $files, $server)
            : Request::create($uri, 'POST', [], [], [], $server + ['CONTENT_TYPE' => 'application/json'], json_encode($data));

        // each request authenticates afresh from its own token — the JWT library keeps the
        // first token it parsed for the life of the process, so drop it as well
        // (the facade and the auth guard each hold their own instance)
        app('auth')->forgetGuards();
        app('tymon.jwt')->unsetToken();
        JWTAuth::unsetToken();

        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return json_decode($response->getContent(), true) ?? ['success' => false, 'message' => $response->getContent()];
    }

    /** Print a step's outcome; stop the run on the first failure. */
    private function step(string $label, array $envelope): array
    {
        if (($envelope['success'] ?? false) !== true) {
            $this->line("<fg=red>✗</> {$label}");
            $this->error(json_encode($envelope['message'] ?? $envelope, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            $this->line('Nothing was rolled back. Run with --purge to clear what was created.');

            exit(self::FAILURE);
        }

        $this->line("<fg=green>✓</> {$label}");

        return $envelope;
    }

    private function photo(?string $folder, string $file, string $fallbackName): UploadedFile
    {
        $path = $folder ? rtrim($folder, '/') . '/' . $file : null;

        if ($path && is_file($path)) {
            return new UploadedFile($path, $file, mime_content_type($path), null, true);
        }

        return UploadedFile::fake()->image("{$fallbackName}.jpg", 1440, 1080);
    }

    private function admin(): ?User
    {
        if ($email = $this->option('admin')) {
            return User::findByEmail($email);
        }

        return User::whereHas('roles', fn ($q) => $q->whereIn('code', ['superadmin', 'admin']))->orderBy('id')->first();
    }

    private function purge(): int
    {
        $user = User::findByEmail(TourOperatorDemo::OWNER['email']);

        if (!$user) {
            $this->info('No demo operator to remove.');

            return self::SUCCESS;
        }

        $siteIds    = Site::where('user_id', $user->id)->pluck('id');
        $products   = Product::withTrashed()->whereIn('site_id', $siteIds)->get();
        $productIds = $products->pluck('id');
        $media      = Gallery::where('galleryable_type', Product::class)->whereIn('galleryable_id', $productIds)->get();
        // The business's own cover; the sites are deleted by query below, which
        // nothing cleans up after.
        $siteFiles  = DB::table('sites')->whereIn('id', $siteIds)->pluck('image')->filter();

        DB::transaction(function () use ($user, $siteIds, $productIds, $media) {
            Gallery::whereIn('id', $media->pluck('id'))->delete();
            DB::table('product_leads')->whereIn('product_id', $productIds)->delete();
            DB::table('product_view_events')->whereIn('product_id', $productIds)->delete();
            DB::table('product_daily_stats')->whereIn('product_id', $productIds)->delete();
            DB::table('product_variants')->whereIn('product_id', $productIds)->delete();
            Product::withTrashed()->whereIn('id', $productIds)->forceDelete();
            DB::table('category_site')->whereIn('site_id', $siteIds)->delete();
            Site::whereIn('id', $siteIds)->delete();
            UserRoleRequest::where('user_id', $user->id)->delete();
            DB::table('vendor_subscriptions')->where('user_id', $user->id)->delete();
            DB::table('wallets')->where('user_id', $user->id)->delete();
            $user->roles()->detach();
            $user->forceDelete();
        });

        foreach ($media as $item) {
            $raw = $item->getRawOriginal('path');
            if ($raw && !str_starts_with($raw, 'http')) {
                Storage::delete($raw);
            }
        }

        foreach ($siteFiles as $raw) {
            if (!str_starts_with($raw, 'http')) {
                Storage::delete($raw);
            }
        }

        $this->info("Removed the demo operator, {$siteIds->count()} business(es), {$productIds->count()} package(s) and {$media->count()} photo(s).");

        return self::SUCCESS;
    }
}
