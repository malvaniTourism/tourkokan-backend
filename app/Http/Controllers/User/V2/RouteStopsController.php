<?php

namespace App\Http\Controllers\User\V2;

use App\Models\Route;
use App\Models\RouteStops;
use App\Models\Site;
use Illuminate\Http\Request;
use App\Http\Controllers\BaseController as BaseController;
use Illuminate\Support\Facades\Validator;

class RouteStopsController extends BaseController
{
    public function getRouteStops(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'route_id' => 'required|exists:routes,id',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $stops = RouteStops::with([
            'site:id,name,mr_name',
            'site.categories:id,name,mr_name,icon',
        ])
            ->where('route_id', $request->route_id)
            ->select('id', 'serial_no', 'route_id', 'site_id', 'arr_time', 'dept_time', 'total_time', 'delayed_time', 'distance')
            ->orderBy('serial_no')
            ->get();

        return $this->sendResponse($stops, 'Route stops successfully retrieved.', true, [
            'depot' => $this->depot(Route::find($request->route_id)),
        ]);
    }

    /**
     * The MSRTC depot that runs the route, for "Call the depot". Null when the
     * route is not linked (routes:link-depots) or the depot site is gone.
     * phone is null until an official number is entered in the
     * admin panel; the app shows the button only when there is one.
     */
    private function depot(?Route $route): ?array
    {
        $site = $route?->depotSiteId() ? Site::find($route->depotSiteId()) : null;
        if (! $site) {
            return null;
        }

        return [
            'id' => $site->id,
            'name' => $site->getRawOriginal('name'),
            'mr_name' => $site->mr_name,
            'phone' => $site->phone ?: null,
        ];
    }
}
