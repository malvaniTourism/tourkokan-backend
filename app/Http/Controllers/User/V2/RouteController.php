<?php

namespace App\Http\Controllers\User\V2;

use App\Models\Route;
use App\Services\RouteJourney;
use Carbon\Carbon;
use Illuminate\Http\Request;
use App\Http\Controllers\BaseController as BaseController;
use App\Models\RouteStops;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class RouteController extends BaseController
{
    /** Guests can page through only the first two pages of route lists; then sign up. */
    private const GUEST_PAGE_LIMIT = 2;

    /**
     * Create a new AuthController instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('auth:api');
    }

    /**
     * Stop a guest reading past the guest page limit — a signup nudge, not an error.
     *
     * Returns a response to send back when the wall is hit, or null to carry on. Applied to
     * both route listings; a registered user (any email or mobile on file) is never limited.
     */
    private function guestPageWall(Request $request)
    {
        $page = (int) $request->input('page', 1);

        if ($page > self::GUEST_PAGE_LIMIT && optional(auth()->user())->isGuest()) {
            return $this->sendError(
                'Sign up to see more bus routes.',
                ['requires_signup' => true, 'guest_page_limit' => self::GUEST_PAGE_LIMIT],
                200
            );
        }

        return null;
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function listroutes(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'per_page' => 'sometimes|integer|min:1|max:30',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        if ($wall = $this->guestPageWall($request)) {
            return $wall;
        }

        $routes = Route::withCount(['routeStops'])
            ->with([
                'sourcePlace:id,name,mr_name',
                'sourcePlace.categories:id,name,mr_name,icon',
                'destinationPlace:id,name,mr_name',
                'destinationPlace.categories:id,name,mr_name,icon'
            ])
            ->select(
                'id',
                'source_place_id',
                'destination_place_id',
                'name',
                'start_time',
                'end_time',
                'total_time',
                'delayed_time',
                DB::raw('(SELECT MAX(distance) FROM route_stops WHERE route_id = routes.id) AS distance')
            )
            // A timetable reads in departure order; without this the list came back in
            // whatever order the engine happened to return. Routes whose duty sheet had
            // no usable times import as 00:00:00 rather than NULL, so both count as
            // "time unknown" and sort last instead of leading the list as midnight buses.
            ->orderByRaw("routes.start_time IS NULL OR routes.start_time = '00:00:00', routes.start_time ASC, routes.id ASC")
            ->paginateSafe();

        return $this->sendResponse($routes, 'Routes successfully Retrieved...!');
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function routes(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'per_page'             => 'sometimes|integer|min:1|max:30',
            'source_place_id'      => 'nullable|required_with:destination_place_id|exists:sites,id',
            'destination_place_id' => 'nullable|required_with:source_place_id|exists:sites,id',
            // The traveller's own clock, as the landing page takes it. With it
            // the timetable starts at the next bus instead of at dawn.
            'datetime'             => 'sometimes|nullable|date_format:Y-m-d H:i:s',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        if ($wall = $this->guestPageWall($request)) {
            return $wall;
        }

        $query = Route::with([
            'sourcePlace:id,name,mr_name',
            'sourcePlace.categories:id,name,mr_name,icon',
            'destinationPlace:id,name,mr_name',
            'destinationPlace.categories:id,name,mr_name,icon',
            'busType:id,type,logo,meta_data',
        ])->select(
            'id',
            'source_place_id',
            'destination_place_id',
            'bus_type_id',
            'name',
            'start_time',
            'end_time',
            'total_time',
            'delayed_time',
            DB::raw('ROUND((SELECT MAX(distance) FROM route_stops WHERE route_id = routes.id), 2) AS distance'),
            DB::raw('(SELECT COUNT(*) FROM route_stops WHERE route_id = routes.id) AS route_stops_count'),
            // When the bus reaches its last stop, as the route's own page shows
            // it; null when that stop, or the route itself, has no time. Stop
            // times are the importer's, spread between the route's start and
            // end. Where the sheet's timing was impossible (473 km in two hours)
            // it re-timed the stops at a fallback pace, so the last stop and
            // end_time disagree there, and a card that showed end_time would
            // contradict the stop list one tap away. A route with no start time
            // has stops counted from midnight, which is no arrival at all.
            DB::raw("(SELECT COALESCE(NULLIF(z.arr_time, '00:00:00'), NULLIF(z.dept_time, '00:00:00'))
                        FROM route_stops z
                       WHERE z.route_id = routes.id
                         AND routes.start_time IS NOT NULL AND routes.start_time <> '00:00:00'
                       ORDER BY z.serial_no DESC LIMIT 1) AS arrival_time")
        );

        // Expand each endpoint to its locality: "Are", "Are School", "Are Mandir" are the same
        // village, so a search for one finds a route that stops at any of them. A stop with no
        // locality resolves to just itself, so unmatched stops behave exactly as before.
        // Junctions ("Are Fata") sit in their own locality and are deliberately not included.
        $sourceIds = $this->localitySiteIds($request->source_place_id);
        $destIds   = $this->localitySiteIds($request->destination_place_id);
        $sourceId  = $request->source_place_id;

        if ($request->filled('source_place_id') && $request->filled('destination_place_id')) {
            // Self-join on route_stops: find routes where a source stop precedes a dest stop.
            $routeIds = DB::table('route_stops as rs1')
                ->join('route_stops as rs2', 'rs1.route_id', '=', 'rs2.route_id')
                ->whereIn('rs1.site_id', $sourceIds)
                ->whereIn('rs2.site_id', $destIds)
                ->whereColumn('rs1.serial_no', '<', 'rs2.serial_no')
                ->distinct()
                ->pluck('rs1.route_id');

            $query->whereIn('id', $routeIds);
        }

        // Departure is ordered from the stop the traveller actually boards at, not from the
        // route's origin. A bus that starts at 06:00 two districts away may reach this stop
        // after one that started at 08:00 nearby, so ordering on routes.start_time would show
        // a timetable in the wrong order for anyone boarding mid-route. Uses the earliest of
        // the source-locality stops on each route.
        if ($sourceId) {
            $placeholders = implode(',', array_fill(0, count($sourceIds), '?'));
            $query->addSelect(DB::raw(
                "(SELECT rs.dept_time FROM route_stops rs
                   WHERE rs.route_id = routes.id AND rs.site_id IN ({$placeholders})
                   ORDER BY rs.serial_no LIMIT 1) AS source_dept_time"
            ))->addBinding($sourceIds, 'select');
        }

        // Stops with no recorded time sort last rather than leading the list. An
        // unknown time arrives as 00:00:00 as often as NULL — route_stops defaults
        // to it, and routes whose duty sheet had no times import that way — so both
        // are treated as unknown instead of sorting as midnight.
        $leaves = $sourceId ? 'source_dept_time' : 'routes.start_time';
        $now    = $request->filled('datetime')
            ? Carbon::createFromFormat('Y-m-d H:i:s', $request->datetime)->format('H:i:s')
            : null;

        // Asked with the time: the buses still to leave today come first, then
        // the ones already gone, which are tomorrow's. Nothing is left out, so
        // the whole timetable is still there to scroll through. Operating days
        // are not checked, as on the landing page (see NextDepartures).
        if ($now !== null) {
            $query->orderByRaw(
                "{$leaves} IS NULL OR {$leaves} = '00:00:00', {$leaves} < ?, {$leaves} ASC, routes.id ASC",
                [$now]
            );
        } else {
            $query->orderByRaw("{$leaves} IS NULL OR {$leaves} = '00:00:00', {$leaves} ASC, routes.id ASC");
        }

        $routes = $query->paginateSafe();

        if ($now !== null) {
            $routes->getCollection()->each(function ($route) use ($sourceId, $now) {
                $time = $sourceId ? $route->source_dept_time : $route->getRawOriginal('start_time');
                $route->setAttribute('tomorrow', $time && $time !== '00:00:00' && $time < $now);
            });
        }

        // Where the traveller gets on and off, with the times there: the list
        // shows that, not the route from its origin. See RouteJourney.
        if ($request->filled('source_place_id') && $request->filled('destination_place_id')) {
            app(RouteJourney::class)->attach($routes->getCollection(), $sourceIds, $destIds);
        }

        $request->attributes->set('log_meta_data', [
            'source_id'      => $request->source_place_id ? (int) $request->source_place_id : null,
            'destination_id' => $request->destination_place_id ? (int) $request->destination_place_id : null,
            'results_count'  => $routes->total(),
        ]);

        return $this->sendResponse($routes, 'available routes successfully Retrieved...!');
    }

    /**
     * A site id expanded to every stop in its locality.
     *
     * When the picked stop belongs to a locality ("Are"), returns all stops in it
     * ("Are", "Are School", "Are Mandir", …) so a route stopping at any of them matches.
     * When it has no locality — or none was given — returns just the id itself, i.e. the
     * previous exact-match behaviour. Read only here; no other endpoint is affected.
     *
     * @return array<int, int>
     */
    private function localitySiteIds($siteId): array
    {
        if (!$siteId) {
            return [];
        }

        $locality = \App\Models\Site::where('id', $siteId)->value('locality');

        if (!$locality) {
            return [(int) $siteId];
        }

        return \App\Models\Site::where('locality', $locality)->pluck('id')->map(fn($id) => (int) $id)->all();
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\Route  $route
     * @return \Illuminate\Http\Response
     */
    public function show(Route $route)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  \App\Models\Route  $route
     * @return \Illuminate\Http\Response
     */
    public function edit(Route $route)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Route  $route
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, Route $route)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\Route  $route
     * @return \Illuminate\Http\Response
     */
    public function destroy(Route $route)
    {
        //
    }
}
