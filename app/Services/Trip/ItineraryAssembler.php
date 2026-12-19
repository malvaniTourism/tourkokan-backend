<?php

namespace App\Services\Trip;

use App\Models\AiConfig;
use App\Models\Product;
use App\Models\Site;
use Illuminate\Support\Collection;

/**
 * The security boundary, and the last thing that runs before a user sees a plan.
 *
 * The model returns an ordering and some prose. This throws away everything
 * else it said, checks every id against the set that was actually offered, and
 * rebuilds each stop from the live row. That is why a phone number in a
 * finished itinerary is the one currently in the database rather than one a
 * model reproduced from its input — and why a hallucinated place cannot reach
 * a traveller even if the model invents one.
 */
class ItineraryAssembler
{
    public function __construct(private LegResolver $legs)
    {
    }

    /**
     * @param  array<string,mixed>  $raw              what the model returned
     * @param  array<int,int>       $allowedSiteIds   what it was offered
     * @param  array<int,int>       $requiredSiteIds  the traveller's own picks
     *
     * @return array{
     *     ok: bool,
     *     itinerary: array<string,mixed>|null,
     *     dropped: array<int,int>,
     *     reason: string|null,
     *     sites_used: int
     * }
     */
    public function assemble(
        array $raw,
        array $allowedSiteIds,
        int $days,
        array $requiredSiteIds = [],
        ?string $arrivalStart = null,
        /** Site models that were never saved — the traveller's own pins. */
        $extraSites = null,
        /** The range this group can manage. Must be the one the prompt stated. */
        ?Pacing $pacing = null,
        /**
         * The places the traveller may sleep, when they asked for a stay:
         * null when they did not, [] when they did and none is near enough.
         *
         * @var array<int,int>|null
         */
        ?array $stayIds = null,
        /**
         * The towns the traveller chose, each needing a stop. Empty when the
         * trip has no chosen towns, such as a cart planned from its first pick.
         *
         * @var Collection<int,Site>|null
         */
        ?Collection $towns = null,
        /**
         * The towns are in the order the trip should follow (worked out from
         * where they arrive), so the days are put back into that order.
         */
        bool $townsInOrder = false,
    ): array {
        // Handed in by the planner, which gave the prompt the same object.
        // Reading the config here instead is how the enforcer and the
        // instruction drift apart — see Pacing.
        $pacing    = $pacing ?? Pacing::default();
        $minPerDay = $pacing->minPerDay;
        $maxPerDay = $pacing->maxPerDay;

        $allowed = array_flip($allowedSiteIds);
        $stays   = array_flip($stayIds ?? []);
        $dropped = [];
        $usedIds = [];
        $clean   = [];
        // Where the model put each night, keyed by the index in $clean.
        $nights  = [];

        foreach ($raw['days'] ?? [] as $day) {
            $stops = [];
            $stay  = null;

            foreach ($day['stops'] ?? [] as $stop) {
                $id = (int) ($stop['site_id'] ?? 0);

                // Rule 2: a stranger is dropped and counted, never shown.
                if ($id === 0 || !isset($allowed[$id])) {
                    $dropped[] = $id;
                    continue;
                }

                // A place to sleep closes the day rather than filling it: it
                // is held aside, outside the day's stop count and the
                // one-visit rule — two nights in one homestay is one place
                // used twice, and that is the point of it.
                if (isset($stays[$id])) {
                    $stay = [
                        'site_id' => $id,
                        'arrive'  => $this->time($stop['arrive'] ?? null),
                        'note'    => (string) ($stop['note'] ?? ''),
                    ];
                    continue;
                }

                // Past the day's limit the rest is ignored, as before — but
                // read on, because the stay is usually the last thing listed.
                if (count($stops) >= $maxPerDay) {
                    continue;
                }

                // A repeat across days is a drop too — one visit per place.
                if (in_array($id, $usedIds, true)) {
                    $dropped[] = $id;
                    continue;
                }

                $usedIds[] = $id;
                $stops[]   = [
                    'site_id' => $id,
                    'arrive'  => $this->time($stop['arrive'] ?? null),
                    'depart'  => $this->time($stop['depart'] ?? null),
                    'note'    => (string) ($stop['note'] ?? ''),
                ];
            }

            if ($stops === []) {
                continue;
            }

            if ($stay !== null) {
                $nights[count($clean)] = $stay;
            }

            $clean[] = [
                'day'   => count($clean) + 1,
                'theme' => (string) ($day['theme'] ?? ''),
                'stops' => $stops,
            ];
        }

        // Somewhere to visit, as opposed to somewhere to sleep. The top-ups
        // below draw only from these, or a booked homestay — which is also a
        // required pick — would be dropped into the middle of an afternoon.
        $sightIds = array_values(array_diff(array_keys($allowed), $stayIds ?? []));

        // Rule 5: a thin day is a failure, not something to paper over. The
        // caller returns the credit rather than showing a two-stop "3-day trip".
        if ($clean === []) {
            return $this->fail($dropped, 'no_valid_stops');
        }

        // The model is told the town order; this is what holds it to it. Done
        // before the arrival shift, so day one is the day in the first town.
        if ($townsInOrder && $towns !== null && $towns->count() > 1) {
            [$clean, $nights] = $this->inTownOrder($clean, $nights, $towns, $extraSites);
        }

        // A traveller still on a train at 17:54 cannot make two stops that
        // evening, so day one is shifted to when they actually arrive and is
        // exempt from the daily minimum. Enforced here rather than trusted to
        // the model, like every other fact in this file.
        if ($arrivalStart !== null) {
            $before = array_column($clean[0]['stops'], 'site_id');
            $kept   = $this->afterArrival($clean[0]['stops'], $arrivalStart);

            // A stop cut for being before the train got in is NOT used, and
            // leaving it in the tally hid it from `$spare` — so the top-up
            // below could not offer back the very places it had just removed,
            // and a late arrival made a thin day unfillable.
            $cut     = array_diff($before, array_column($kept, 'site_id'));
            $usedIds = array_values(array_diff($usedIds, $cut));

            $clean[0]['stops'] = $kept;

            // Nothing survives the arrival time: earliest_start is past the
            // hour the day ends, so there is no time to fill and no plan to
            // give. Saying so beats handing over a day that is empty by
            // construction.
            if ($kept === []) {
                return $this->fail($dropped, 'arrival_after_day_end');
            }
        }

        // A traveller who picks three places for two days has asked for
        // something their own picks cannot satisfy: two days need four stops.
        // The gap is meant to come from `suggested`, and the prompt says so —
        // but a model that ignores it used to cost the whole plan, and the
        // traveller got nothing after a real call had already been paid for.
        //
        // So fill the short day here instead, from the same vetted list the
        // model was offered. Nothing is invented: every added place was already
        // allowed, is nearest to what that day already holds, and is rebuilt
        // from its live row like every other stop.
        $clean = $this->fillThinDays(
            $clean, $sightIds, $usedIds, $requiredSiteIds, $minPerDay, $arrivalStart,
            $extraSites
        );

        // Every town they chose gets at least one stop. The model is told so,
        // but a plan that left Devgad out entirely was sold as "Malvan and
        // Devgad" — so it is enforced here, from the same vetted list.
        if ($towns !== null && $towns->count() > 1) {
            $clean = $this->coverTowns(
                $clean, $sightIds, $usedIds, $requiredSiteIds, $towns, $maxPerDay, $extraSites
            );
        }

        foreach ($clean as $index => $day) {
            $exempt = $arrivalStart !== null && $index === 0;

            // Still short after the top-up means the offered list was genuinely
            // too small. That is a real failure and is still reported as one.
            if (!$exempt && count($day['stops']) < $minPerDay) {
                return $this->fail($dropped, 'day_too_thin');
            }
        }

        if (count($clean) < $days) {
            return $this->fail($dropped, 'fewer_days_than_requested');
        }

        // Last, so nothing above can push a stop in after the night's stay.
        if (!empty($stayIds)) {
            $clean = $this->attachStays($clean, $nights, $stayIds, $days, $extraSites);
        }

        // Read out of the plan rather than off the running tally: whatever an
        // earlier stage dropped, added or shifted, this is the set the
        // traveller will actually be given — so the guarantee and the logged
        // figure are both structurally honest.
        $inPlan = collect($clean)->flatMap(fn ($d) => array_column($d['stops'], 'site_id'))->all();

        // Every place the traveller personally picked must have survived.
        $missing = array_diff($requiredSiteIds, $inPlan);
        if ($missing !== []) {
            return $this->fail($dropped, 'picked_place_missing');
        }

        $itinerary = $this->withPlaceFacts(
            $this->rehydrate($raw, $clean, $extraSites, $requiredSiteIds)
        );

        // They asked where to sleep and there is nowhere near their towns. A
        // code, not a sentence, so the app says it in the reader's language.
        if ($stayIds === []) {
            $itinerary['notices'] = ['no_stay_nearby'];
        }

        return [
            'ok'         => true,
            'itinerary'  => $itinerary,
            'dropped'    => $dropped,
            'reason'     => null,
            // Distinct places: a homestay slept in twice is one place.
            'sites_used' => count(array_unique($inPlan)),
        ];
    }

