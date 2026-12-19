<?php

namespace App\Services\Trip;

use App\Models\AiConfig;
use App\Models\Category;
use App\Models\Site;
use Illuminate\Support\Collection;

/**
 * The only component that queries places.
 *
 * Everything the model is ever allowed to mention passes through here first, so
 * the set of ids it can return is bounded before the call is made. Nothing else
 * in the pipeline touches `sites`.
 */
class CandidateFetcher
{
    /**
     * Marketplace listings that are a night's stay. They can only be attached
     * to an accommodation site, so a place carrying one is already in the
     * stay search — this is what tells the bookable ones apart.
     */
    public const STAY_LISTING_CODES = ['room_night', 'stay_package'];

    /**
     * Places near a base point that match the traveller's interests.
     *
     * @param  array<int,string>  $categoryCodes  category codes; empty = every
     *                                            interest (see orInterests)
     * @param  array<int,int>     $excludeIds     ids already in the cart
     * @param  bool               $listedStaysFirst  rank places with a live
     *                                              stay listing above the rest
     */
    public function nearby(
        float $lat,
        float $lng,
        array $categoryCodes = [],
        float $radiusKm = 40,
        array $excludeIds = [],
        ?int $limit = null,
        bool $listedStaysFirst = false
    ): Collection {
        $limit ??= (int) AiConfig::get('candidate_limit', 60);
        $categoryCodes = $this->orInterests($categoryCodes);

        return $this->baseQuery()
            ->when($categoryCodes !== [], fn ($q) => $q->whereHas(
                'categories',
                fn ($c) => $c->whereIn('code', $categoryCodes)
            ))
            ->when($excludeIds !== [], fn ($q) => $q->whereNotIn('sites.id', $excludeIds))
            ->selectRaw(
                'sites.*, (6371 * acos(LEAST(1, cos(radians(?)) * cos(radians(latitude))'
                . ' * cos(radians(longitude) - radians(?)) + sin(radians(?))'
                . ' * sin(radians(latitude))))) AS distance_km',
                [$lat, $lng, $lat]
            )
            ->having('distance_km', '<=', $radiusKm)
            // A place a traveller can actually book — a live room or stay
            // package from a vendor answering enquiries — before one that is
            // only on the map. Only asked for by the stay search.
            ->when($listedStaysFirst, fn ($q) => $q->orderByRaw(
                'CASE WHEN ' . $this->hasLiveStayListing() . ' THEN 0 ELSE 1 END',
                self::STAY_LISTING_CODES
            ))
            // Verified businesses first — this is also where a paid plan's
            // priority placement will hook in, without re-architecting.
            ->orderByRaw("CASE WHEN verification_status = 'verified' THEN 0 ELSE 1 END")
            ->orderBy('distance_km')
            ->limit($limit)
            ->get();
    }

    /**
     * The codes to search when the traveller named none: every kind of place
     * the form offers as an interest (`interestOptions()`).
     *
     * "No interests" used to mean "any category", and the heaviest categories
     * near a town are not places to visit — the grampanchayat office, the
     * school, the village row itself, all sitting on the taluka centre. So
     * the step-2 picker for Malvan opened on the Grampanchayat office, and a
     * plan could send someone to it. Codes the traveller did choose are used
     * exactly as given.
     *
     * Only when no interest is configured at all does this fall back to any
     * category: an empty planner helps nobody.
     *
     * Not memoised: the controllers holding this fetcher can outlive a
     * request under Octane, and an admin's change to the interest parents
     * must not wait for a worker restart. aroundMany() resolves it once per
     * search.
     *
     * @param  array<int,string>  $codes
     * @return array<int,string>
     */
    private function orInterests(array $codes): array
    {
        return $codes !== [] ? $codes : array_column($this->interestOptions(), 'code');
    }

