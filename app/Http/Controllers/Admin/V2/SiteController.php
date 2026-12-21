<?php

namespace App\Http\Controllers\Admin\V2;

use App\Http\Requests\Community\MergeSiteRequest;
use App\Models\Site;
use App\Rules\ImageGuideline;
use App\Services\Community\CommunityMeta;
use App\Services\Community\CommunityReview;
use App\Services\VendorNotifier;
use App\Support\NameSearch;
use Illuminate\Http\Request;
use App\Http\Controllers\BaseController as BaseController;
use App\Models\Category;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class SiteController extends BaseController
{
    // ── Listing / Browse ──────────────────────────────────────────────────────

    public function sites(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'search'    => NameSearch::RULE,
            'type'      => 'sometimes|required|string|max:255|in:bus',
            'apitype'     => 'required|string|max:255|in:list,dropdown',
            'category'    => 'nullable|exists:categories,code',
            'category_id' => 'nullable|numeric|exists:categories,id',
            'parent_id'   => 'nullable|exists:sites,parent_id',
            'global'      => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $withArr = [
            'sites' => function ($query) {
                $query->select('id', 'name', 'mr_name', 'parent_id', 'image', 'domain_name', 'description', 'mr_description', 'tag_line', 'mr_tag_line', 'bus_stop_type', 'icon', 'status')
                    ->with(['rate:id,user_id,rate,rateable_type,rateable_id,status'])
                    ->where('is_hot_place', true)
                    ->withAvg('rating', 'rate');
            },
            'sites.comment',
            'gallery',
            'comment',
            'categories:id,name,mr_name,code,parent_id,icon,status,is_hot_category',
            'rate:id,user_id,rate,rateable_type,rateable_id,status',
            'address:id,email,phone,latitude,longitude,addressable_type,addressable_id',
        ];

        if ($request->apitype == 'dropdown') {
            $withArr = ['categories:id,name,mr_name,code,parent_id,icon,status,is_hot_category'];
        }

        $sites = Site::with($withArr);

        if (isValidReturn($request, 'category') == 'emergency') {
            $category = Category::with('subCategories')->where('code', 'emergency')->first();
            if ($category) {
                $ids = $category->subCategories->pluck('id');
                $ids->prepend($category->id);
                $sites = $sites->whereHas('categories', fn($q) => $q->whereIn('id', $ids));
            } else {
                $sites = $sites->whereNull('id');
            }
        } elseif ($request->filled('category')) {
            $sites = $sites->whereHas('categories', fn($q) => $q->where('code', $request->category));
        } elseif ($request->filled('category_id')) {
            // The panel filters by id; `category` (a code) predates it and still works.
            $sites = $sites->whereHas('categories', fn($q) => $q->where('categories.id', $request->category_id));
        }

        if ($request->filled('parent_id')) {
            $sites = $sites->where('parent_id', $request->parent_id);
        }

        // `global` means "an actual place, not one of the geographic containers"
        // (District / City / Village), which were the only parentless rows when this was
        // written. Vendor-submitted businesses are also parentless — `submitSite` does not
        // ask for a geographic parent — so a bare whereNotNull('parent_id') hid every
        // vendor listing from the admin site list. They are places too.
        //
        // boolean() rather than has(): `global=0` previously still applied the filter,
        // because has() only checks the key is present.
        if ($request->boolean('global')) {
            $sites = $sites->where(fn($q) => $q->whereNotNull('parent_id')->orWhereNotNull('user_id'));
        }

        // Any word of the name, in English or Marathi. See NameSearch.
        if ($term = NameSearch::term($request->input('search'))) {
            NameSearch::whereWordStarts($sites, ['sites.name', 'sites.mr_name'], $term, 'sites.meta_data');
            NameSearch::startsWithFirst($sites, 'sites.name', $term);
        }
        if ($request->has('type') && $request->input('type') == 'bus') {
            $sites = $sites->whereIn('bus_stop_type', ['Depo', 'Stop']);
        }

        $sites = $sites->select(isValidReturn(config('grid.siteApiTypes.' . $request->apitype), 'columns', '*'))
            ->paginateSafe();

        return $this->sendResponse($sites, 'Sites successfully Retrieved...!');
    }

    public function getSite(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|exists:sites,id',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $city = Site::withCount(['sites', 'gallery', 'comment'])
            ->with([
                'categories:id,name,mr_name,code,parent_id,icon,status,is_hot_category',
                'sites' => fn($q) => $q->with('categories:id,name,mr_name,code,parent_id,icon,status,is_hot_category')->limit(5),
                'comment' => fn($q) => $q->select('id', 'parent_id', 'user_id', 'comment', 'commentable_type', 'commentable_id')->limit(5),
                'comment.comment' => fn($q) => $q->select('id', 'parent_id', 'user_id', 'comment', 'commentable_type', 'commentable_id')->limit(5),
                'comment.users' => fn($q) => $q->select('id', 'name', 'email', 'profile_picture'),
                'comment.comment.users' => fn($q) => $q->select('id', 'name', 'email', 'profile_picture'),
                'gallery',
            ])
            ->withAvg('rating', 'rate')
            ->latest()
            ->limit(5)
            ->find($request->id);

        // Registration details are hidden from public payloads; the admin reviewing a
        // verification is the one reader who needs them.
        $city?->makeVisible(['reg_number', 'reg_doc']);

        return $this->sendResponse($city, 'Site successfully Retrieved...!');
    }

    public function stops()
    {
        $places = Site::with(['site:id,name,mr_name,icon', 'categories:id,name,mr_name,code,parent_id,icon,status,is_hot_category'])
            ->whereIn('bus_stop_type', ['Depo', 'Stop'])
            ->select('id', 'name', 'mr_name', 'parent_id', 'icon', 'status', 'is_hot_place', 'bus_stop_type')
            ->paginateSafe();

        return $this->sendResponse($places, 'Stops successfully Retrieved...!');
    }

    public function searchPlace(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'search'  => 'sometimes|nullable|string|alpha|max:255',
            'type'    => 'sometimes|nullable|string|max:255|in:bus',
            'apitype' => 'required|string|max:255|in:list,dropdown',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $places = Site::withCount(['sites', 'gallery', 'comments'])
            ->with(['gallery', 'categories:id,name,mr_name,icon,status']);

        if ($request->has('search')) {
            $places = $places->where('name', 'like', '%' . $request->input('search') . '%');
        }
        if ($request->has('type') && $request->input('type') == 'bus') {
            $places->whereIn('bus_stop_type', ['Depo', 'Stop']);
        }

        $places = $places->select(isValidReturn(config('grid.siteApiTypes.' . $request->apitype), 'columns', '*'))
            ->paginateSafe();

        return $this->sendResponse($places, 'Places successfully Retrieved...!');
    }

    // ── Admin CRUD ────────────────────────────────────────────────────────────

    public function addSite(Request $request)
    {
        if (is_string($request['categories'])) {
            $request['categories'] = json_decode($request['categories'], true);
        }

        $userId   = $request->input('user_id');
        $parentId = $request->input('parent_id');

        // Uniqueness depends on ownership:
        // - With user_id (business owner): user_id + name + lat/long must be unique (allows branches)
        // - Without user_id (public place — temple, village): name + parent_id scoped uniqueness
        $nameRule = $userId
            ? Rule::unique('sites', 'name')->where(fn($q) => $q
                ->where('user_id', $userId)
                ->where('latitude', $request->latitude)
                ->where('longitude', $request->longitude))
            : Rule::unique('sites', 'name')->where(fn($q) => $parentId
                ? $q->where('parent_id', $parentId)
                : $q->whereNull('parent_id'));

        $validator = Validator::make($request->all(), [
            'name'          => ['required', 'string', 'between:2,100', $nameRule],
            'parent_id'     => 'nullable|exists:sites,id',
            'user_id'       => 'nullable|exists:users,id',
            'categories'    => 'required|array',
            'categories.*'  => 'exists:categories,id',
            'bus_stop_type' => 'nullable|in:Stop,Depo',
            'tag_line'      => 'required|string|between:2,100',
            'description'   => 'required|string',
            'domain_name'   => 'nullable|string',
            'logo'          => 'nullable|mimes:jpeg,jpg,png,webp|max:2048',
            'icon'          => ['nullable', 'mimes:jpeg,jpg,png,webp', new ImageGuideline('icon')],
            'image'         => ['nullable', 'mimes:jpeg,jpg,png,webp', new ImageGuideline('hero_site')],
            'status'        => 'boolean:true,false',
            'latitude'      => 'nullable|required_with:longitude|between:-90,90',
            'longitude'     => 'nullable|required_with:latitude|between:-90,90',
            'pin_code'      => 'nullable|numeric',
            'speciality'    => 'nullable|json',
            'rules'         => 'nullable|json',
            'social_media'  => 'nullable|json',
            'meta_data'     => 'nullable|json',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $validatedData = $validator->validated();
        $input = $request->all();
        $uploadPath = config('constants.upload_path.site');

        foreach (['logo', 'icon', 'image'] as $field) {
            if ($image = $request->file($field)) {
                $input[$field] = uploadFile($image, $uploadPath)['path'];
            }
        }

        $site = Site::create($input);
        $site->categories()->attach($validatedData['categories']);

        return $this->sendResponse($site, 'Site added successfully...!');
    }

    public function updateSite(Request $request)
    {
        if (is_string($request->input('categories'))) {
            $request->merge(['categories' => json_decode($request->input('categories'), true)]);
        }

        $validator = Validator::make($request->all(), [
            'id'           => 'required|exists:sites,id',
            'name'         => ['sometimes', 'required', 'string', 'between:2,100', Rule::unique('sites', 'name')->ignore($request->id)],
            'parent_id'    => 'sometimes|required|exists:sites,id',
            'user_id'      => 'sometimes|required|exists:users,id',
            'categories'   => 'nullable|array',
            'categories.*' => 'exists:categories,id',
            // Empty clears it: a town wrongly marked as a bus stop or depot.
            'bus_stop_type' => 'sometimes|nullable|in:Stop,Depo',
            'tag_line'     => 'sometimes|required|string|between:2,100',
            'description'  => 'sometimes|required|string',
            'domain_name'  => 'sometimes|required|string',
            'logo'         => 'sometimes|nullable|mimes:jpeg,jpg,png,webp|max:2048',
            'icon'         => ['sometimes', 'nullable', 'mimes:jpeg,jpg,png,webp', new ImageGuideline('icon')],
            'image'        => ['sometimes', 'nullable', 'mimes:jpeg,jpg,png,webp', new ImageGuideline('hero_site')],
            'status'       => 'sometimes|required|boolean:true,false',
            'latitude'     => 'sometimes|required|required_with:longitude|between:-90,90',
            'longitude'    => 'sometimes|required|required_with:latitude|between:-90,90',
            'pin_code'     => 'sometimes|required|numeric',
            'is_hot_place' => 'sometimes|required|boolean:true,false',
            'speciality'   => 'sometimes|required|json',
            'rules'        => 'sometimes|required|json',
            'social_media' => 'sometimes|required|json',
            'meta_data'    => 'sometimes|required|json',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $site = Site::find($request->id);
        $input = $request->except('categories');
        $uploadPath = config('constants.upload_path.site');

        foreach (['logo', 'icon', 'image'] as $field) {
            if ($image = $request->file($field)) {
                $rawPath = $site->getRawOriginal($field);
                if ($rawPath && Storage::exists($rawPath)) {
                    Storage::delete($rawPath);
                }
                $input[$field] = uploadFile($image, $uploadPath)['path'];
            }
        }

        // The form sends meta_data back whole. Google's place and the other
        // names of a site are written by the location commands, not typed
        // here, so an edit that does not mention them keeps them.
        if ($request->filled('meta_data')) {
            $incoming = json_decode($request->input('meta_data'), true);
            $current  = is_array($site->meta_data) ? $site->meta_data : [];
            if (is_array($incoming)) {
                foreach (['google', 'aliases'] as $kept) {
                    if (! array_key_exists($kept, $incoming) && array_key_exists($kept, $current)) {
                        $incoming[$kept] = $current[$kept];
                    }
                }
                $input['meta_data'] = $incoming;
            }
        }

        // A position typed here is a person's: drop the note that it was only
        // estimated from the bus route (routes:place-stops), so the route
        // commands trust it from now on.
        $moved = ($request->filled('latitude') && (float) $request->input('latitude') != (float) $site->latitude)
            || ($request->filled('longitude') && (float) $request->input('longitude') != (float) $site->longitude);
        if ($moved) {
            $meta = $input['meta_data'] ?? (is_array($site->meta_data) ? $site->meta_data : []);
            if (isset($meta['position'])) {
                unset($meta['position']);
                $input['meta_data'] = $meta;
            }
        }

        $site->update($input);

        if ($request->has('categories')) {
            $site->categories()->sync($request->input('categories'));
        }

        return $this->sendResponse($site, 'Site updated successfully...!');
    }

    public function deleteSite(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|exists:sites,id',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $site = Site::find($request->id);

        if (!$site) {
            return $this->sendError('Empty', [], 404);
        }

        foreach (['logo', 'icon', 'image'] as $field) {
            $rawPath = $site->getRawOriginal($field);
            if ($rawPath && Storage::exists($rawPath)) {
                Storage::delete($rawPath);
            }
        }

        $site->delete();

        return $this->sendResponse($site, 'Site deleted successfully...!');
    }

    // ── Admin Submission Review ───────────────────────────────────────────────

    public function pendingSubmissions(Request $request)
    {
        $sites = Site::where('submission_status', 'pending')
            ->with(['categories:id,name,mr_name,code', 'user:id,name,email'])
            ->latest()
            ->paginateSafe();

        // Places shared by travellers carry who added and confirmed them, their
        // photos and what is nearby, for the review card.
        app(CommunityReview::class)->describe($sites->getCollection());

        return $this->sendResponse($sites, 'Pending site submissions fetched.');
    }

    /**
     * List all submissions with optional status/search filter.
     * POST /api/v2/admin/allSubmissions
     */
    public function allSubmissions(Request $request)
    {
        $query = Site::with(['categories:id,name,mr_name,code', 'user:id,name,email'])->latest();

        if ($request->filled('submission_status')) {
            $query->where('submission_status', $request->submission_status);
        }

        if ($request->filled('search')) {
            $query->where('name', 'like', '%' . $request->search . '%');
        }

        $sites = $query->paginateSafe();

        app(CommunityReview::class)->describe($sites->getCollection());

        return $this->sendResponse($sites, 'Submissions fetched.');
    }

    /**
     * Approve a site submission — makes it live.
     * POST /api/v2/admin/approveSite
     */
    public function approveSite(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|numeric|exists:sites,id',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $site = Site::find($request->id);

        // A place a traveller shared is nobody's business: no primary flag, no
        // vendor message — its contributor and confirmers are paid instead.
        if (CommunityMeta::isCommunity($site)) {
            $result = app(CommunityReview::class)->approve($site);

            // A duplicate merged into another place: its people are paid
            // when that place is approved, not here as well.
            if (!$result['ok']) {
                return $this->sendError(
                    'This place was merged into another as a duplicate. Approve the place it was merged into instead.',
                    ['reason' => $result['reason']],
                    422
                );
            }

            return $this->sendResponse(
                $result['site'],
                'Place approved and is now live. Its contributors have been rewarded.'
            );
        }

        $site->update([
            'submission_status' => 'approved',
            'status'            => true,
            'rejection_reason'  => null,
        ]);

        // A vendor's first approved site becomes their primary business location, so they
        // never have to set it manually. Subsequent sites are branches until changed via
        // setPrimarySite. See docs/VENDOR_PRODUCTS_DESIGN.md §2.3.
        if ($site->user_id && !Site::ownedBy($site->user_id)->where('is_primary', true)->exists()) {
            $site->update(['is_primary' => true]);
        }

        app(VendorNotifier::class)->siteApproved($site);

        return $this->sendResponse($site->fresh(), 'Site approved and is now live.');
    }

    /**
     * Reject a site submission with a reason.
     * POST /api/v2/admin/rejectSite
     */
    public function rejectSite(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id'               => 'required|numeric|exists:sites,id',
            'rejection_reason' => 'required|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $site = Site::find($request->id);

        // A shared place: nobody is paid, and the person who shared it is told why.
        if (CommunityMeta::isCommunity($site)) {
            return $this->sendResponse(
                app(CommunityReview::class)->reject($site, $request->rejection_reason),
                'Place rejected. The person who shared it has been told why.'
            );
        }

        $site->update([
            'submission_status' => 'rejected',
            'status'            => false,
            'rejection_reason'  => $request->rejection_reason,
        ]);

        app(VendorNotifier::class)->siteRejected($site, $request->rejection_reason);

        return $this->sendResponse($site, 'Site rejected. User has been notified of the reason.');
    }

    /**
     * Fold a shared place into the place it duplicates.
     * POST /admin/v2/mergeSite  {site_id, into_site_id}
     *
     * `site_id` must be a community place waiting for review; `into_site_id`
     * any other place that is not rejected. See CommunityReview::merge.
     */
    public function mergeSite(MergeSiteRequest $request)
    {
        $result = app(CommunityReview::class)->merge(
            $request->integer('site_id'),
            $request->integer('into_site_id')
        );

        if (!$result['ok']) {
            return $this->sendError(
                $result['reason'] === 'not_pending_community'
                    ? 'Only a shared place that is waiting for review can be merged.'
                    : 'Choose another place to merge into — not this one, and not a rejected one.',
                ['reason' => $result['reason']],
                422
            );
        }

        return $this->sendResponse(
            ['site' => $result['site']->fresh(), 'into' => $result['into']->fresh()],
            'Merged. The person who shared it has been told.'
        );
    }

    /**
     * Businesses awaiting a verification decision (M3).
     * POST /admin/v2/pendingVerifications
     *
     * Separate from pendingSubmissions on purpose: listing approval and verification are
     * independent decisions — a live site can still be waiting on its badge.
     */
    public function pendingVerifications(Request $request)
    {
        $sites = Site::where('verification_status', 'pending')
            ->with(['categories:id,name,mr_name,code', 'user:id,name,email'])
            ->latest('updated_at')
            ->paginateSafe();

        $sites->getCollection()->each->makeVisible(['reg_number', 'reg_doc']);

        return $this->sendResponse($sites, 'Pending verifications fetched.');
    }

    /**
     * Decide a business verification — grants or refuses the Verified badge (M3).
     * POST /admin/v2/verifySiteRegistration  {id, decision: verified|rejected, note?}
     *
     * Manual review: there is no free official Udyam API, so an admin checks the
     * certificate against the number. Rejecting verification does NOT touch the listing
     * itself — submission_status is a separate axis.
     */
    public function verifySiteRegistration(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id'       => 'required|numeric|exists:sites,id',
            'decision' => 'required|in:verified,rejected',
            'note'     => 'required_if:decision,rejected|nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $site = Site::find($request->id);

        if ($site->verification_status !== 'pending') {
            return $this->sendError('Only pending verifications can be decided.', '', 422);
        }

        if ($request->decision === 'verified') {
            $site->update([
                'verification_status' => 'verified',
                'verified_at'         => now(),
            ]);
            app(VendorNotifier::class)->siteVerified($site);
        } else {
            $site->update([
                'verification_status' => 'rejected',
                'verified_at'         => null,
                'meta_data'           => array_merge($site->meta_data ?? [], [
                    'verification' => array_merge(($site->meta_data['verification'] ?? []), [
                        'rejected_at'   => now()->toDateTimeString(),
                        'rejected_note' => $request->note,
                    ]),
                ]),
            ]);
            app(VendorNotifier::class)->siteVerificationRejected($site, $request->note);
        }

        return $this->sendResponse(
            $site->fresh()->makeVisible(['reg_number', 'reg_doc']),
            $request->decision === 'verified'
                ? 'Business verified. The badge is now live.'
                : 'Verification rejected. The vendor has been notified.'
        );
    }
}
