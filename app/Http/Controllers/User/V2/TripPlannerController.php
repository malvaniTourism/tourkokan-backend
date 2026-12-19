<?php

namespace App\Http\Controllers\User\V2;

use App\Http\Controllers\BaseController;
use App\Http\Middleware\VerifiedEmailMiddleware;
use App\Http\Requests\Trip\BrowsePlacesRequest;
use App\Http\Requests\Trip\DayRouteRequest;
use App\Http\Requests\Trip\NavRouteRequest;
use App\Http\Requests\Trip\PlanFromCartRequest;
use App\Http\Requests\Trip\PlanTripRequest;
use App\Http\Requests\Trip\QuoteTripRequest;
use App\Http\Requests\Trip\UpdatePlanRequest;
use App\Models\AiConfig;
use App\Models\SavedTrip;
use App\Models\Site;
use App\Models\User;
use App\Services\Credits\CreditLedger;
use App\Services\Trip\CandidateFetcher;
use App\Services\Trip\DayRoute;
use App\Services\Trip\ItineraryAssembler;
use App\Services\Trip\TownLimit;
use App\Services\Trip\TripCart;
use App\Services\Trip\OwnTrip;
use App\Services\Trip\TripEditor;
use App\Services\Trip\TripPlanner;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Trip planner — traveller-facing endpoints.
 *
 * `planFromCart` is live, behind three things that must all be in place before
 * generation is reachable at all: `verified.email` (a guest holds a working
 * JWT, so `auth:api` alone is not an identity), the credit spend, and
 * `throttle:trip`. Without them this is an uncapped spend endpoint.
 *
 * `questionSet` and `quote` are free and spend nothing, so they sit behind
 * `auth:api` alone. `plan` spends a credit and therefore carries the same
 * guards as `planFromCart`.
 *
 * `myTrips` and `getTrip` are read-only and spend nothing, so they sit behind
 * `auth:api` alone — a saved trip was already paid for when it was generated.
 * `updatePlan` is the traveller's own edit of one; it reaches no model and is
 * free too.
 */
class TripPlannerController extends BaseController
{
    /**
     * How many places browsing may return. Generous — someone clearing every
     * filter across three towns should see the district, not a page of it —
     * but bounded, because an unbounded list is a slow screen.
     */
    private const BROWSE_LIMIT = 300;

    public function __construct(
        private TripPlanner $planner,
        private TripCart $cart,
        private CreditLedger $credits,
        private CandidateFetcher $candidates,
        private ItineraryAssembler $assembler,
        private TripEditor $editor,
        private DayRoute $dayRoute,
    ) {
    }

    /**
     * The places a traveller may pick from — step 2 of the stepper.
     *
     * Built on `aroundMany`, which is the planner's own candidate query. That
     * is the point: a browse list built on anything else could offer a place
     * the planner then refuses to build around, and the traveller would have
     * no way to understand why.
     *
     * Free, like the quote. Browsing costs nothing and spends no credit.
     */
    public function places(BrowsePlacesRequest $request)
    {
        $townIds = array_map('intval', (array) $request->input('town_site_ids', []));

        // Adding a place to a plan that has been made: the places around that
        // trip's own towns, which the app does not hold for a saved trip.
        if ($townIds === [] && $request->filled('trip_id')) {
            $trip    = SavedTrip::where('user_id', auth()->id())->find($request->integer('trip_id'));
            $townIds = $trip ? $this->editor->townIdsFor($trip) : [];
        }

        $towns = $this->candidates->townsByIds($townIds);

        if ($towns->isEmpty()) {
            return $this->sendError(
                $this->message('town_not_found'),
                ['reason' => 'town_not_found'],
                200
            );
        }

        // With no interests named, CandidateFetcher reads that as every kind
        // of place the form offers as an interest — not every row near the
        // town, which opened on a page of grampanchayat offices.
        $codes  = array_values(array_filter((array) $request->input('category_codes', [])));
        $radius = (float) ($request->input('radius_km') ?: AiConfig::get('default_radius_km', 40));

        // Not bounded by the model's candidate budget: browsing is not a
        // prompt, and a place picked past the 60th is still planned around
        // because the cart is loaded by id.
        $sites = $this->candidates->aroundMany($towns, $codes, $radius, [], self::BROWSE_LIMIT);

        if ($search = trim((string) $request->input('search'))) {
            $sites = $sites->filter(
                fn ($site) => stripos((string) $site->name, $search) !== false
                    || stripos((string) $site->mr_name, $search) !== false
            )->values();
        }

        return $this->sendResponse([
            'towns'    => $towns->pluck('name')->all(),
            'radius_km' => $radius,
            'count'    => $sites->count(),
            // Capped, so a traveller who clears every filter does not get a
            // thousand rows. The count above is of what matched.
            'truncated' => $sites->count() >= self::BROWSE_LIMIT,
            'places'   => $this->candidates->present($sites),
            'minimum'  => (int) AiConfig::get('min_cart_places', 3),
        ], 'Places to pick from.');
    }