    /**
     * "This site has a live stay listing", as SQL — Product::live() for one
     * site: approved, not deleted, inside its availability window. The site
     * itself is already held to approved and on by the destination rule.
     */
    private function hasLiveStayListing(): string
    {
        $codes = implode(', ', array_fill(0, count(self::STAY_LISTING_CODES), '?'));

        return 'EXISTS (SELECT 1 FROM products p'
            . ' JOIN product_categories pc ON pc.id = p.product_category_id'
            . ' WHERE p.site_id = sites.id'
            . " AND p.status = 'approved'"
            . ' AND p.deleted_at IS NULL'
            . " AND pc.code IN ({$codes})"
            . ' AND (p.available_from IS NULL OR p.available_from <= NOW())'
            . ' AND (p.available_to IS NULL OR p.available_to >= NOW()))';
    }

    /**
     * Candidates around several towns at once, for a multi-town trip.
     *
     * Each town is searched in turn and the results merged, rather than taking
     * one radius big enough to cover them all — a 90km circle drawn around
     * Kudal would reach half the district and the nearest places would crowd
     * out everything near the second town.
     *
     * @param  Collection<int,Site>  $anchors
     * @param  array<int,string>     $categoryCodes  empty = every interest
     * @param  array<int,int>        $excludeIds
     * @param  int|null              $limit  overrides the model's candidate
     *                                       budget. Browsing is not bounded by
     *                                       what fits in a prompt, and a place
     *                                       picked beyond the 60th is still
     *                                       honoured: planFromCart loads the
     *                                       cart by id, not from this list.
     */
    public function aroundMany(
        Collection $anchors,
        array $categoryCodes = [],
        float $radiusKm = 40,
        array $excludeIds = [],
        ?int $limit = null,
        bool $listedStaysFirst = false
    ): Collection {
        $total = $limit ?? (int) AiConfig::get('candidate_limit', 60);

        if ($anchors->isEmpty()) {
            return collect();
        }

        // Resolved once here rather than once per town in nearby().
        $categoryCodes = $this->orInterests($categoryCodes);

        $located = $anchors->filter(fn ($a) => $a->latitude !== null && $a->longitude !== null)->values();
        if ($located->isEmpty()) {
            return collect();
        }

        // An even share each, so a three-town trip does not arrive as one town
        // with two footnotes.
        $share = max(1, (int) ceil($total / $located->count()));
        $found = collect();
        $search = fn (Site $anchor, int $limit, Collection $found) => $this->nearby(
            (float) $anchor->latitude,
            (float) $anchor->longitude,
            $categoryCodes,
            $radiusKm,
            array_merge($excludeIds, $found->pluck('id')->all()),
            $limit,
            $listedStaysFirst,
        );

        foreach ($located as $anchor) {
            $found = $found->concat($search($anchor, $share, $found));
        }

        // What a quiet town could not use goes to the others. Without this,
        // adding a town with few places made the count go DOWN: its share was
        // taken from the busy towns and then left empty.
        foreach ($located as $anchor) {
            if ($found->count() >= $total) {
                break;
            }
            $found = $found->concat($search($anchor, $total - $found->count(), $found));
        }

        return $found->take($total)->values();
    }

    /**
     * Places on the way between towns visited one after another.
     *
     * The search around each town finds what is near it; a beach 10 km off
     * the road halfway between two towns can be too far from both to make
     * either town's share. This looks along each stretch instead, keeping
     * only places within $withinKm of the straight line between the towns.
     *
     * @param  Collection<int,Site>  $towns  in the order they are visited
     * @param  array<int,string>     $categoryCodes
     * @param  array<int,int>        $excludeIds
     */
    public function alongTheWay(
        Collection $towns,
        array $categoryCodes = [],
        float $withinKm = 12,
        array $excludeIds = [],
        int $limit = 8
    ): Collection {
        $towns = $towns
            ->filter(fn ($t) => $t->latitude !== null && $t->longitude !== null)
            ->values();
        $found = collect();

        for ($i = 0; $i < $towns->count() - 1 && $found->count() < $limit; $i++) {
            $a = [(float) $towns[$i]->latitude, (float) $towns[$i]->longitude];
            $b = [(float) $towns[$i + 1]->latitude, (float) $towns[$i + 1]->longitude];
            $half = TownOrder::km($a[0], $a[1], $b[0], $b[1]) / 2;

            // Next-door towns have no "way" between them worth searching.
            if ($half < $withinKm) {
                continue;
            }

            $near = $this->nearby(
                ($a[0] + $b[0]) / 2,
                ($a[1] + $b[1]) / 2,
                $categoryCodes,
                $half + $withinKm,
                array_merge($excludeIds, $found->pluck('id')->all()),
                200,
            )->filter(fn ($site) => self::offLine(
                [(float) $site->latitude, (float) $site->longitude], $a, $b
            ) <= $withinKm);

            $found = $found->concat($near->take($limit - $found->count()));
        }

        return $found->values();
    }