    /**
     * Rebuild the plan from our own rows. The model's ordering and prose are
     * kept; every fact is re-read from the database.
     *
     * Public because a traveller's own edits go through it too (TripEditor):
     * an edited plan is an ordering like the model's, and its stops, legs and
     * facts are rebuilt the same way.
     */
    public function rehydrate(
        array $raw,
        array $clean,
        $extraSites = null,
        array $requiredSiteIds = []
    ): array {
        // Which stops the traveller chose themselves. The badge used to be
        // read off the live cart, which a saved trip no longer has — so a plan
        // reopened from My Trips lost every YOURS marker it was shown with.
        $picked = array_flip(array_map('intval', $requiredSiteIds));

        $ids = collect($clean)->flatMap(fn ($d) => array_column($d['stops'], 'site_id'))->all();

        /** @var Collection<int,Site> $sites */
        $sites = Site::whereIn('id', $ids)
            ->with(['categories:id,name,mr_name,code'])
            ->get()
            ->keyBy('id');

        // The traveller's own pins carry negative ids and have no row to
        // read, so they arrive already built. Merged in here rather than
        // special-cased below, so everything downstream — the legs, the
        // ordering, the shape of a stop — treats them like any other place.
        if ($extraSites) {
            foreach ($extraSites as $extra) {
                $sites->put((int) $extra->id, $extra);
            }
        }

        $days = [];

        foreach ($clean as $day) {
            $stops = [];
            $ordered = [];

            foreach ($day['stops'] as $stop) {
                $site = $sites->get($stop['site_id']);
                if (!$site) {
                    continue;
                }

                $ordered[] = $site;
                $stops[]   = [
                    'arrive' => $stop['arrive'],
                    'depart' => $stop['depart'],
                    'note'   => $this->prose($stop['note'], $sites),
                    // Where they sleep that night, so the app can say so.
                    'stay'   => (bool) ($stop['stay'] ?? false),
                    'site'   => [
                        'id'         => (int) $site->id,
                        'name'       => $site->name,
                        'mr_name'    => $site->mr_name,
                        'custom'     => (int) $site->id < 0,
                        // Their own choice, not the model's suggestion.
                        'picked'     => isset($picked[(int) $site->id]),
                        // Both names, field for field with
                        // CandidateFetcher::present(), so a browse row, a cart
                        // row and a stop are the same object to the app.
                        // getRawOriginal is load-bearing: `$c->name` resolves
                        // through Category's accessor against the generating
                        // account's language, and this payload is STORED — so
                        // whichever language planned the trip was frozen into
                        // it and shown to every later reader. The accessor
                        // could not even find the Marathi name here, because
                        // mr_name was not selected, so every saved itinerary
                        // carried English.
                        'categories' => ((int) $site->id < 0
                            ? collect()
                            : $site->categories)->map(fn ($c) => [
                            'code'    => $c->code,
                            'name'    => $c->getRawOriginal('name'),
                            'mr_name' => $c->mr_name,
                        ])->all(),
                        'latitude'   => $site->latitude,
                        'longitude'  => $site->longitude,
                        'image'      => $site->image,
                        'logo'       => $site->logo,
                        // Straight from the live row, never from the model.
                        'phone'      => $site->phone,
                        'whatsapp'   => $site->whatsapp,
                        'verified'   => $site->verification_status === 'verified',
                    ],
                ];
            }

            $days[] = [
                'day'   => $day['day'],
                'theme' => $this->prose($day['theme'], $sites),
                'stops' => $stops,
                // Travel is resolved here, from route_stops — the model was
                // never asked for a bus time and never gets to state one.
                'legs'  => $this->legs->legsFor(collect($ordered)),
            ];
        }

        return [
            'trip' => [
                'title'   => $this->prose($raw['trip']['title'] ?? 'Your trip', $sites),
                'summary' => $this->prose($raw['trip']['summary'] ?? '', $sites),
                'days'    => count($days),
            ],
            'days'     => $days,
            'warnings' => array_values(array_map(
                fn ($w) => $this->prose($w, $sites),
                array_filter((array) ($raw['warnings'] ?? []), 'is_string')
            )),
        ];
    }

