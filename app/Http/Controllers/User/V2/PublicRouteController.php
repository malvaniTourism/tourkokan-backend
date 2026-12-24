<?php

namespace App\Http\Controllers\User\V2;

use App\Http\Controllers\BaseController as BaseController;
use App\Models\Route;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The bus timetable anyone may read, without signing in: the website builds a
 * page for each pair of towns and for each busy stop, so search engines can
 * answer "Malvan to Kudal bus timing" with Tourkokan.
 *
 * Each trip and stop is written out field by field, so nothing reaches the
 * public that is not listed here (no depot contacts, no import metadata).
 */
class PublicRouteController extends BaseController
{
    /**
     * Each trip brings its stops (about 23), so a page is heavy: 300 trips took
     * the Octane worker over its memory limit and answered 502. 100 is about
     * 300 KB and six seconds, and a website build reads it in 14 requests.
     */
    private const MAX_PER_PAGE = 100;

    public function index(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:' . self::MAX_PER_PAGE,
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $page = Route::query()
            ->select(['id', 'name', 'source_place_id', 'destination_place_id', 'bus_type_id',
                'start_time', 'end_time', 'total_time', 'working_days', 'updated_at'])
            ->with([
                'sourcePlace:id,name,mr_name,parent_id',
                'destinationPlace:id,name,mr_name,parent_id',
                'busType:id,type',
                'routeStops' => fn ($q) => $q->orderBy('serial_no')
                    ->select('id', 'route_id', 'site_id', 'serial_no', 'arr_time', 'dept_time', 'distance'),
                'routeStops.site:id,name,mr_name',
            ])
            ->orderBy('id')
            ->paginate((int) $request->input('per_page', 100));

        return $this->sendResponse([
            'data' => $page->getCollection()->map(fn (Route $route) => $this->present($route))->values(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ], 'Routes');
    }

    /** One trip, as the public may see it. */
    private function present(Route $route): array
    {
        $place = fn ($site) => $site ? [
            'id' => $site->id,
            'name' => $site->name,
            'mr_name' => $site->getRawOriginal('mr_name'),
        ] : null;

        // The timetable import wrote a missing time as 00:00:00.
        $time = fn (?string $t) => ($t && !preg_match('/^00:00(:00)?$/', $t)) ? substr($t, 0, 5) : null;

        $stops = $route->routeStops
            ->filter(fn ($s) => $s->site)
            ->map(fn ($s) => [
                'site' => $place($s->site),
                'arrives' => $time($s->arr_time),
                'departs' => $time($s->dept_time),
                'km' => is_numeric($s->distance) ? (float) $s->distance : null,
            ])->values();

        return [
            'id' => $route->id,
            'name' => $route->name,
            'from' => $place($route->sourcePlace),
            'to' => $place($route->destinationPlace),
            'departs' => $time($route->start_time),
            'arrives' => $time($route->end_time),
            'duration' => $time($route->total_time),
            'km' => $stops->max('km'),
            'bus_type' => $route->busType?->type,
            'days' => $route->working_days ?: null,
            'stops' => $stops,
            'updated_at' => $route->updated_at?->toIso8601String(),
        ];
    }
}