    /**
     * Everything the plan form needs to render itself.
     *
     * Served rather than compiled into the app because all of it moves: a new
     * town, a category that just gained its first place, a changed free quota.
     * An app that shipped its own copy would offer a filter the database
     * cannot satisfy until the next release.
     */
    public function questionSet(Request $request)
    {
        $user = auth()->user();

        return $this->sendResponse([
            'towns' => $this->candidates->towns()->map(fn ($site) => [
                'site_id' => (int) $site->id,
                'name'    => $site->name,
                'mr_name' => $site->mr_name,
                'lat'     => (float) $site->latitude,
                'lng'     => (float) $site->longitude,
            ])->all(),
            // Only codes with places behind them, newest counts each time.
            'interests' => $this->candidates->interestOptions(),
            'days'      => [
                'min'     => 1,
                'max'     => (int) AiConfig::get('max_days', 7),
                'default' => 2,
            ],
            // The short-trip allowance, still sent for app builds that read
            // a single number. Newer builds read the table below instead.
            'max_towns' => TownLimit::floor(),
            // Towns allowed for each trip length, so the towns step can grow
            // its limit as the days change without knowing the rule.
            'towns_by_days' => TownLimit::table(),
            'radius_km' => (float) AiConfig::get('default_radius_km', 40),

            // Who is going. The vocabulary is served, not shipped in the
            // app, exactly as the interests are: adding "pilgrimage" later
            // is then a config edit rather than a release, and no app
            // version can be asked to draw a type it has never heard of.
            //
            // Solo is deliberately NOT a type — it is one adult. Asking the
            // same thing twice in one form is how the two answers end up
            // contradicting each other.
            'group' => [
                'adults'   => ['min' => 1, 'max' => 30, 'default' => 2],
                'children' => ['min' => 0, 'max' => 20, 'default' => 0],
                'types'    => $this->tripTypes(),
                // Only asked once there is a child to ask about. Served for
                // a stronger reason than the types are — see childAgeBands().
                'ages'     => $this->childAgeBands(),
            ],
            'credits'   => $this->creditsFor($user),
            // True for an account the generate endpoints will refuse — a
            // guest — so the form can ask them to sign in up front.
            'needs_account' => VerifiedEmailMiddleware::refuses($user),

            // How they get here. `own_vehicle` carries no points because
            // someone driving arrives at the first stop, not at a station.
            'arrival' => [
                'modes'  => [
                    ['code' => 'train',       'label' => 'By train'],
                    ['code' => 'own_vehicle', 'label' => 'Own vehicle'],
                    ['code' => 'bus',         'label' => 'By bus'],
                    ['code' => 'flight',      'label' => 'By flight'],
                ],
                'points' => $this->candidates->arrivalPoints()->map(fn ($site) => [
                    'site_id' => (int) $site->id,
                    'name'    => $site->name,
                    // Which mode this point belongs to, so the picker can
                    // narrow once a mode is chosen.
                    'modes'   => $this->modesFor($site),
                ])->all(),
            ],

            // The free-text note. Served with its own ceiling so the app
            // can show the counter the server will actually enforce, and
            // `available: false` when an admin has set the ceiling to zero
            // — the kill switch for a field that reaches the model. The app
            // hides the box rather than offering one every submission would
            // then refuse.
            'note' => [
                'available' => ($maxNote = (int) AiConfig::get('max_note_chars', 500)) > 0,
                'max'       => $maxNote,
            ],

            // Deliberately advertised as not ready. Prices exist for one
            // product in the whole database, so a budget filter would match
            // nothing while looking like it worked.
            'budget' => ['available' => false],
        ], 'Plan form.');
    }