    /**
     * What a place card shows that a plan did not carry: the town a place
     * belongs to, its rating and a photo.
     *
     * The app draws each listed stop with the same card its site lists use,
     * and that card is built around exactly these. Read live, by id, for the
     * same reason every other fact here is: a rating moves and a photo gets
     * added after the plan was made. Public because a SAVED plan is stored
     * without them — `getTrip` runs it on the way out, so trips planned before
     * this existed show the full card too, and none goes stale.
     *
     * The traveller's pasted pins have no row and are left as they are.
     *
     * @param  array<string,mixed>  $itinerary
     * @return array<string,mixed>
     */
    /**
     * Where the place is now. A plan keeps the position each place had when
     * it was planned; positions are corrected since (and those taken from
     * Google are asked again every month, see sites:google-refresh), so the
     * plan's map shows the place's own, never the copy. Nothing when the
     * place has no position: the plan's copy is better than none.
     *
     * @return array{latitude?: string, longitude?: string}
     */
    public static function position(Site $site): array
    {
        if (!is_numeric($site->latitude) || !is_numeric($site->longitude)
            || ((float) $site->latitude == 0.0 && (float) $site->longitude == 0.0)) {
            return [];
        }

        return ['latitude' => (string) $site->latitude, 'longitude' => (string) $site->longitude];
    }

