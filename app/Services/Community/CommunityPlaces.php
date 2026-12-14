<?php

namespace App\Services\Community;

use App\Models\Category;
use App\Models\Site;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Share your place — the traveller's side.
 *
 * A shared place is an ordinary `sites` row with no owner (`user_id` NULL: it
 * is a public place, not the contributor's business, so it must never reach
 * vendor "My submissions", a plan's `max_sites`, or become anyone's primary
 * business on approval). The contributor, the confirmers and the payments
 * live in `meta_data.community` — see CommunityMeta.
 *
 * Same place = within `match_radius_m`, a compatible kind AND a similar name
 * (PlaceNameMatcher). Nothing is paid here; approval pays
 * (CommunityReview::approve).
 *
 * Every refusal comes back as `['ok' => false, 'reason' => …]` for the
 * controller to send as HTTP 200 with `data.reason`, so the app can say each
 * one in the reader's language.
 */
class CommunityPlaces
{
    /**
     * Kinds that are a settlement rather than a place in one. A town or a
     * village pin usually sits at its ST stand, temple or square, so one of
     * these is the same place only as another settlement: "Kunkeshwar
     * Temple" beside the Kunkeshwar village pin is the temple, not the village.
     */
    private const SETTLEMENT_CODES = [...Site::TOWN_CATEGORY_CODES, 'area'];

    public function __construct(
        private PlacesAround $around,
        private PlaceNameMatcher $names,
        private CommunityRewards $rewards,
        private CommunityReview $review,
    ) {
    }

    // ── Form options ──────────────────────────────────────────────────────

    public function options(?float $lat, ?float $lng): array
    {
        $hasPoint = $lat !== null && $lng !== null;

        $towns = Site::towns()
            ->get(['id', 'name', 'mr_name', 'latitude', 'longitude'])
            ->map(fn (Site $town) => [
                'id'          => (int) $town->id,
                'name'        => $this->clean($town->getRawOriginal('name')),
                'mr_name'     => $this->clean($town->mr_name),
                'distance_km' => $hasPoint && $town->latitude !== null && $town->longitude !== null
                    ? round(PlacesAround::metres($lat, $lng, (float) $town->latitude, (float) $town->longitude) / 1000, 1)
                    : null,
            ]);

        $towns = $hasPoint
            // Towns with no position last, then nearest first.
            ? $towns->sortBy(fn ($t) => [$t['distance_km'] === null ? 1 : 0, $t['distance_km'] ?? 0, $t['name']])
            : $towns->sortBy(fn ($t) => mb_strtolower((string) $t['name']));

        return [
            'categories' => $this->allowedCategories()
                ->map(fn (Category $c) => [
                    'id'          => (int) $c->id,
                    'code'        => $c->code,
                    // Raw, as ItineraryAssembler sends it: the accessor answers
                    // in the language of whoever asked first.
                    'name'        => $c->getRawOriginal('name'),
                    'mr_name'     => $c->mr_name,
                    'parent_code' => $c->category?->code,
                ])
                ->values()
                ->all(),
            'towns' => $towns->values()->all(),
            'rules' => [
                'min_accuracy_m'      => (int) config('community.min_accuracy_m'),
                'nearby_radius_m'     => (int) config('community.nearby_radius_m'),
                'match_radius_m'      => (int) config('community.match_radius_m'),
                'town_radius_km'      => (int) config('community.town_radius_km'),
                'max_photos'          => (int) config('community.max_photos'),
                'points'              => [
                    'place_contributed' => $this->rewards->amount('added'),
                    'place_confirmed'   => $this->rewards->amount('confirmed'),
                ],
                'daily_submissions'   => (int) config('community.daily_submissions'),
                'daily_confirmations' => (int) config('community.daily_confirmations'),
            ],
        ];
    }

    // ── "Is it one of these?" ─────────────────────────────────────────────