    /**
     * Km from a point to the straight line between two others, on a flat
     * map: plenty for a district, where the error is metres.
     *
     * @param  array{0: float, 1: float}  $p
     * @param  array{0: float, 1: float}  $a
     * @param  array{0: float, 1: float}  $b
     */
    private static function offLine(array $p, array $a, array $b): float
    {
        $kx = 111.32 * cos(deg2rad(($a[0] + $b[0]) / 2));
        $ky = 110.57;

        [$px, $py] = [($p[1] - $a[1]) * $kx, ($p[0] - $a[0]) * $ky];
        [$bx, $by] = [($b[1] - $a[1]) * $kx, ($b[0] - $a[0]) * $ky];

        $len = $bx * $bx + $by * $by;
        $t   = $len > 0 ? max(0, min(1, ($px * $bx + $py * $by) / $len)) : 0;

        return hypot($px - $t * $bx, $py - $t * $by);
    }

    /**
     * How many places a filter set would actually offer. The honest answer to
     * "can this trip be planned", and free — no model call, no credit.
     *
     * @param  Collection<int,Site>  $anchors
     * @param  array<int,string>     $categoryCodes
     */
    public function countAround(
        Collection $anchors,
        array $categoryCodes = [],
        float $radiusKm = 40
    ): int {
        return $this->aroundMany($anchors, $categoryCodes, $radiusKm)->count();
    }

    /**
     * The towns a trip can be based in: the `destination` sites that carry
     * coordinates, which is what the Haversine search needs.
     *
     * The `cities` table is not used — it is empty and nothing links sites to
     * it. A town here is an ordinary site tagged `city`, `district` or
     * `village`, which is how the rest of the app already models them.
     *
     * @param  array<int,string>  $codes
     */
    public function towns(array $codes = ['city', 'district']): Collection
    {
        // Deliberately WITHOUT the bus-stop exclusion that destinations get.
        // A taluka town is often an ST depot as well — Devgad carries
        // `bus_stop_type = 'Depo'` — and excluding it here dropped the
        // district's best-known town from the planner entirely. The exclusion
        // exists to keep shelters out of places-to-visit; it says nothing
        // about whether somewhere can anchor a trip.
        return $this->townQuery()
            ->whereHas('categories', fn ($c) => $c->whereIn('code', $codes))
            ->orderBy('name')
            ->get();
    }

    /**
     * The towns a trip named, by id. Resolved under the same relaxed rule as
     * `towns()` — offering a town the planner then cannot resolve is the worst
     * of both worlds, and is exactly what happened to Devgad.
     *
     * @param  array<int,int>  $siteIds
     */
    public function townsByIds(array $siteIds): Collection
    {
        if ($siteIds === []) {
            return collect();
        }

        return $this->townQuery()
            ->whereIn('sites.id', $siteIds)
            ->get()
            ->sortBy(fn ($site) => array_search($site->id, $siteIds, true))
            ->values();
    }

    /**
     * The ways into the district: stations, the airport, the ST depots.
     *
     * Unlike towns these are not required to carry coordinates, because what
     * makes them useful is the bus graph rather than distance — `route_stops`
     * knows what runs from them, and none of these rows has a latitude. They
     * are also all tagged `bus_stop_type`, which is correct: they really are
     * bus stops. That is precisely why they must not be fetched through the
     * destination rule.
     *
     * @param  array<int,string>  $codes
     */
    public function arrivalPoints(array $codes = ['railway_station', 'airport', 'msrtc']): Collection
    {
        return Site::query()
            ->where('sites.status', true)
            ->whereHas('categories', fn ($c) => $c->whereIn('code', $codes))
            // Somewhere nothing runs to is not somewhere you can arrive.
            ->whereIn('sites.id', fn ($q) => $q->select('site_id')->from('route_stops'))
            ->with(['categories:id,name,mr_name,code'])
            ->orderBy('name')
            ->get();
    }