    /**
     * What a filter set would give you, before anything is spent.
     *
     * Free and model-free: the form calls this as the traveller changes their
     * mind, so they learn that two days of waterfalls alone will not fill
     * while they can still add an interest — not after a credit is gone.
     */
    public function quote(QuoteTripRequest $request)
    {
        $quote = $this->planner->quote($request->validated());

        return $this->sendResponse([
            'can_plan'   => $quote['ok'],
            'reason'     => $quote['reason'],
            'candidates' => $quote['candidates'],
            'capped'     => $quote['capped'],
            'needed'     => $quote['needed'],
            'days'       => $quote['days'],
            'towns'      => $quote['towns'],
            // Null unless they said how they are getting here. Carries the
            // onward bus and the hour day one can really start.
            'arrival'    => $quote['arrival'],
            'cost'       => 1,
            'credits'    => $this->creditsFor(auth()->user()),
        ], $quote['ok'] ? 'Ready to plan.' : $this->message($quote['reason']));
    }

    /**
     * Generate from the form's filters. Spends one credit.
     *
     * Returns the same payload as `planFromCart` — `{trip_id, itinerary,
     * credits}` — so the app's itinerary screen serves both entry points
     * without knowing which one it came from.
     */
    public function plan(PlanTripRequest $request)
    {
        $user = auth()->user();

        $this->credits->grantSignupCredits($user);

        $result = $this->planner->planFromForm(
            $user,
            \Illuminate\Support\Arr::except($request->validated(), ['trip_id']),
            $request->integer('trip_id') ?: null,
        );

        if (!$result['ok']) {
            return $this->sendError(
                $this->message($result['reason']),
                [
                    'reason'  => $result['reason'],
                    'credits' => $this->creditsFor($user),
                ],
                200
            );
        }

        return $this->sendResponse([
            'trip_id'   => $result['trip_id'],
            'itinerary' => $result['itinerary'],
            'credits'   => $this->creditsFor($user),
        ], 'Your trip is ready.');
    }

    /**
     * Generate from the places the traveller ticked. The primary flow.
     *
     * Reachable only behind `verified.email` and `throttle:trip` — a guest
     * holds a working JWT, so `auth:api` alone would make this an uncapped
     * spend endpoint.
     */
    public function planFromCart(PlanFromCartRequest $request)
    {
        $user = auth()->user();

        // The free plans a verified account starts with. Idempotent, and
        // granted here rather than at signup so an account that verified
        // before this feature existed still gets them.
        $this->credits->grantSignupCredits($user);

        $trip = $this->cart->resolve($user, $request->integer('trip_id'), create: false);

        if (!$trip) {
            return $this->sendError('Trip not found.', '', 404);
        }

        $result = $this->planner->planFromCart($trip);

        if (!$result['ok']) {
            return $this->sendError(
                $this->message($result['reason']),
                [
                    'reason'  => $result['reason'],
                    'credits' => $this->creditsFor($user),
                ],
                200
            );
        }

        return $this->sendResponse([
            'trip_id'   => (int) $trip->id,
            'itinerary' => $result['itinerary'],
            'credits'   => $this->creditsFor($user),
        ], 'Your trip is ready.');
    }

    /**
     * Which arrival modes a point serves.
     *
     * A depot serves both "by bus" and, for anyone driving in and parking, no
     * one — so the mapping stays narrow and literal rather than clever.
     *
     * @return array<int,string>
     */
    private function modesFor($site): array
    {
        $codes = $site->categories->pluck('code')->all();

        return array_values(array_filter([
            in_array('railway_station', $codes, true) ? 'train' : null,
            in_array('airport', $codes, true) ? 'flight' : null,
            in_array('msrtc', $codes, true) ? 'bus' : null,
        ]));
    }

    /**
     * The trip types on offer, from config so an admin can change them
     * without a deploy — the backend runs Octane, and a deploy is a reload
     * and a wait.
     *
     * @return array<int,array<string,string>>
     */
    private function tripTypes(): array
    {
        $codes = array_filter(array_map('trim', explode(',', (string) AiConfig::get(
            'trip_types',
            'family,friends,couple,work'
        ))));

        return array_values(array_map(fn ($code) => [
            'code' => $code,
            // The app translates; the server names. A code it does not know
            // falls back to the code itself rather than an empty chip.
            'name' => ucfirst(str_replace('_', ' ', $code)),
        ], $codes));
    }