    /**
     * Listed places (any approved, live site — bus stops included) and
     * community places waiting for review, within `nearby_radius_m`. Never a
     * vendor's pending business, never anything rejected.
     */
    public function nearby(User $user, float $lat, float $lng): array
    {
        $rows = $this->around
            ->find(
                $lat,
                $lng,
                (float) config('community.nearby_radius_m'),
                fn ($q) => $q->where(fn ($q) => $q
                    ->where(fn ($q) => $q->approved())
                    ->orWhere(fn ($q) => $q
                        ->where('submission_status', 'pending')
                        // A business has an owner; a shared place never does.
                        ->whereNull('user_id')
                        ->whereNotNull('meta_data->community'))),
                ['categories:id,code,name,mr_name']
            )
            ->take((int) config('community.nearby_limit', 10));

        return [
            'places' => $rows->map(function (array $row) use ($user) {
                /** @var Site $site */
                $site      = $row['site'];
                $block     = CommunityMeta::of($site);
                $listed    = $site->submission_status === 'approved' && (bool) $site->status;
                $mine      = $block !== null && (int) $block['submitted_by'] === (int) $user->id;
                $confirmed = $block !== null && in_array((int) $user->id, $block['confirmer_ids'], true);

                return [
                    'id'                => (int) $site->id,
                    'name'              => $site->getRawOriginal('name'),
                    'mr_name'           => $site->mr_name ?: null,
                    'distance_m'        => (int) round($row['distance_m']),
                    'status'            => $listed ? 'listed' : 'pending',
                    'community'         => $block !== null,
                    'can_confirm'       => !$listed && $block !== null && !$mine && !$confirmed && !$user->isGuest(),
                    'mine'              => $mine,
                    'already_confirmed' => $confirmed,
                    'confirmations'     => $block === null ? 0 : count($block['confirmations']),
                    'categories'        => $this->categories($site),
                    'image'             => $site->image,
                ];
            })->values()->all(),
        ];
    }

    // ── Submit ────────────────────────────────────────────────────────────

