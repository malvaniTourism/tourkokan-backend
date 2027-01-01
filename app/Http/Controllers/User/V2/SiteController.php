<?php

namespace App\Http\Controllers\User\V2;

use App\Models\Site;
use Illuminate\Http\Request;
use App\Http\Controllers\BaseController as BaseController;
use App\Models\Category;
use App\Rules\BusinessCategory;
use App\Rules\Town;
use App\Support\NameSearch;
use App\Services\NextDepartures;
use App\Services\SiteService;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class SiteController extends BaseController
{
    public function __construct(
        protected SiteService $siteService,
        protected NextDepartures $nextDepartures,
    ) {
        $this->middleware('auth:api');
    }

    public function listCities()
    {
        $user = auth()->user();

        $city = Site::withCount(['gallery', 'comment'])
            ->with(['gallery', 'comment', 'categories:id,name,mr_name,code,parent_id,icon,status,is_hot_category'])
            ->selectSub(function ($query) use ($user) {
                $query->selectRaw('CASE WHEN COUNT(*) > 0 THEN TRUE ELSE FALSE END')
                    ->from('favourites')
                    ->whereColumn('sites.id', 'favourites.favouritable_id')
                    // Raw subquery, so the model's global scope does not
                    // reach it: a place ticked into a trip is not a favourite.
                    ->whereNull('favourites.trip_id')
                    ->where('favourites.favouritable_type', (new Site)->getMorphClass())
                    ->where('favourites.user_id', $user->id);
            }, 'is_favorite')
            ->whereHas('categories', function ($query) {
                $query->where('code', 'city');
            })->paginateSafe();

        return $this->sendResponse($city, 'Cities successfully Retrieved...!');
    }

    public function getSite(Request $request)
    {
        $user_id = auth()->id();

        // Approved and live, or the caller's own (Site::visibleTo). Anything
        // else fails exactly as an id that does not exist does, so the answer
        // does not even confirm that a pending or rejected site is there.
        $validator = Validator::make($request->all(), [
            'id' => ['required', Rule::exists('sites', 'id')->where(
                fn ($q) => $q->whereIn('id', Site::visibleTo($user_id)->select('id'))
            )],
            // The traveller's own clock, as the landing page takes it: with it,
            // `routes` are the next buses leaving this place (NextDepartures).
            'datetime' => 'sometimes|required|date_format:Y-m-d H:i:s',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        // The places under it are other people's sites: only the public ones,
        // counted the same way, as the site lists do.
        $city = Site::withCount(['sites' => fn ($query) => $query->approved(), 'gallery', 'comment'])
            ->withAvg('rating', 'rate')
            ->with([
                'categories:id,name,mr_name,code,parent_id,icon,status,is_hot_category',
                'sites' => function ($query) {
                    $query->approved()
                        ->with('categories:id,name,mr_name,code,parent_id,icon,status,is_hot_category')
                        ->limit(5);
                },
                'comment' => function ($query) {
                    $query->select('id', 'parent_id', 'user_id', 'comment', 'commentable_type', 'commentable_id')
                        ->limit(5);
                },
                'comment.comments' => function ($query) {
                    $query->select('id', 'parent_id', 'user_id', 'comment', 'commentable_type', 'commentable_id')
                        ->limit(5);
                },
                'comment.users' => function ($query) {
                    $query->select('id', 'name', 'email', 'profile_picture');
                },
                'comment.comments.users' => function ($query) {
                    $query->select('id', 'name', 'email', 'profile_picture');
                },
                'gallery'
            ])
            ->selectSub(function ($query) use ($user_id) {
                $query->selectRaw('CASE WHEN COUNT(*) > 0 THEN TRUE ELSE FALSE END')
                    ->from('favourites')
                    ->whereColumn('sites.id', 'favourites.favouritable_id')
                    // Raw subquery, so the model's global scope does not
                    // reach it: a place ticked into a trip is not a favourite.
                    ->whereNull('favourites.trip_id')
                    ->where('favourites.favouritable_type', (new Site)->getMorphClass())
                    ->where('favourites.user_id', $user_id);
            }, 'is_favorite')
            ->visibleTo($user_id)
            ->latest()
            ->limit(5)
            ->find($request->id);

        if (!$city) {
            return $this->sendError(['id' => [__('validation.exists', ['attribute' => 'id'])]], '', 200);
        }

        $city->setAttribute('trending',  $this->siteService->getTrending($request->id));
        $city->setAttribute('hot_sites', $this->siteService->getHotSites($request->id));

        // The departures board the home screen shows, for this place: empty
        // when none of its stops has a bus with a time.
        if ($request->filled('datetime')) {
            $city->setAttribute('routes', $this->nextDepartures->routes(
                $this->nextDepartures->query(),
                $city,
                Carbon::createFromFormat('Y-m-d H:i:s', $request->datetime)
            ));
        }

        $request->attributes->set('log_entity_type', 'site');
        $request->attributes->set('log_entity_id',   $city->id);
        $request->attributes->set('log_entity_name', $city->getRawOriginal('name'));
        $request->attributes->set('log_meta_data', [
            'categories'  => $city->categories->pluck('code')->toArray(),
            'is_favorite' => (bool) $city->is_favorite,
        ]);

        return $this->sendResponse($city, 'Site successfully Retrieved...!');
    }

    public function stops()
    {
        $places = Site::with([
            'site:id,name,mr_name,icon',
            'categories:id,name,mr_name,code,parent_id,icon,status,is_hot_category'
        ])
            ->whereIn('bus_stop_type', ['Depo', 'Stop'])
            ->select('id', 'name', 'mr_name', 'parent_id', 'icon', 'status', 'is_hot_place', 'bus_stop_type')
            ->paginateSafe();

        return $this->sendResponse($places, 'Stops successfully Retrieved...!');
    }

    public function sites(Request $request)
    {
        $user = auth()->user();

        $validator = Validator::make($request->all(), [
            'search'    => NameSearch::RULE,
            'type'      => 'sometimes|required|string|max:255|in:bus',
            'apitype'   => 'required|string|max:255|in:list,dropdown',
            'category'  => ($request->has('type') || $request->has('global')) ? 'nullable|exists:categories,code' : 'nullable|required_without:parent_id|exists:categories,code',
            'parent_id' => 'nullable|required_with:parent_id|exists:sites,parent_id',
            'global'    => 'sometimes|boolean'
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $withArr = [
            'site:id,parent_id,name,mr_name',
            'sites' => function ($query) use ($user) {
                $query->select(
                    'id', 'name', 'mr_name', 'parent_id', 'image',
                    'domain_name', 'description', 'mr_description',
                    'tag_line', 'mr_tag_line',
                    'bus_stop_type', 'icon', 'status',
                )
                    ->with(['rate:id,user_id,rate,rateable_type,rateable_id,status', 'gallery'])
                    ->where('is_hot_place', true)
                    ->selectSub(function ($query) use ($user) {
                        $query->selectRaw('CASE WHEN COUNT(*) > 0 THEN TRUE ELSE FALSE END')
                            ->from('favourites')
                            ->whereColumn('sites.id', 'favourites.favouritable_id')
                    // Raw subquery, so the model's global scope does not
                    // reach it: a place ticked into a trip is not a favourite.
                    ->whereNull('favourites.trip_id')
                            ->where('favourites.favouritable_type', (new Site)->getMorphClass())
                            ->where('favourites.user_id', $user->id);
                    }, 'is_favorite')
                    ->orderBy('name', 'asc')
                    ->withAvg("rating", 'rate');
            },
            'sites.comment',
            'gallery',
            'comment',
            'categories:id,name,mr_name,code,parent_id,icon,status,is_hot_category',
            'rate:id,user_id,rate,rateable_type,rateable_id,status',
            'address:id,email,phone,latitude,longitude,addressable_type,addressable_id'
        ];

        if ($request->apitype == 'dropdown') {
            $withArr = ['categories:id,name,mr_name,code,parent_id,icon,status,is_hot_category'];
        }

        // Only what a tourist may see: a business still under review, or rejected,
        // was listed to everyone. Also the rule the category counts use
        // (Category::liveSites), so a count and the list it opens agree.
        $sites = Site::with($withArr)->approved();

        if (isValidReturn($request, 'category') == "emergency") {
            $category = Category::with('subCategories')->where('code', 'emergency')->first();
            if ($category) {
                $ids = $category->subCategories->pluck('id');
                $sites = $sites->whereHas('categories', function ($query) use ($ids) {
                    $query->whereIn('id', $ids);
                });
            } else {
                $sites = $sites->whereNull('id');
            }
        } else {
            if ($request->has('category')) {
                $sites = $sites->whereHas('categories', function ($query) use ($request) {
                    $query->where('code', $request->category);
                });
            }
        }

        if ($request->has('parent_id')) {
            $sites = $sites->where('parent_id', '=', $request->parent_id);
        }

        // Searching everything leaves out places with no town above them — the
        // country, the districts, bus stands never placed — but not businesses.
        // A category's own list leaves out nothing: its count does not, and
        // requiring a town here opened "Railway Station (2)" or "Tour Operator (2)"
        // onto an empty list or a short one.
        if ($request->has('global') && !$request->filled('category')) {
            $sites = $sites->where(fn ($q) => $q->whereNotNull('parent_id')->orWhereNotNull('user_id'));
        }

        // Any word of the name, in English or Marathi; names that start with
        // what was typed first. See NameSearch.
        if ($term = NameSearch::term($request->input('search'))) {
            NameSearch::whereWordStarts($sites, ['sites.name', 'sites.mr_name'], $term, 'sites.meta_data');
            NameSearch::startsWithFirst($sites, 'sites.name', $term);
        }

        if ($request->has('type') && $request->input('type') == 'bus') {
            $sites = $sites->whereIn('bus_stop_type', ['Depo', 'Stop']);
        }

        $sites = $sites->select(isValidReturn(config('grid.siteApiTypes.' . $request->apitype), 'columns', '*'));

        if ($request->apitype != 'dropdown') {
            $sites = $sites->selectSub(function ($query) use ($user) {
                $query->selectRaw('CASE WHEN COUNT(*) > 0 THEN TRUE ELSE FALSE END')
                    ->from('favourites')
                    ->whereColumn('sites.id', 'favourites.favouritable_id')
                    // Raw subquery, so the model's global scope does not
                    // reach it: a place ticked into a trip is not a favourite.
                    ->whereNull('favourites.trip_id')
                    ->where('favourites.favouritable_type', (new Site)->getMorphClass())
                    ->where('favourites.user_id', $user->id);
            }, 'is_favorite')
                ->withAvg("rating", 'rate')
                ->withCount(['gallery', 'comment']);
        }

        $sites = $sites->paginateSafe();

        return $this->sendResponse($sites, 'Sites successfully Retrieved...!');
    }

    /**
     * POST /api/v2/towns — the towns a business can be registered in (Site::towns),
     * for the town pickers in the app and on the website.
     *
     * Each comes with the taluka it is in, so a village reads "Tarkarli · Malvan",
     * and with both its names as stored: the website chooses the language in the
     * browser, so it cannot use the name the account's language picks.
     */
    public function towns()
    {
        $towns = Site::towns()
            ->with('site:id,name,mr_name')
            ->orderBy('name')
            ->get(['id', 'name', 'mr_name', 'parent_id'])
            ->map(fn (Site $town) => [
                'id'      => $town->id,
                'name'    => $this->clean($town->getRawOriginal('name')),
                'mr_name' => $this->clean($town->mr_name),
                'area'    => $this->clean($town->site?->getRawOriginal('name')),
                'mr_area' => $this->clean($town->site?->mr_name),
            ]);

        return $this->sendResponse($towns, 'Towns fetched.');
    }

    /**
     * A name as typed in by hand, without the spaces around it — some imported
     * Marathi names end in a no-break space, which PHP's trim() keeps and which
     * would stop "starts with" matching in the pickers.
     */
    private function clean(?string $name): ?string
    {
        $name = $name === null ? null : preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $name);

        return $name === '' ? null : $name;
    }

    // ── Site Onboarding (user submits / manages own listings) ────────────────

    public function parseMapUrl(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'url' => 'required|string|max:2048',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $url = $request->input('url');

        if (str_contains($url, 'goo.gl') || str_contains($url, 'maps.app.goo')) {
            try {
                $response = Http::withOptions(['allow_redirects' => true])->get($url);
                $resolved = (string) $response->effectiveUri();
                if (!empty($resolved)) {
                    $url = $resolved;
                }
            } catch (\Throwable $e) {
                // fall through to regex on original URL
            }
        }

        $patterns = [
            '/\/maps\/search\/(-?\d+\.?\d*),\+?\s*(-?\d+\.?\d*)/',
            '/@(-?\d+\.\d+),(-?\d+\.\d+)/',
            '/[?&]q=(-?\d+\.\d+),\+?(-?\d+\.\d+)/',
            '/[?&]ll=(-?\d+\.\d+),\+?(-?\d+\.\d+)/',
            '/\/place\/[^\/]+\/@(-?\d+\.\d+),(-?\d+\.\d+)/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $url, $matches)) {
                return $this->sendResponse([
                    'latitude'  => (float) $matches[1],
                    'longitude' => (float) $matches[2],
                ], 'Coordinates extracted successfully.');
            }
        }

        return $this->sendError(
            'Could not extract coordinates from this URL. Please use the map picker or enter manually.',
            '',
            422
        );
    }

    public function submitSite(Request $request)
    {
        if (is_string($request->input('categories'))) {
            $request->merge(['categories' => json_decode($request->input('categories'), true)]);
        }

        $userId = auth()->id();

        $validator = Validator::make($request->all(), [
            'name' => [
                'required', 'string', 'between:2,100',
                Rule::unique('sites', 'name')->where(fn($q) => $q
                    ->where('user_id', $userId)
                    ->where('latitude', $request->latitude)
                    ->where('longitude', $request->longitude)),
            ],
            'categories'   => 'required|array|min:1',
            'categories.*' => [new BusinessCategory],
            // The town the business is in, chosen in the form: it is where the
            // town's page lists it and what its card says it is in.
            'parent_id'    => ['required', new Town],
            'description'  => 'required|string|min:20',
            'tag_line'     => 'nullable|string|max:100',
            'domain_name'  => 'nullable|url|max:255',
            'phone'        => 'nullable|string|max:20|regex:/^[0-9+\-\s]+$/',
            'whatsapp'     => 'nullable|string|max:20|regex:/^[0-9+\-\s]+$/',
            'image'        => 'nullable|mimes:jpeg,jpg,png,webp|max:2048',
            'logo'         => 'nullable|mimes:jpeg,jpg,png,webp|max:2048',
            'latitude'     => 'required|numeric|between:-90,90',
            'longitude'    => 'required|numeric|between:-180,180',
            'pin_code'     => 'nullable|digits:6',
            'social_media' => 'nullable|json',
            'speciality'   => 'nullable|json',
            'rules'        => 'nullable|json',
            // ── Government verification (optional — "Verified" vs "Basic" tier, M3) ──
            'reg_type'     => 'nullable|in:udyam,gstin,shop_act',
            'reg_number'   => 'required_with:reg_type|nullable|string|max:30|regex:/^[A-Za-z0-9\-\/]+$/',
            'reg_doc'      => 'nullable|mimes:jpeg,jpg,png,webp,pdf|max:4096',
            // DPDP consent — storing a registration number is processing personal data,
            // so it may only happen with explicit consent recorded alongside it.
            'consent'      => $request->filled('reg_type') ? 'accepted' : 'nullable',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        // Only what the business form fills in. Review state, verification,
        // meta_data (a shared place's community block names whom approval
        // pays) and the owner are set here or by an admin, never by the
        // client — see Site::VENDOR_FIELDS.
        $input = Arr::only($validator->validated(), Site::VENDOR_FIELDS);
        $input['user_id']           = $userId;
        $input['status']            = false;
        $input['submission_status'] = 'pending';

        if ($request->filled('reg_type')) {
            $input['reg_type']            = $request->reg_type;
            $input['reg_number']          = trim($request->reg_number);
            $input['verification_status'] = 'pending';
            $input['meta_data']           = array_merge($input['meta_data'] ?? [], [
                'verification' => [
                    'consent_at'   => now()->toDateTimeString(),
                    'submitted_at' => now()->toDateTimeString(),
                ],
            ]);

            if ($doc = $request->file('reg_doc')) {
                $input['reg_doc'] = uploadFile($doc, config('constants.upload_path.site_docs'))['path'];
            }
        }

        foreach (['logo', 'image'] as $field) {
            if ($file = $request->file($field)) {
                $input[$field] = uploadFile($file, config('constants.upload_path.site'))['path'];
            }
        }

        $site = Site::create($input);
        $site->categories()->attach($request->input('categories'));

        return $this->sendResponse(
            $site->load('categories:id,name,mr_name,code'),
            'Your place has been submitted and is under review. We will notify you once approved.'
        );
    }

    public function mySubmissions(Request $request)
    {
        $submissions = Site::ownedBy(auth()->id())
            ->with('categories:id,name,mr_name,code')
            ->select('id', 'name', 'mr_name', 'image', 'is_primary', 'status', 'submission_status', 'rejection_reason', 'reg_type', 'verification_status', 'verified_at', 'created_at', 'updated_at')
            ->latest()
            ->paginateSafe();

        return $this->sendResponse($submissions, 'Submissions fetched.');
    }

    /**
     * The vendor's business outlets — approved and still-pending alike.
     *
     * This is the list the app shows when a vendor picks where to add a product. Pending
     * sites are included on purpose: a vendor can build their catalog while the business is
     * under review rather than waiting out two approval rounds. Rejected sites are excluded
     * — those need fixing before anything can hang off them.
     *
     * Primary location first. `submission_status` tells the app which listings are still
     * awaiting review so it can badge them.
     *
     * POST /api/v2/mySites
     */
    public function mySites(Request $request)
    {
        $sites = Site::ownedBy(auth()->id())
            ->whereIn('submission_status', ['pending', 'approved'])
            ->with('categories:id,name,mr_name,code')
            ->withCount('products')
            ->select('id', 'name', 'mr_name', 'image', 'logo', 'is_primary', 'parent_id', 'status', 'submission_status', 'verification_status', 'latitude', 'longitude', 'pin_code', 'phone', 'whatsapp', 'created_at')
            ->orderByDesc('is_primary')
            ->latest()
            ->paginateSafe();

        return $this->sendResponse($sites, 'Sites fetched.');
    }

    /**
     * Mark one approved site as the vendor's primary business location.
     *
     * At most one primary per user, enforced here in a transaction — MySQL cannot express
     * "unique where is_primary = true" as a partial index.
     *
     * POST /api/v2/setPrimarySite
     */
    public function setPrimarySite(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|numeric|exists:sites,id',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $userId = auth()->id();

        $site = Site::ownedBy($userId)->approved()->find($request->id);

        if (!$site) {
            return $this->sendError('Site not found, not yours, or not yet approved.', '', 404);
        }

        DB::transaction(function () use ($userId, $site) {
            Site::ownedBy($userId)->where('is_primary', true)->update(['is_primary' => false]);
            $site->update(['is_primary' => true]);
        });

        return $this->sendResponse(
            $site->fresh()->only(['id', 'name', 'is_primary']),
            'Primary business location updated.'
        );
    }

    public function updateSubmission(Request $request)
    {
        if (is_string($request->input('categories'))) {
            $request->merge(['categories' => json_decode($request->input('categories'), true)]);
        }

        $siteId = $request->input('id');
        $userId = auth()->id();

        $validator = Validator::make($request->all(), [
            'id'           => 'required|numeric|exists:sites,id',
            'name'         => [
                'sometimes', 'string', 'between:2,100',
                Rule::unique('sites', 'name')
                    ->ignore($siteId)
                    ->where(fn($q) => $q
                        ->where('user_id', $userId)
                        ->where('latitude', $request->latitude)
                        ->where('longitude', $request->longitude)),
            ],
            'categories'   => 'sometimes|array|min:1',
            'categories.*' => [new BusinessCategory(is_numeric($siteId) ? (int) $siteId : null)],
            'parent_id'    => ['sometimes', 'required', new Town],
            'description'  => 'sometimes|string|min:20',
            'tag_line'     => 'nullable|string|max:100',
            'domain_name'  => 'nullable|url|max:255',
            'phone'        => 'nullable|string|max:20|regex:/^[0-9+\-\s]+$/',
            'whatsapp'     => 'nullable|string|max:20|regex:/^[0-9+\-\s]+$/',
            'image'        => 'nullable|mimes:jpeg,jpg,png,webp|max:2048',
            'logo'         => 'nullable|mimes:jpeg,jpg,png,webp|max:2048',
            'latitude'     => 'nullable|numeric|between:-90,90',
            'longitude'    => 'nullable|numeric|between:-180,180',
            'pin_code'     => 'nullable|digits:6',
            'social_media' => 'nullable|json',
            'speciality'   => 'nullable|json',
            'rules'        => 'nullable|json',
            // ── Government verification (optional, M3) ──
            'reg_type'     => 'nullable|in:udyam,gstin,shop_act',
            'reg_number'   => 'required_with:reg_type|nullable|string|max:30|regex:/^[A-Za-z0-9\-\/]+$/',
            'reg_doc'      => 'nullable|mimes:jpeg,jpg,png,webp,pdf|max:4096',
            'consent'      => $request->filled('reg_type') ? 'accepted' : 'nullable',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $site = Site::where('id', $siteId)
            ->where('user_id', $userId)
            ->whereIn('submission_status', ['pending', 'rejected', 'approved'])
            ->first();

        if (!$site) {
            return $this->sendError('Submission not found or cannot be edited.', '', 404);
        }

        // Only what the business form fills in — see Site::VENDOR_FIELDS. Not
        // the review state (an edit of a live business goes back to review,
        // below), not verification, not meta_data (a shared place's community
        // block names whom approval pays), and not the owner: a business with
        // none would pass for a shared place.
        $input          = Arr::only($validator->validated(), Site::VENDOR_FIELDS);
        $previousStatus = $site->submission_status;

        if (in_array($previousStatus, ['rejected', 'approved'])) {
            $input['submission_status'] = 'pending';
            $input['rejection_reason']  = null;

            if ($previousStatus === 'approved') {
                $input['status']    = false;
                $input['meta_data'] = array_merge($site->meta_data ?? [], [
                    'resubmission' => [
                        'message'         => 'Site details were updated by the owner and require re-approval.',
                        'previous_status' => $previousStatus,
                        'updated_at'      => now()->toDateTimeString(),
                    ],
                ]);
            }
        }

        foreach (['logo', 'image'] as $field) {
            if ($file = $request->file($field)) {
                $rawPath = $site->getRawOriginal($field);
                if ($rawPath && Storage::exists($rawPath)) {
                    Storage::delete($rawPath);
                }
                $input[$field] = uploadFile($file, config('constants.upload_path.site'))['path'];
            }
        }

        // Changed registration details invalidate an earlier decision — back to the
        // verification queue. Absent reg_type leaves verification untouched.
        if ($request->filled('reg_type')) {
            $input['reg_type']            = $request->reg_type;
            $input['reg_number']          = trim($request->reg_number);
            $input['verification_status'] = 'pending';
            $input['verified_at']         = null;
            $input['meta_data']           = array_merge($input['meta_data'] ?? ($site->meta_data ?? []), [
                'verification' => [
                    'consent_at'   => now()->toDateTimeString(),
                    'submitted_at' => now()->toDateTimeString(),
                ],
            ]);

            if ($doc = $request->file('reg_doc')) {
                $rawDoc = $site->getRawOriginal('reg_doc');
                if ($rawDoc && Storage::exists($rawDoc)) {
                    Storage::delete($rawDoc);
                }
                $input['reg_doc'] = uploadFile($doc, config('constants.upload_path.site_docs'))['path'];
            }
        }

        $site->update($input);

        if ($request->has('categories')) {
            $site->categories()->sync($request->input('categories'));
        }

        return $this->sendResponse(
            array_merge($site->load('categories:id,name,mr_name,code')->toArray(), [
                'meta_data' => $site->meta_data,
            ]),
            $previousStatus === 'approved'
                ? 'Your place has been updated and sent for re-approval.'
                : 'Submission updated. It is now under review again.'
        );
    }

    public function deleteSubmission(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|numeric|exists:sites,id',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $site = Site::where('id', $request->id)
            ->where('user_id', auth()->id())
            ->whereIn('submission_status', ['pending', 'rejected'])
            ->first();

        if (!$site) {
            return $this->sendError('Submission not found or cannot be deleted.', '', 404);
        }

        foreach (['logo', 'image'] as $field) {
            $rawPath = $site->getRawOriginal($field);
            if ($rawPath && Storage::exists($rawPath)) {
                Storage::delete($rawPath);
            }
        }

        $site->delete();

        return $this->sendResponse(null, 'Submission deleted.');
    }
}