    /**
     * Age bands for the youngest child.
     *
     * WHY THESE ARE SERVED AND NOT DRAWN BY THE APP.
     *
     * The trip types are served so a new one needs no release. These are
     * served for a harder reason: the only boundary that changes a plan is
     * `pacing_young_child_age`, and that number is editable. Ship "6 to 9"
     * in the app, have an admin move the threshold to 7, and one tap now
     * means two different paces depending on which child in the band is
     * yours — a band that straddles the threshold is a question with no
     * answer. Built here, every band falls wholly on one side of it, and
     * `test_no_age_band_straddles_the_pacing_threshold` says so for every
     * threshold an admin might set.
     *
     * Each band sends the age at its FLOOR. The number is a guess whichever
     * end is taken; the floor guesses towards more care, which is the
     * direction the rest of the pacing design already leans.
     *
     * @return array<int,array<string,int|string|null>>
     */
    private function childAgeBands(): array
    {
        // Clamped to 17 because that is where the request's own definition of
        // a child ends. A threshold above it would otherwise generate a band
        // offering ages no child can be, and a `value` the request rejects.
        $young = min(17, max(1, (int) AiConfig::get('pacing_young_child_age', 8)));

        // The young side is split in two. Both halves pace identically — the
        // split is for the model's prose, where a toddler and a six-year-old
        // want different notes about the same waterfall.
        $split = (int) ceil($young / 2);

        $bands = [];

        if ($split >= 2) {
            $bands[] = ['code' => 'under', 'from' => 0, 'to' => $split - 1, 'value' => 0];
            $bands[] = ['code' => 'mid', 'from' => $split, 'to' => $young, 'value' => $split];
        } else {
            // A threshold of 1 leaves nothing to split: "under 1" and "1 to
            // 1" is two chips for one answer. One young band instead.
            $bands[] = ['code' => 'mid', 'from' => 0, 'to' => $young, 'value' => 0];
        }

        // Omitted when the threshold reaches the top of childhood: there is
        // no older band left to offer.
        if ($young < 17) {
            $bands[] = ['code' => 'over', 'from' => $young + 1, 'to' => null, 'value' => $young + 1];
        }

        return $bands;
    }

    /**
     * The plan count a traveller is shown. Every `credits` this controller
     * sends goes through here, so no screen can drift back to the raw sum.
     *
     * available(), never balance(): the signup grant is made lazily on the
     * first generation, so balance() reads 0 for a guest and for a verified
     * account that has never planned, while the review screen (cart,
     * questionSet) says 3. My Trips said "0 left" beside a review screen that
     * said "3 left". After a generation the grant exists and the two agree,
     * so this costs nothing and grants nothing.
     */
    private function creditsFor(User $user): int
    {
        return $this->credits->available($user);
    }

    /** Copy the app shows for each refusal. */
    private function message(?string $reason): string
    {
        return match ($reason) {
            'cart_too_small'       => 'Add at least three places so we can spread them across your days.',
            // Says what to do about it. "Remove some" is the other half of the
            // answer and the traveller cannot guess which half we mean.
            'cart_too_big'         => 'That is more places than these days can hold. Add a day, or take a few places out.',
            'insufficient_credits' => 'You have used all your free plans. Invite a friend to get more.',
            'generation_failed'    => 'We could not build a full plan from these places. Nothing was charged — please try again.',
            'town_not_found'       => 'Choose a town to base your trip in.',
            'not_enough_places'    => 'There is not enough to see for a trip this long. Add an interest, widen the area, or shorten the trip.',
            // Deliberately not "we are over budget". Trips already planned
            // still work, so the useful advice is to try a popular area.
            'spend_ceiling'        => 'Trip planning is busy right now. Popular areas still work — try again in a little while.',
            default                => 'We could not plan this trip.',
        };
    }

    /**
     * The traveller's saved trips.
     *
     * Only `generated` rows: a draft is the cart, which already has its own
     * screen, and listing it here would show a traveller an itinerary that
     * does not exist yet.
     *
     * The summary line is built here rather than in the app because it reads
     * the itinerary JSON — the app would otherwise download every full
     * itinerary just to count stops for a list row.
     */
    public function myTrips(Request $request)
    {
        $trips = SavedTrip::where('user_id', auth()->id())
            ->where('status', 'generated')
            ->orderByDesc('created_at')
            ->limit(50)
            ->get();

        // Every preview photo and town name on the page in one lookup, not
        // one per row.
        $ids = $trips
            ->flatMap(fn (SavedTrip $t) => array_merge(
                array_map('intval', array_column($this->previewStops($t), 'id')),
                array_map('intval', (array) data_get($t->filters, 'town_site_ids', [])),
            ))
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values()
            ->all();

        $sites = $ids === []
            ? collect()
            : Site::whereIn('id', $ids)
                ->with(['gallery' => fn ($q) => $q->orderBy('id')])
                ->get()
                ->keyBy('id');

        return $this->sendResponse([
            'trips'   => $trips->map(fn (SavedTrip $t) => $this->tripRow($t, $sites))->values(),
            'credits' => $this->creditsFor(auth()->user()),
        ], 'Saved trips.');
    }