    /**
     * @param  array<string,mixed>       $data    validated input
     * @param  array<int,UploadedFile>   $photos
     * @return array{ok:bool, reason?:string, data?:array, outcome?:string, place?:array}
     */
    public function submit(User $user, array $data, array $photos): array
    {
        $lat      = (float) $data['latitude'];
        $lng      = (float) $data['longitude'];
        $accuracy = (float) $data['accuracy_m'];

        if ($accuracy > (float) config('community.min_accuracy_m')) {
            return $this->refuse('inaccurate_location');
        }

        $category = $this->allowedCategories()->firstWhere('id', (int) $data['category_id']);

        if (!$category) {
            return $this->refuse('invalid_category');
        }

        $town = Site::towns()->whereKey((int) $data['parent_id'])->first();

        if (!$town || $town->latitude === null || $town->longitude === null
            || PlacesAround::metres($lat, $lng, (float) $town->latitude, (float) $town->longitude)
                > (float) config('community.town_radius_km') * 1000) {
            return $this->refuse('town_too_far');
        }

        $names = [trim((string) $data['name']), $data['mr_name'] ?? null];

        // Everything not rejected within the "same place" radius. Rejected
        // places never block a new submission.
        $close = $this->around->find(
            $lat,
            $lng,
            (float) config('community.match_radius_m'),
            fn ($q) => $q->where('submission_status', '!=', 'rejected'),
            ['categories:id,code,parent_id', 'categories.category:id,code']
        );

        // The same place: a kind that can be this one, and a similar name.
        // Not the village whose pin stands at this temple, nor the temple
        // beside this bus stand.
        $samePlace = fn (Site $site) => $this->sameKind($category, $site)
            && $this->names->anySimilar($names, [$site->getRawOriginal('name'), $site->mr_name]);

        // 1. Already on Tourkokan. No points: there is nothing to add.
        $listed = $close->first(fn ($row) => $row['site']->submission_status === 'approved'
            && (bool) $row['site']->status
            && $samePlace($row['site']));

        if ($listed) {
            return $this->refuse('already_listed', ['place' => [
                'id'      => (int) $listed['site']->id,
                'name'    => $listed['site']->getRawOriginal('name'),
                'mr_name' => $listed['site']->mr_name ?: null,
            ]]);
        }

        // 2. Someone else shared it and it is waiting: this person confirms it.
        $pending = $close->first(fn ($row) => $row['site']->submission_status === 'pending'
            && CommunityMeta::isCommunity($row['site'])
            && $samePlace($row['site']));

        if ($pending) {
            $block = CommunityMeta::of($pending['site']);

            if ((int) $block['submitted_by'] === (int) $user->id) {
                return $this->refuse('already_submitted');
            }

            if (in_array((int) $user->id, $block['confirmer_ids'], true)) {
                return $this->refuse('already_confirmed');
            }

            $result = $this->recordConfirmation($user, $pending['site'], $lat, $lng, $accuracy, $photos, 'already_submitted');

            return $result['ok'] ? $result + ['outcome' => 'confirmed'] : $result;
        }

        // 3. A new place.
        if ($this->submissionsToday($user) >= (int) config('community.daily_submissions')) {
            return $this->refuse('daily_limit');
        }

        $paths = $this->store(array_slice($photos, 0, (int) config('community.max_photos')));

        $site = DB::transaction(function () use ($user, $data, $lat, $lng, $accuracy, $town, $category, $close, $paths) {
            // Counted again, one request at a time: parallel submits all
            // passed the count above.
            $this->lockPerson($user);

            if ($this->submissionsToday($user) >= (int) config('community.daily_submissions')) {
                return null;
            }

            // forceFill: mr_name and mr_description are not mass-assignable.
            $site = (new Site)->forceFill([
                'name'              => trim((string) $data['name']),
                'mr_name'           => filled($data['mr_name'] ?? null) ? trim((string) $data['mr_name']) : null,
                'parent_id'         => $town->id,
                // A public place, not the contributor's business — see the class note.
                'user_id'           => null,
                // Both are NOT NULL text columns.
                'description'       => trim((string) ($data['description'] ?? '')),
                'mr_description'    => '',
                'latitude'          => $lat,
                'longitude'         => $lng,
                'status'            => false,
                'submission_status' => 'pending',
                'image'             => $paths[0] ?? null,
                'meta_data'         => ['community' => [
                    'submitted_by'        => (int) $user->id,
                    'access'              => $data['access'],
                    'accuracy_m'          => $accuracy,
                    'submitted_at'        => now()->toIso8601String(),
                    'confirmations'       => [],
                    'confirmer_ids'       => [],
                    // Anything else this close, whatever its name, for the
                    // admin to look at before approving.
                    'possible_duplicates' => $close->map(fn ($row) => (int) $row['site']->id)->values()->all(),
                    'merged_into'         => null,
                    'rewarded_at'         => null,
                ]],
            ]);
            $site->save();

            $site->categories()->attach($category->id);
            $this->addPhotos($site, $paths, 0);

            return $site;
        });

        if (!$site) {
            Storage::delete($paths);

            return $this->refuse('daily_limit');
        }

        return [
            'ok'      => true,
            'outcome' => 'submitted',
            'place'   => $this->contribution($site->fresh(['categories', 'site']), 'added', []),
        ];
    }

    // ── Confirm ───────────────────────────────────────────────────────────