    /** One arrival point by id, under the same relaxed rule. */
    public function arrivalPoint(?int $siteId): ?Site
    {
        if (!$siteId) {
            return null;
        }

        return $this->arrivalPoints()->firstWhere('id', $siteId);
    }

    /** A place that can anchor a trip: approved, live, and on the map. */
    private function townQuery()
    {
        return Site::query()
            ->where('sites.status', true)
            ->where('submission_status', 'approved')
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->with(['categories:id,name,mr_name,code']);
    }

    /**
     * Interests worth offering, with the number of places behind each.
     *
     * Counted live rather than listed in code, because a filter nobody can
     * satisfy is worse than a missing one: offer "Water Sport" where no site
     * carries it, the traveller picks it, and the refusal arrives after they
     * have chosen. A code only appears here once there is somewhere to send
     * them.
     *
     * Counts alone are not enough, though — the two heaviest codes in this
     * database are `village` and `grampanchayat`. Which parents count as
     * interests is a judgement, so it lives in `ai_configs`.
     *
     * @return array<int,array{code: string, name: string, mr_name: string|null, icon: string|null, places: int}>
     */
    public function interestOptions(int $minPlaces = 1): array
    {
        $parents = array_filter(array_map(
            'trim',
            explode(',', (string) AiConfig::get(
                'interest_parent_codes',
                'kokan_view,tourist_interest,sport_activity,food,accomodation,shopping'
            ))
        ));

        return Category::query()
            ->where('status', true)
            ->whereIn(
                'parent_id',
                Category::query()->whereIn('code', $parents)->select('id')
            )
            // The same definition of "somewhere you can go" the planner uses,
            // so a count here is a count the pipeline will honour.
            ->withCount(['sites as places' => fn ($q) => $this->destinations($q)])
            ->having('places', '>=', $minPlaces)
            ->orderByDesc('places')
            ->get(['id', 'code', 'name', 'mr_name', 'icon'])
            ->map(fn (Category $c) => [
                'code'    => $c->code,
                'name'    => $c->name,
                'mr_name' => $c->mr_name,
                'icon'    => $c->icon,
                'places'  => (int) $c->places,
            ])
            ->all();
    }

    /**
     * The leaf codes under a parent. Sites attach to leaves, never to the
     * parent, so "somewhere to stay" has to be expanded before it can filter.
     *
     * @return array<int,string>
     */
    public function childCodes(string $parentCode): array
    {
        return Category::query()
            ->where('status', true)
            ->whereIn(
                'parent_id',
                Category::query()->where('code', $parentCode)->select('id')
            )
            ->pluck('code')
            ->all();
    }

    /**
     * The traveller's own picks, loaded the same way so the model sees one
     * consistent shape. Ids not passing the destination filters are dropped:
     * a cart cannot smuggle in a bus shelter either.
     *
     * @param  array<int,int>  $siteIds
     */
    public function byIds(array $siteIds): Collection
    {
        if ($siteIds === []) {
            return collect();
        }

        return $this->baseQuery()
            ->whereIn('sites.id', $siteIds)
            ->get()
            // Keep the traveller's own ordering rather than the database's.
            ->sortBy(fn ($site) => array_search($site->id, $siteIds, true))
            ->values();
    }

    /**
     * Destinations only.
     *
     * `route_stops.site_id` points at `sites`, so a large share of the rows in
     * that table are bus shelters rather than places anyone wants to visit.
     * `bus_stop_type` is the discriminator and nothing else in the codebase
     * filters on it — without this clause the planner cheerfully builds a trip
     * around bus stops.
     */
    private function baseQuery()
    {
        return $this->destinations(Site::query())
            ->with(['categories:id,name,mr_name,code'])
            ->withAvg('rating', 'rate');
    }