    /**
     * One saved itinerary, in the same shape generation returns, so the
     * itinerary screen renders a reopened trip through the identical path as
     * a freshly generated one.
     */
    public function getTrip(Request $request)
    {
        $trip = SavedTrip::where('user_id', auth()->id())
            ->where('id', (int) $request->input('trip_id'))
            ->first();

        if (!$trip || $trip->status !== 'generated') {
            return $this->sendError('That trip is no longer available.', [], 200);
        }

        return $this->sendResponse([
            'trip_id'   => (int) $trip->id,
            // A trip the traveller built by hand opens in its own editor.
            'self_built' => OwnTrip::isSelfBuilt($trip),
            // The stored plan, with each place's town, rating and photo read
            // fresh: trips saved before the app drew stops as site cards have
            // none of them, and a stored rating would only go stale.
            'itinerary' => $this->assembler->withPlaceFacts((array) $trip->itinerary),
            'credits'   => $this->creditsFor(auth()->user()),
        ], 'Saved trip.');
    }

    /**
     * Save the traveller's own arrangement of a generated plan: places
     * reordered, moved between days, removed or added, and times set by hand.
     *
     * Answers in the shape `getTrip` does, so the itinerary screen draws the
     * saved result through the same path. Free — see TripEditor.
     */
    public function updatePlan(UpdatePlanRequest $request)
    {
        $trip = SavedTrip::where('user_id', auth()->id())
            ->where('id', $request->integer('trip_id'))
            ->first();

        if (!$trip || $trip->status !== 'generated') {
            return $this->sendError('That trip is no longer available.', ['reason' => 'trip_not_found'], 200);
        }

        // A hand-built trip has empty days and no times, which this editor
        // refuses; it is saved through trip/saveOwn instead.
        if (OwnTrip::isSelfBuilt($trip)) {
            return $this->sendError('Open this trip from My trips to change it.', ['reason' => 'self_built'], 200);
        }

        $result = $this->editor->update($trip, (array) $request->validated('days'));

        if (!$result['ok']) {
            return $this->sendError($this->editMessage($result['reason']), ['reason' => $result['reason']], 200);
        }

        return $this->sendResponse([
            'trip_id'   => (int) $trip->id,
            'itinerary' => $this->assembler->withPlaceFacts($result['itinerary']),
            'credits'   => $this->creditsFor(auth()->user()),
        ], 'Your changes are saved.');
    }

    /**
     * One day of a saved plan as a road route, for the trip map.
     *
     * `road` is null when there is nothing to draw along the roads — no
     * routing key on this server, fewer than two places with a position, or
     * Google did not answer — and the app then joins the stops with straight
     * lines. Not an error: the map works either way. Free to the traveller.
     */
    public function dayRoute(DayRouteRequest $request)
    {
        $trip = SavedTrip::where('user_id', auth()->id())
            ->where('id', $request->integer('trip_id'))
            ->first();

        if (!$trip || $trip->status !== 'generated') {
            return $this->sendError('That trip is no longer available.', ['reason' => 'trip_not_found'], 200);
        }

        $day = $request->integer('day');

        return $this->sendResponse([
            'trip_id' => (int) $trip->id,
            'day'     => $day,
            'road'    => $this->dayRoute->forDay($trip, $day),
        ], 'Day route.');
    }

    /**
     * The road from where the traveller is to the next place in their plan,
     * for navigating inside the app. `road` is null when there is none to
     * draw (see DayRoute::toPlace) and the app draws a straight line.
     */
    public function navRoute(NavRouteRequest $request)
    {
        $trip = SavedTrip::where('user_id', auth()->id())
            ->where('id', $request->integer('trip_id'))
            ->first();

        if (!$trip || $trip->status !== 'generated') {
            return $this->sendError('That trip is no longer available.', ['reason' => 'trip_not_found'], 200);
        }

        return $this->sendResponse([
            'trip_id' => (int) $trip->id,
            'site_id' => $request->integer('site_id'),
            'road'    => $this->dayRoute->toPlace(
                $trip,
                (float) $request->input('latitude'),
                (float) $request->input('longitude'),
                $request->integer('site_id'),
            ),
        ], 'Route to the next stop.');
    }