    public function withPlaceFacts(array $itinerary): array
    {
        $ids = collect($itinerary['days'] ?? [])
            ->flatMap(fn ($day) => collect($day['stops'] ?? [])->pluck('site.id'))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return $itinerary;
        }

        $sites = Site::whereIn('id', $ids)
            ->with([
                'site:id,name,mr_name',
                // Oldest first: the photo a place was listed with, not
                // whichever upload happens to be newest.
                'gallery' => fn ($q) => $q->orderBy('id'),
            ])
            ->withAvg('rating', 'rate')
            ->get()
            ->keyBy('id');

        // The cheapest live room or stay package at each place, so a night's
        // stay reads "From ₹2,000 / night" — the marketplace listing behind
        // it, priced the way the listing itself shows it.
        $stayFrom = Product::live()
            ->whereIn('products.site_id', $ids)
            ->whereHas('productCategory', fn ($q) => $q->whereIn(
                'code', CandidateFetcher::STAY_LISTING_CODES
            ))
            ->with('defaultVariant')
            ->get()
            ->map(fn (Product $p) => [
                'site_id' => (int) $p->site_id,
                'price'   => $p->price,
                'unit'    => $p->unit ?: 'per_night',
            ])
            ->filter(fn ($l) => $l['price'] !== null && (float) $l['price'] > 0)
            ->sortBy(fn ($l) => (float) $l['price'])
            ->groupBy('site_id')
            ->map(fn ($l) => $l->first());

        foreach ($itinerary['days'] as $d => $day) {
            foreach ($day['stops'] ?? [] as $n => $stop) {
                $site = $sites->get((int) ($stop['site']['id'] ?? 0));

                if (!$site) {
                    continue;
                }

                $photo  = $site->gallery->first();
                $rating = $site->rating_avg_rate;
                $from   = $stayFrom->get((int) $site->id);

                $itinerary['days'][$d]['stops'][$n]['site'] = array_merge($stop['site'], self::position($site), [
                    // Both names, raw, as the stop's own name is sent: the
                    // accessor would answer in whichever language asked first.
                    'town'            => $site->site?->getRawOriginal('name'),
                    'town_mr'         => $site->site?->mr_name ?: null,
                    // Null, not 0, when nobody has rated it: the card hides a
                    // missing rating rather than call the place "★ 0".
                    'rating_avg_rate' => $rating === null ? null : round((float) $rating, 1),
                    'image'           => $site->image,
                    // One photo, in the shape the list rows carry, for the
                    // places listed with a gallery and no main image.
                    'gallery'         => $photo ? [['path' => $photo->path]] : [],
                    // Null where nothing is listed, so the card says nothing
                    // rather than guess a price.
                    'stay_from'       => $from === null ? null : [
                        'price' => round((float) $from['price'], 2),
                        'unit'  => $from['unit'],
                    ],
                ]);
            }
        }