    /**
     * "Yes, I'm here" from the nearby list.
     *
     * @return array{ok:bool, reason?:string, place?:array}
     */
    public function confirm(User $user, int $siteId, float $lat, float $lng, float $accuracy): array
    {
        $site  = Site::find($siteId);
        $block = $site ? CommunityMeta::of($site) : null;

        if (!$site || !$block || $site->submission_status !== 'pending') {
            return $this->refuse('not_found');
        }

        if ((int) $block['submitted_by'] === (int) $user->id) {
            return $this->refuse('own_place');
        }

        if (in_array((int) $user->id, $block['confirmer_ids'], true)) {
            return $this->refuse('already_confirmed');
        }

        // Accuracy before distance: a poor fix makes the distance meaningless.
        if ($accuracy > (float) config('community.min_accuracy_m')) {
            return $this->refuse('inaccurate_location');
        }

        if (PlacesAround::metres($lat, $lng, (float) $site->latitude, (float) $site->longitude)
            > (float) config('community.nearby_radius_m')) {
            return $this->refuse('too_far');
        }

        return $this->recordConfirmation($user, $site, $lat, $lng, $accuracy, [], 'own_place');
    }

    // ── My contributions ──────────────────────────────────────────────────

    /**
     * Places I added and places I confirmed, newest first by MY part in each
     * (when I added it, when I confirmed it), with what they paid.
     *
     * Every one of them is dated and counted towards `points_pending`; only
     * the newest `mine_limit` are listed in full.
     */
    public function mine(User $user): array
    {
        $uid  = (int) $user->id;
        $paid = $this->rewards->paidTo($uid);

        $rows = Site::whereNull('user_id')
            ->where(fn ($q) => $q
                ->where('meta_data->community->submitted_by', $uid)
                ->orWhereJsonContains('meta_data->community->confirmer_ids', $uid))
            ->get(['id', 'user_id', 'submission_status', 'created_at', 'meta_data'])
            ->map(function (Site $site) use ($uid, $paid) {
                $block = CommunityMeta::of($site);
                $role  = (int) $block['submitted_by'] === $uid ? 'added' : 'confirmed';
                $at    = $role === 'added'
                    ? $block['submitted_at']
                    : collect($block['confirmations'])->where('user_id', $uid)->pluck('at')->first();

                return [
                    'id'      => (int) $site->id,
                    'role'    => $role,
                    'at'      => $at ? Carbon::parse($at)->getTimestamp() : ($site->created_at?->getTimestamp() ?? 0),
                    'pending' => $this->pointsPending($site, $role, $paid),
                ];
            })
            ->sortByDesc('at')
            ->values();

        $shown = $rows->take((int) config('community.mine_limit', 200));
        $sites = Site::with(['categories:id,code,name,mr_name', 'site:id,name,mr_name'])
            ->whereKey($shown->pluck('id'))
            ->get()
            ->keyBy('id');

        return [
            'places'         => $shown
                ->map(fn (array $row) => $this->contribution($sites[$row['id']], $row['role'], $paid))
                ->values()
                ->all(),
            'points_earned'  => array_sum($paid),
            'points_pending' => (int) $rows->sum('pending'),
        ];
    }

    /**
     * One place as the app shows it in My contributions.
     *
     * @param  array<string,int>  $paid  this person's community payments, by key
     */
    public function contribution(Site $site, string $role, array $paid): array
    {
        $block  = CommunityMeta::of($site) ?? [];
        $status = $site->submission_status;
        $points = (int) ($paid[$this->rewards->key($role, $site->id)] ?? 0);
        $town   = $site->site;

        return [
            'id'               => (int) $site->id,
            'name'             => $site->getRawOriginal('name'),
            'mr_name'          => $site->mr_name ?: null,
            'role'             => $role,
            'status'           => $status,
            'access'           => $block['access'] ?? 'public',
            'confirmations'    => count($block['confirmations'] ?? []),
            'points'           => $points,
            'points_pending'   => $this->pointsPending($site, $role, $paid),
            'rejection_reason' => $status === 'rejected' ? $site->rejection_reason : null,
            'merged'           => ($block['merged_into'] ?? null) !== null,
            'created_at'       => $site->created_at?->toIso8601String(),
            'image'            => $site->image,
            'latitude'         => $site->latitude === null ? null : (float) $site->latitude,
            'longitude'        => $site->longitude === null ? null : (float) $site->longitude,
            'categories'       => $this->categories($site),
            'town'             => $town ? [
                'id'      => (int) $town->id,
                'name'    => $this->clean($town->getRawOriginal('name')),
                'mr_name' => $this->clean($town->mr_name),
            ] : null,
        ];
    }