    /**
     * The predicate on its own, so a count subquery can reuse it without
     * dragging the eager loads and the rating average along.
     */
    private function destinations($query)
    {
        return $query
            ->whereNull('bus_stop_type')
            ->where('sites.status', true)
            ->where('submission_status', 'approved')
            ->whereNotNull('latitude')
            ->whereNotNull('longitude');
    }

    /**
     * The thin projection the model is given: ids, names, coordinates and a
     * short description. No phone numbers, no prices — those are attached
     * afterwards from the live rows, never echoed back by the model.
     */
    /**
     * The same places as the app sees them.
     *
     * The pair matters: `project()` goes to the MODEL and is deliberately
     * thin — no images, no phone numbers, nothing it could echo back as if it
     * were a fact. `present()` goes to the APP, which needs the picture, the
     * Marathi name and the verified badge to draw a row.
     *
     * Identical to what the cart returns, so a browse row and a cart row are
     * the same object to the app and a list can be built once.
     */
    public function present(Collection $sites): array
    {
        // The town and the first photo, for the place card the app draws on
        // the picking map and in the list: most places have their photos in
        // the gallery rather than a main image. Loaded once for the lot.
        (new \Illuminate\Database\Eloquent\Collection($sites->filter(fn ($site) => $site instanceof Site && $site->exists)->all()))
            ->loadMissing([
                'site:id,name,mr_name',
                'gallery' => fn ($q) => $q->orderBy('id'),
            ]);

        return $sites->map(fn ($site) => [
            'id'         => (int) $site->id,
            'name'       => $site->name,
            'mr_name'    => $site->mr_name,
            // The traveller's own pasted pin. The sign test is the same
            // expression the itinerary already uses, kept here rather than in
            // either controller so a browse row, a cart row and a stop are one
            // object to the app — browse rows get `custom: false` for free.
            'custom'     => (int) $site->id < 0,
            // Only a pin has one. It is how the app asks for it to be removed,
            // since a negative id renumbers on every add.
            'key'        => $site->custom_key ?? null,
            'image'      => $site->image,
            'logo'       => $site->logo,
            // The photo a place was listed with when it has no main image,
            // in the shape the site lists send, and its town in both
            // languages, raw: the accessor answers in whichever language
            // asked first. As ItineraryAssembler::withPlaceFacts sends them.
            'gallery'    => $site->exists && $site->relationLoaded('gallery') && ($photo = $site->gallery->first())
                ? [['path' => $photo->path]]
                : [],
            'town'       => $site->exists && $site->relationLoaded('site') ? $site->site?->getRawOriginal('name') : null,
            'town_mr'    => $site->exists && $site->relationLoaded('site') ? ($site->site?->mr_name ?: null) : null,
            // Null, not 0, when nobody has rated it.
            'rating_avg_rate' => $site->rating_avg_rate === null ? null : round((float) $site->rating_avg_rate, 1),
            'latitude'   => $site->latitude,
            'longitude'  => $site->longitude,
            'verified'   => $site->verification_status === 'verified',
            // For the Call and WhatsApp buttons on a shortlisted place, read
            // live like a stop's. A pasted pin has neither.
            'phone'      => $site->phone ?: null,
            'whatsapp'   => $site->whatsapp ?: null,
            // Both names, as the site itself and `interestOptions()` already
            // send them. `$c->name` resolves through Category's accessor,
            // which needs a language this request does not carry — so a
            // Marathi app was being handed "Beach" next to a Marathi place
            // name. The app picks the field it needs.
            'categories' => $site->categories->map(fn ($c) => [
                'code'    => $c->code,
                'name'    => $c->getRawOriginal('name'),
                'mr_name' => $c->mr_name,
            ])->all(),
        ])->all();
    }

    public function project(Collection $sites): array
    {
        return $sites->map(fn ($site) => [
            'site_id'     => (int) $site->id,
            'name'        => $site->getRawOriginal('name'),
            'categories'  => $site->categories->pluck('code')->all(),
            'lat'         => (float) $site->latitude,
            'lng'         => (float) $site->longitude,
            'about'       => \Illuminate\Support\Str::limit(strip_tags((string) $site->description), 160),
        ])->all();
    }
}