        return $itinerary;
    }

    private function fail(array $dropped, string $reason): array
    {
        return [
            'ok'         => false,
            'itinerary'  => null,
            'dropped'    => $dropped,
            'reason'     => $reason,
            'sites_used' => 0,
        ];
    }

    /** Accept HH:MM only; anything else becomes null rather than reaching the app. */
    /**
     * Day one, moved to when the traveller is actually there.
     *
     * Everything is pushed forward by however late the arrival is, and
     * anything that no longer fits before the evening is dropped rather than
     * promised. A stop at 23:30 is not a stop.
     *
     * @param  array<int,array<string,mixed>>  $stops
     * @return array<int,array<string,mixed>>
     */
    private function afterArrival(array $stops, string $arrivalStart): array
    {
        if ($stops === []) {
            return $stops;
        }

        $first = $stops[0]['arrive'] ?? null;

        if ($first === null || $first >= $arrivalStart) {
            return $stops;
        }

        $shift = $this->minutes($arrivalStart) - $this->minutes($first);
        $lastUsefulHour = (int) AiConfig::get('day_ends_at_hour', 21) * 60;

        $moved = [];

        foreach ($stops as $stop) {
            $arrive = $this->shift($stop['arrive'] ?? null, $shift);

            if ($arrive === null || $this->minutes($arrive) > $lastUsefulHour) {
                break;
            }

            $stop['arrive'] = $arrive;
            $stop['depart'] = $this->shift($stop['depart'] ?? null, $shift);
            $moved[] = $stop;
        }

        return $moved;
    }

    /**
     * Complete any day the model left short, using places it was already given.
     *
     * Nearest-first, so a filled day stays geographically coherent rather than
     * sending the traveller across the district for the sake of a count. Stops
     * are appended after the day's last departure and never past the evening —
     * a stop at 23:30 is not a stop, the same rule arrival-shifting uses.
     *
     * @param  array<int,array<string,mixed>>  $clean
     * @param  array<int,int>                  $allowedIds
     * @param  array<int,int>                  $usedIds     grows as places are taken
     * @param  array<int,int>                  $requiredIds the traveller's own picks
     * @return array<int,array<string,mixed>>
     */
    private function fillThinDays(
        array $clean,
        array $allowedIds,
        array &$usedIds,
        array $requiredIds,
        int $minPerDay,
        ?string $arrivalStart,
        $extraSites = null,
    ): array {
        // Most plans come back whole. Decide that before touching the database,
        // or every good plan pays for a lookup only a short one needs.
        $short = false;

        foreach ($clean as $index => $day) {
            if (($arrivalStart === null || $index !== 0) && count($day['stops']) < $minPerDay) {
                $short = true;
                break;
            }
        }

        $spare = $short ? array_values(array_diff($allowedIds, $usedIds)) : [];

        if ($spare === []) {
            return $clean;
        }

        // One query for every coordinate this may need to measure against.
        $coords = Site::whereIn('id', array_merge($spare, $usedIds))
            ->get(['id', 'latitude', 'longitude'])
            ->keyBy('id');

        // A pasted pin has no row, so it came back from that query as nothing
        // and nearestTo() could neither measure from it nor to it — it fell
        // through to "the first spare", which is no choice at all. Seeded the
        // same way rehydrate() does, so the top-up measures real distances
        // whether the day it is filling is ours or theirs.
        if ($extraSites) {
            foreach ($extraSites as $extra) {
                $coords->put((int) $extra->id, $extra);
            }
        }

        $dayEndsAt = (int) AiConfig::get('day_ends_at_hour', 21) * 60;

        foreach ($clean as $index => $day) {
            // Day one after a late arrival is exempt from the minimum, so it is
            // exempt from being padded to meet it.
            if ($arrivalStart !== null && $index === 0) {
                continue;
            }

            while (count($clean[$index]['stops']) < $minPerDay && $spare !== []) {
                $last   = $clean[$index]['stops'][count($clean[$index]['stops']) - 1];
                $anchor = $coords->get($last['site_id']);

                // A place the traveller picked and the model left out comes
                // first, wherever it is: their own choice outranks proximity,
                // and leaving it out would fail the plan a few lines below
                // anyway. Only then does the nearest suggestion get a look.
                $theirs = array_values(array_intersect($spare, $requiredIds));
                $pick   = $theirs !== []
                    ? $this->nearestTo($anchor, $theirs, $coords)
                    : $this->nearestTo($anchor, $spare, $coords);

                // Leave time to get there, then a stop long enough to be worth
                // making. Both are plain defaults — the model writes the times
                // it chooses, and this is only for the stops it declined to add.
                $arrive = $this->shift($last['depart'] ?? $last['arrive'], 45);

                if ($arrive === null || $this->minutes($arrive) > $dayEndsAt) {
                    break;
                }

                $clean[$index]['stops'][] = [
                    'site_id' => $pick,
                    'arrive'  => $arrive,
                    'depart'  => $this->shift($arrive, 90),
                    // No note: the model did not write one, and inventing prose
                    // about a place is exactly what this class exists to prevent.
                    'note'    => '',
                ];

                $usedIds[] = $pick;
                $spare     = array_values(array_diff($spare, [$pick]));
            }
        }

        return $clean;
    }

    /**
     * Give every chosen town at least one stop.
     *
     * A place belongs to the chosen town it is nearest — the rule a traveller
     * would use — so a temple 30 km from Malvan and 40 from Devgad counts for
     * Malvan. A town with nothing is given the spare place nearest to it, on
     * the day that already comes closest: added at the end when that day has
     * room before evening, or else swapped for one of our own suggestions from
     * a town that keeps another stop. The traveller's own picks are never
     * swapped out. A town with no spare place of its own is left as it is —
     * there is nothing there to send them to.
     *
     * Towns may share a day. Three towns on a two-day trip is something the
     * form allows, and one stop each is a promise two days can keep.
     *
     * @param  array<int,array<string,mixed>>  $clean
     * @param  array<int,int>                  $sightIds
     * @param  array<int,int>                  $usedIds     grows as places are taken
     * @param  array<int,int>                  $requiredIds the traveller's own picks
     * @param  Collection<int,Site>            $towns
     * @return array<int,array<string,mixed>>
     */
    private function coverTowns(
        array $clean,
        array $sightIds,
        array &$usedIds,
        array $requiredIds,
        Collection $towns,
        int $maxPerDay,
        $extraSites = null,
    ): array {
        $towns = $towns
            ->filter(fn ($t) => $t->latitude !== null && $t->longitude !== null)
            ->values();

        if ($towns->count() < 2) {
            return $clean;
        }

        $coords = Site::whereIn('id', array_merge($sightIds, $usedIds))
            ->get(['id', 'latitude', 'longitude'])
            ->keyBy('id');

        // The traveller's pins have no row; measured the same way as anywhere.
        if ($extraSites) {
            foreach ($extraSites as $extra) {
                $coords->put((int) $extra->id, $extra);
            }
        }

        $townOf = function (int $siteId) use ($coords, $towns): ?int {
            $site = $coords->get($siteId);

            if (!$site || $site->latitude === null || $site->longitude === null) {
                return null;
            }

            $best   = null;
            $bestKm = INF;

            foreach ($towns as $town) {
                $km = $this->km(
                    (float) $site->latitude, (float) $site->longitude,
                    (float) $town->latitude, (float) $town->longitude,
                );

                if ($km < $bestKm) {
                    $bestKm = $km;
                    $best   = (int) $town->id;
                }
            }

            return $best;
        };

        $dayEndsAt = (int) AiConfig::get('day_ends_at_hour', 21) * 60;

        foreach ($towns as $town) {
            $townId = (int) $town->id;
            $counts = $this->stopsPerTown($clean, $townOf);

            if (($counts[$townId] ?? 0) > 0) {
                continue;
            }

            $spare = array_values(array_filter(
                array_diff($sightIds, $usedIds),
                fn ($id) => $townOf((int) $id) === $townId
            ));

            if ($spare === []) {
                continue;
            }

            $pick = $this->nearestTo($town, $spare, $coords);

            // The days, closest to this town first.
            $closest = [];
            foreach ($clean as $i => $day) {
                $closest[$i] = INF;

                foreach ($day['stops'] as $stop) {
                    $site = $coords->get($stop['site_id']);

                    if ($site && $site->latitude !== null && $site->longitude !== null) {
                        $closest[$i] = min($closest[$i], $this->km(
                            (float) $site->latitude, (float) $site->longitude,
                            (float) $town->latitude, (float) $town->longitude,
                        ));
                    }
                }
            }
            asort($closest);
            $order = array_keys($closest);

            // Room at the end of a day, before the evening.
            foreach ($order as $i) {
                $stops = $clean[$i]['stops'];

                if (count($stops) >= $maxPerDay) {
                    continue;
                }

                $end    = $stops[count($stops) - 1];
                $arrive = $this->shift($end['depart'] ?? $end['arrive'], 45);

                if ($arrive === null || $this->minutes($arrive) > $dayEndsAt) {
                    continue;
                }

                $clean[$i]['stops'][] = [
                    'site_id' => $pick,
                    'arrive'  => $arrive,
                    'depart'  => $this->shift($arrive, 90),
                    'note'    => '',
                ];
                $usedIds[] = $pick;

                continue 2;
            }

            // No room anywhere: take the place of one of our own suggestions
            // from a town that keeps another stop. Latest in the day first, so
            // the morning stays as the plan described it.
            foreach ($order as $i) {
                for ($n = count($clean[$i]['stops']) - 1; $n >= 0; $n--) {
                    $stop = $clean[$i]['stops'][$n];
                    $sid  = (int) $stop['site_id'];
                    $from = $townOf($sid);

                    if (in_array($sid, $requiredIds, true)
                        || $from === null
                        || ($counts[$from] ?? 0) < 2) {
                        continue;
                    }

                    $clean[$i]['stops'][$n] = [
                        'site_id' => $pick,
                        'arrive'  => $stop['arrive'],
                        'depart'  => $stop['depart'],
                        'note'    => '',
                    ];
                    $usedIds   = array_values(array_diff($usedIds, [$sid]));
                    $usedIds[] = $pick;

                    continue 3;
                }
            }
        }

        return $clean;
    }

    /**
     * How many stops each chosen town holds.
     *
     * @param  array<int,array<string,mixed>>  $clean
     * @return array<int,int>  town id => stops
     */
    private function stopsPerTown(array $clean, callable $townOf): array
    {
        $counts = [];

        foreach ($clean as $day) {
            foreach ($day['stops'] as $stop) {
                $town = $townOf((int) $stop['site_id']);

                if ($town !== null) {
                    $counts[$town] = ($counts[$town] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }

    /**
     * Close each night at a place to sleep.
     *
     * Every day but the last is a night. A one-day trip counts as one too: the
     * form asks every traveller about a stay, and one who answered "suggest
     * one" for a single day is staying over. The model's own choice is kept
     * when it made one; otherwise the stay nearest where the day ends is used,
     * which is also how the prompt asks the model to choose.
     *
     * @param  array<int,array<string,mixed>>  $clean
     * @param  array<int,array<string,mixed>>  $nights   the model's stays, by day index
     * @param  array<int,int>                  $stayIds
     * @return array<int,array<string,mixed>>
     */
    private function attachStays(
        array $clean,
        array $nights,
        array $stayIds,
        int $days,
        $extraSites = null,
    ): array {
        $lastNight = $days > 1 ? $days - 2 : 0;
        $nightDays = array_slice(array_keys($clean), 0, $lastNight + 1);

        // Only a night the model left open needs measuring.
        $coords = collect();
        $open   = array_filter($nightDays, fn ($i) => !isset($nights[$i]));

        if ($open !== []) {
            $ends = array_map(
                fn ($i) => $clean[$i]['stops'][count($clean[$i]['stops']) - 1]['site_id'],
                $open
            );

            $coords = Site::whereIn('id', array_merge($stayIds, $ends))
                ->get(['id', 'latitude', 'longitude'])
                ->keyBy('id');

            if ($extraSites) {
                foreach ($extraSites as $extra) {
                    $coords->put((int) $extra->id, $extra);
                }
            }
        }

        foreach ($nightDays as $i) {
            $stops  = $clean[$i]['stops'];
            $end    = $stops[count($stops) - 1];
            $after  = $end['depart'] ?? $end['arrive'];
            $chosen = $nights[$i] ?? null;

            $id = $chosen !== null
                ? (int) $chosen['site_id']
                : $this->nearestTo($coords->get($end['site_id']), $stayIds, $coords);

            // The model's check-in time when it comes after the day's last
            // stop; otherwise half an hour after leaving it.
            $arrive = $chosen['arrive'] ?? null;

            if ($arrive === null || ($after !== null && $arrive < $after)) {
                $arrive = $this->shift($after, 30);
            }

            $clean[$i]['stops'][] = [
                'site_id' => $id,
                'arrive'  => $arrive,
                // Nobody leaves their bed at a set time; the morning is the
                // next day's first stop.
                'depart'  => null,
                'note'    => (string) ($chosen['note'] ?? ''),
                'stay'    => true,
            ];
        }

        return $clean;
    }

    /**
     * The days, reordered to follow the towns.
     *
     * Each day belongs to the town most of its stops are nearest; a day
     * nowhere measurable stays after the day before it. The sort is stable,
     * so two days in one town keep the model's order. A night moves with its
     * day: the stay was chosen for where that day ends.
     *
     * @param  array<int,array<string,mixed>>  $clean
     * @param  array<int,array<string,mixed>>  $nights
     * @param  Collection<int,Site>            $towns  in the order to follow
     * @return array{0: array<int,array<string,mixed>>, 1: array<int,array<string,mixed>>}
     */
    private function inTownOrder(array $clean, array $nights, Collection $towns, $extraSites = null): array
    {
        $towns = $towns->values();
        $ids   = collect($clean)->flatMap(fn ($d) => array_column($d['stops'], 'site_id'))->all();

        $coords = Site::whereIn('id', $ids)->get(['id', 'latitude', 'longitude'])->keyBy('id');
        if ($extraSites) {
            foreach ($extraSites as $extra) {
                $coords->put((int) $extra->id, $extra);
            }
        }

        $rankOf = function (int $siteId) use ($coords, $towns): ?int {
            $site = $coords->get($siteId);

            if (!$site || $site->latitude === null || $site->longitude === null) {
                return null;
            }

            $best   = null;
            $bestKm = INF;

            foreach ($towns as $rank => $town) {
                if ($town->latitude === null || $town->longitude === null) {
                    continue;
                }

                $km = $this->km(
                    (float) $site->latitude, (float) $site->longitude,
                    (float) $town->latitude, (float) $town->longitude,
                );

                if ($km < $bestKm) {
                    $bestKm = $km;
                    $best   = $rank;
                }
            }

            return $best;
        };

        $ranks = [];
        $last  = 0;

        foreach ($clean as $i => $day) {
            $clean[$i]['stops'] = $this->stopsInTownOrder($day['stops'], $rankOf);
            $votes = [];

            foreach ($day['stops'] as $stop) {
                $rank = $rankOf((int) $stop['site_id']);
                if ($rank !== null) {
                    $votes[$rank] = ($votes[$rank] ?? 0) + 1;
                }
            }

            if ($votes !== []) {
                // Most stops wins; a tie goes to the earlier town.
                $top  = max($votes);
                $last = min(array_keys(array_filter($votes, fn ($v) => $v === $top)));
            }

            $ranks[$i] = $last;
        }

        $order = array_keys($clean);
        usort($order, fn ($a, $b) => [$ranks[$a], $a] <=> [$ranks[$b], $b]);

        $sorted = [];
        $moved  = [];

        foreach ($order as $new => $old) {
            $sorted[$new]        = $clean[$old];
            $sorted[$new]['day'] = $new + 1;

            if (isset($nights[$old])) {
                $moved[$new] = $nights[$old];
            }
        }

        return [$sorted, $moved];
    }

    /**
     * A day that spans two towns starts in the earlier one.
     *
     * Only the places move: each keeps the time slot of the position it
     * lands in, so the day's clock still runs forwards. A place nowhere
     * measurable stays with the one before it.
     *
     * @param  array<int,array<string,mixed>>  $stops
     * @return array<int,array<string,mixed>>
     */
    private function stopsInTownOrder(array $stops, callable $rankOf): array
    {
        $ranks = [];
        $last  = 0;

        foreach ($stops as $i => $stop) {
            $last      = $rankOf((int) $stop['site_id']) ?? $last;
            $ranks[$i] = $last;
        }

        $order = array_keys($stops);
        usort($order, fn ($a, $b) => [$ranks[$a], $a] <=> [$ranks[$b], $b]);

        if ($order === array_keys($stops)) {
            return $stops;
        }

        $sorted = [];
        foreach ($order as $slot => $from) {
            $sorted[] = array_merge($stops[$from], [
                'arrive' => $stops[$slot]['arrive'],
                'depart' => $stops[$slot]['depart'],
            ]);
        }

        return $sorted;
    }

    /**
     * The spare place closest to where the day currently ends.
     *
     * Without coordinates on either side there is nothing to compare, so the
     * first spare is taken rather than pretending to have measured.
     *
     * @param  array<int,int>  $spare
     */
    private function nearestTo($anchor, array $spare, Collection $coords): int
    {
        if (!$anchor || $anchor->latitude === null || $anchor->longitude === null) {
            return $spare[0];
        }

        $best     = $spare[0];
        $bestDist = INF;

        foreach ($spare as $id) {
            $site = $coords->get($id);

            if (!$site || $site->latitude === null || $site->longitude === null) {
                continue;
            }

            $dist = $this->km(
                (float) $anchor->latitude, (float) $anchor->longitude,
                (float) $site->latitude, (float) $site->longitude,
            );

            if ($dist < $bestDist) {
                $bestDist = $dist;
                $best     = $id;
            }
        }

        return $best;
    }

    private function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371.0;

        return $r * acos(min(1.0, max(-1.0,
            cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * cos(deg2rad($lng2 - $lng1))
            + sin(deg2rad($lat1)) * sin(deg2rad($lat2))
        )));
    }

    private function minutes(string $time): int
    {
        return ((int) substr($time, 0, 2)) * 60 + (int) substr($time, 3, 2);
    }

    private function shift(?string $time, int $byMinutes): ?string
    {
        if ($time === null) {
            return null;
        }

        $total = $this->minutes($time) + $byMinutes;

        return $total >= 24 * 60
            ? null
            : sprintf('%02d:%02d', intdiv($total, 60), $total % 60);
    }

    /**
     * The model's prose with its ids taken out. It is given every place with a
     * site_id and now and then writes one into the text — "Stop site_id -1 is
     * your homestay" reached travellers. An id after a name, "Sindhudurg Fort
     * (site_id 98)", is dropped; one standing in for a name becomes the name,
     * or nothing when the place is unknown.
     *
     * @param  Collection<int,Site>  $sites
     */
    private function prose(mixed $text, Collection $sites): string
    {
        $text = (string) $text;
        if (!preg_match('/site[\s_-]?ids?/i', $text)) {
            return $text;
        }

        $id = '(?:stop\s+)?site[\s_-]?ids?\s*[:#=]?\s*(-?\d+)';
        $text = preg_replace('/\s*[(\[]\s*' . $id . '\s*[)\]]/i', '', $text);
        $text = preg_replace_callback(
            '/\b' . $id . '\b/i',
            function ($m) use ($sites) {
                $site = $sites->get((int) $m[1]);

                return $site ? (string) $site->getRawOriginal('name') : '';
            },
            $text
        );

        return trim(preg_replace(['/\s{2,}/', '/\s+([,.;:!?])/'], [' ', '$1'], $text));
    }

    private function time(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1 ? $value : null;
    }
}