    // ── Internals ─────────────────────────────────────────────────────────

    /**
     * Add this person as a confirmer of a pending community place.
     *
     * Rechecked under the row lock, because the place may have been approved,
     * merged or confirmed by this same person in another request since it was
     * read. Then, if auto-approval is on, a public place with enough people
     * behind it goes live through the same approval as an admin's — unless an
     * admin has decided it in between, which that approval checks.
     *
     * @param  array<int,UploadedFile>  $photos
     */
    private function recordConfirmation(
        User $user,
        Site $site,
        float $lat,
        float $lng,
        float $accuracy,
        array $photos,
        string $ownReason
    ): array {
        if ($this->confirmationsToday($user) >= (int) config('community.daily_confirmations')) {
            return $this->refuse('daily_limit');
        }

        $room  = max(0, (int) config('community.max_gallery') - $site->gallery()->count());
        $paths = $this->store(array_slice($photos, 0, min($room, (int) config('community.max_photos'))));

        $result = DB::transaction(function () use ($user, $site, $lat, $lng, $accuracy, $paths, $ownReason) {
            // The cap again, one request at a time: parallel confirmations of
            // different places all passed the count above. The person before
            // the place; nothing locks them the other way round.
            $this->lockPerson($user);

            if ($this->confirmationsToday($user) >= (int) config('community.daily_confirmations')) {
                return $this->refuse('daily_limit');
            }

            $locked = Site::lockForUpdate()->find($site->id);
            $block  = $locked ? CommunityMeta::of($locked) : null;

            if (!$locked || !$block || $locked->submission_status !== 'pending') {
                return $this->refuse('not_found');
            }

            if ((int) $block['submitted_by'] === (int) $user->id) {
                return $this->refuse($ownReason);
            }

            if (in_array((int) $user->id, $block['confirmer_ids'], true)) {
                return $this->refuse('already_confirmed');
            }

            $block['confirmations'][] = [
                'user_id'    => (int) $user->id,
                'latitude'   => $lat,
                'longitude'  => $lng,
                'accuracy_m' => $accuracy,
                'at'         => now()->toIso8601String(),
            ];
            $block['confirmer_ids'][] = (int) $user->id;

            CommunityMeta::put($locked, $block);
            $locked->save();

            $unused = $this->addPhotos($locked, $paths, (int) $locked->gallery()->max('sort_order') + 1);

            return ['ok' => true, 'site' => $locked, 'block' => $block, 'unused' => $unused];
        });

        // Uploaded before the lock; whatever did not end up on the place goes.
        Storage::delete($result['ok'] ? $result['unused'] : $paths);

        if (!$result['ok']) {
            return $result;
        }

        $site      = $result['site'];
        $threshold = (int) config('community.auto_approve_at');

        if ($threshold > 0
            && $result['block']['access'] === 'public'
            && count(CommunityMeta::people($result['block'])) >= $threshold) {
            $site = $this->review->approve($site, auto: true)['site'];
        }

        return [
            'ok'    => true,
            'place' => $this->contribution(
                $site->fresh(['categories', 'site']),
                'confirmed',
                $this->rewards->paidTo((int) $user->id)
            ),
        ];
    }