    /** Copy for a refused edit. The app says these in the reader's language. */
    private function editMessage(?string $reason): string
    {
        return match ($reason) {
            'days_changed'       => 'This plan has a different number of days now. Open it again and redo your changes.',
            'place_unavailable'  => 'One of the places you added is no longer listed. Take it out and save again.',
            'already_in_plan'    => 'A place appears twice in your plan. Keep it on one day only.',
            'empty_day'          => 'Every day needs at least one place.',
            'day_too_full'       => 'That is too many places for one day. Move some to another day.',
            'not_a_stay'         => 'Only the places you were staying at can close a day.',
            'stay_not_last'      => 'Where you sleep has to be the last stop of the day.',
            'times_out_of_order' => 'Some times overlap. Each place has to start after you leave the one before.',
            default              => 'We could not save your changes.',
        };
    }

    /**
     * One row of the saved-trips list.
     *
     * Stop names come from the itinerary that was stored at generation time,
     * not from a fresh site lookup: a saved trip is a record of what the
     * traveller was given, and it has to keep reading the same after a site is
     * renamed or unpublished.
     */
    private function tripRow(SavedTrip $trip, ?Collection $sites = null): array
    {
        $itinerary = $trip->itinerary ?? [];
        $days      = $itinerary['days'] ?? [];

        $names = [];
        $stops = 0;
        foreach ($days as $day) {
            foreach ($day['stops'] ?? [] as $stop) {
                $stops++;
                $name = $stop['site']['name'] ?? null;
                if ($name && !in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
        }

        // The first places, for the picture on the card. Names and kinds as
        // stored, like the stop names above; the photo read live, because it
        // is only decoration and one added since the trip was made belongs
        // on it.
        $preview = array_map(function (array $site) use ($sites) {
            $live  = $sites?->get((int) ($site['id'] ?? 0));
            $photo = $live?->gallery->first();

            return [
                'name'       => $site['name'] ?? null,
                'mr_name'    => $site['mr_name'] ?? null,
                'custom'     => (int) ($site['id'] ?? 0) < 0,
                'image'      => $live ? $live->image : ($site['image'] ?? null),
                'gallery'    => $photo ? [['path' => $photo->path]] : [],
                // Codes only: enough for the app to draw the category's art
                // where there is no photo.
                'categories' => array_values(array_map(
                    fn ($c) => ['code' => $c['code'] ?? null],
                    (array) ($site['categories'] ?? [])
                )),
            ];
        }, $this->previewStops($trip));

        // The towns they chose, by name, in the order they chose them.
        $towns = collect((array) data_get($trip->filters, 'town_site_ids', []))
            ->map(fn ($id) => $sites?->get((int) $id))
            ->filter()
            ->map(fn (Site $town) => [
                'name'    => $town->getRawOriginal('name'),
                'mr_name' => $town->mr_name ?: null,
            ])
            ->values()
            ->all();

        return [
            'id'         => (int) $trip->id,
            'title'      => $trip->title ?: ($itinerary['trip']['title'] ?? 'Your trip'),
            // "Built by you" on the card, and which screen opens it.
            'self_built' => OwnTrip::isSelfBuilt($trip),
            'days'       => (int) $trip->days,
            'stop_count' => $stops,
            'stop_names' => array_slice($names, 0, 3),
            'created_at' => optional($trip->created_at)->toIso8601String(),
            'towns'      => $towns,
            'preview'    => $preview,
        ];
    }

    /**
     * The first three different places a trip visits, as stored.
     *
     * A night's stay is left out: it is where they sleep, not what the trip
     * is, and a homestay closing every night would fill the picture.
     *
     * @return array<int,array<string,mixed>>
     */
    private function previewStops(SavedTrip $trip): array
    {
        $seen = [];
        $out  = [];

        foreach (($trip->itinerary['days'] ?? []) as $day) {
            foreach ($day['stops'] ?? [] as $stop) {
                $site = $stop['site'] ?? null;
                $id   = (int) ($site['id'] ?? 0);

                if (!$site || $id === 0 || !empty($stop['stay']) || isset($seen[$id])) {
                    continue;
                }

                $seen[$id] = true;
                $out[]     = $site;

                if (count($out) === 3) {
                    return $out;
                }
            }
        }

        return $out;
    }
}