    /**
     * The kinds a traveller may add: live children of the allowed parents,
     * plus the allowed codes (a village, a wadi). Never a business kind.
     *
     * @return Collection<int,Category>
     */
    private function allowedCategories(): Collection
    {
        return Category::with('category:id,code')
            ->where('status', true)
            ->where(fn ($q) => $q
                ->whereIn('code', (array) config('community.allowed_codes'))
                ->orWhereHas('category', fn ($p) => $p->whereIn('code', (array) config('community.allowed_parents'))))
            ->orderBy('parent_id')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'mr_name', 'parent_id']);
    }

    /** What approval would still pay this person: nothing once paid, rejected or approved. */
    private function pointsPending(Site $site, string $role, array $paid): int
    {
        return $site->submission_status === 'pending' && (int) ($paid[$this->rewards->key($role, $site->id)] ?? 0) === 0
            ? $this->rewards->amount($role)
            : 0;
    }

    /**
     * Whether a site's kind can be the kind being shared: the same family (a
     * settlement, or the same parent — every view, every way of travelling).
     * A site of no kind at all is decided by its name alone.
     */
    private function sameKind(Category $kind, Site $site): bool
    {
        return $site->categories->isEmpty()
            || $site->categories->contains(fn (Category $c) => $this->family($c) === $this->family($kind));
    }

    private function family(Category $kind): string
    {
        return in_array($kind->code, self::SETTLEMENT_CODES, true)
            ? 'settlement'
            : ($kind->category?->code ?? $kind->code);
    }

    /**
     * Hold this person's row until the transaction ends, so their requests
     * count and write one at a time. Called first in the transaction, so its
     * reads see whatever the request before it committed.
     */
    private function lockPerson(User $user): void
    {
        DB::table('users')->where('id', $user->id)->lockForUpdate()->value('id');
    }

    private function submissionsToday(User $user): int
    {
        return Site::whereNull('user_id')
            ->where('meta_data->community->submitted_by', (int) $user->id)
            ->where('created_at', '>=', today())
            ->count();
    }

    /**
     * Confirmations this person made today. Those carried over by an admin's
     * merge are not theirs to count.
     */
    private function confirmationsToday(User $user): int
    {
        $start = today();

        return (int) Site::whereNull('user_id')
            ->whereJsonContains('meta_data->community->confirmer_ids', (int) $user->id)
            ->where('updated_at', '>=', $start)
            ->get(['id', 'meta_data'])
            ->sum(fn (Site $site) => collect(CommunityMeta::of($site)['confirmations'] ?? [])
                ->filter(fn ($c) => (int) ($c['user_id'] ?? 0) === (int) $user->id
                    && ($c['via'] ?? null) !== 'merge'
                    && !empty($c['at'])
                    && Carbon::parse($c['at'])->greaterThanOrEqualTo($start))
                ->count());
    }

    /**
     * @param  array<int,UploadedFile>  $photos
     * @return array<int,string> stored paths
     */
    private function store(array $photos): array
    {
        return array_values(array_map(
            fn (UploadedFile $photo) => uploadFile($photo, config('constants.upload_path.site'))['path'],
            array_filter($photos, fn ($p) => $p instanceof UploadedFile)
        ));
    }

    /**
     * Gallery rows for stored photos, up to the place's limit; the first of a
     * new place is its cover.
     *
     * @return array<int,string> the paths there was no room for
     */
    private function addPhotos(Site $site, array $paths, int $firstOrder): array
    {
        $room = max(0, (int) config('community.max_gallery') - $site->gallery()->count());

        foreach (array_slice($paths, 0, $room) as $i => $path) {
            $site->gallery()->create([
                'title'      => $site->getRawOriginal('name'),
                'path'       => $path,
                'is_url'     => false,
                'status'     => true,
                'sort_order' => $firstOrder + $i,
                'is_cover'   => $firstOrder === 0 && $i === 0,
            ]);
        }

        return array_slice($paths, $room);
    }

    private function categories(Site $site): array
    {
        return $site->categories->map(fn (Category $c) => [
            'code'    => $c->code,
            'name'    => $c->getRawOriginal('name'),
            'mr_name' => $c->mr_name,
        ])->values()->all();
    }

    /** As typed in by hand, without surrounding spaces (some Marathi names end in a no-break space). */
    private function clean(?string $name): ?string
    {
        $name = $name === null ? null : preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $name);

        return $name === '' ? null : $name;
    }

    private function refuse(string $reason, array $data = []): array
    {
        return ['ok' => false, 'reason' => $reason, 'data' => $data];
    }
}
