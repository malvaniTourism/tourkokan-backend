<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The whole MSRTC timetable in one compact answer, for the app to keep on the
 * phone and search with no connection (TK-11).
 *
 * Rows are arrays, not objects, to keep the download small: about 32,000
 * stops come to roughly a megabyte before compression. The field order of
 * each row is given once in `fields`, so the app reads rows by name and a
 * later field can be added at the end without breaking an older app.
 *
 * The version changes whenever a route, a stop or a stop's place changes, so
 * the app downloads again only when there is something new.
 */
class TimetableExport
{
    public const FORMAT = 2;

    /**
     * Bumped when a field is added at the end of a row, so phones holding the
     * older rows download again. FORMAT stays, so older apps still read it.
     * 1: stop positions on sites (TK-34).
     */
    public const REVISION = 1;

    public function version(): string
    {
        $routes = DB::table('routes')->selectRaw('COUNT(*) AS n, MAX(updated_at) AS at')->first();
        $stops = DB::table('route_stops')->selectRaw('COUNT(*) AS n, MAX(updated_at) AS at')->first();
        $sites = DB::table('sites')
            ->whereIn('id', DB::table('route_stops')->select('site_id'))
            ->selectRaw('COUNT(*) AS n, MAX(updated_at) AS at')
            ->first();
        // A bus type's colour is on every card.
        $types = DB::table('bus_types')->selectRaw('COUNT(*) AS n, MAX(updated_at) AS at')->first();

        return substr(sha1(implode('|', [
            self::FORMAT,
            self::REVISION,
            $routes->n, $routes->at,
            $stops->n, $stops->at,
            $sites->n, $sites->at,
            $types->n, $types->at,
        ])), 0, 16);
    }

    public function export(): array
    {
        $version = $this->version();

        // Built once per version: the same answer serves every phone until
        // the timetable changes.
        return Cache::remember("timetable-export:{$version}", now()->addDay(), fn () => $this->build($version));
    }

    private function build(string $version): array
    {
        $stops = DB::table('route_stops')
            ->orderBy('route_id')
            ->orderBy('serial_no')
            ->get(['route_id', 'serial_no', 'site_id', 'arr_time', 'dept_time', 'distance']);

        $siteIds = $stops->pluck('site_id')->unique();

        $routes = DB::table('routes')
            ->leftJoin('bus_types', 'bus_types.id', '=', 'routes.bus_type_id')
            ->orderBy('routes.id')
            ->get([
                'routes.id', 'routes.name', 'routes.source_place_id', 'routes.destination_place_id',
                'bus_types.type as bus_type', 'bus_types.meta_data as bus_meta',
                'routes.start_time', 'routes.end_time',
            ]);

        $siteIds = $siteIds->merge($routes->pluck('source_place_id'))
            ->merge($routes->pluck('destination_place_id'))
            ->filter()
            ->unique();

        $sites = DB::table('sites')
            ->whereIn('id', $siteIds)
            ->orderBy('id')
            ->get(['id', 'name', 'mr_name', 'locality', 'latitude', 'longitude', 'meta_data']);

        return [
            'version' => $version,
            'format' => self::FORMAT,
            'fields' => [
                'sites' => ['id', 'name', 'mr_name', 'locality', 'lat', 'lng', 'approx'],
                'routes' => ['id', 'name', 'source_id', 'destination_id', 'bus_type', 'start_time', 'end_time', 'bus_color'],
                'stops' => ['route_id', 'serial_no', 'site_id', 'arr_time', 'dept_time', 'distance'],
            ],
            'sites' => $sites->map(fn ($s) => [
                (int) $s->id, $s->name, $s->mr_name, $s->locality,
                ...self::position($s->latitude, $s->longitude, $s->meta_data),
            ])->values()->all(),
            'routes' => $routes->map(fn ($r) => [
                (int) $r->id, $r->name, (int) $r->source_place_id, (int) $r->destination_place_id,
                $r->bus_type, self::time($r->start_time), self::time($r->end_time),
                self::color($r->bus_meta),
            ])->values()->all(),
            'stops' => $stops->map(fn ($s) => [
                (int) $s->route_id, (int) $s->serial_no, (int) $s->site_id,
                self::time($s->arr_time), self::time($s->dept_time),
                is_numeric($s->distance) ? round((float) $s->distance, 2) : null,
            ])->values()->all(),
        ];
    }

    /**
     * A stop's position for the stop alert (TK-34): [lat, lng, approx].
     * approx is true when the position is an estimate from the route's
     * neighbours or the road (meta_data.position.source), so the app widens
     * its final alert. [null, null, null] when the stop has no position.
     *
     * @param  array|string|null  $meta  meta_data, as stored or as cast
     */
    public static function position($lat, $lng, $meta): array
    {
        if (! is_numeric($lat) || ! is_numeric($lng) || ((float) $lat == 0.0 && (float) $lng == 0.0)) {
            return [null, null, null];
        }
        $meta = is_array($meta) ? $meta : (json_decode((string) $meta, true) ?: []);

        return [round((float) $lat, 6), round((float) $lng, 6), isset($meta['position']['source'])];
    }

    /** The bus type's colour ("#c42a2e"), kept in its meta_data as [{"color_code": …}]. */
    private static function color(?string $meta): ?string
    {
        $color = json_decode($meta ?? '', true)[0]['color_code'] ?? null;

        return is_string($color) && preg_match('/^#[0-9a-f]{6}$/i', $color) ? strtolower($color) : null;
    }

    /** "09:30" from "09:30:00"; null for none, as 00:00:00 is how a missing time was imported. */
    private static function time(?string $value): ?string
    {
        return $value && $value !== '00:00:00' ? substr($value, 0, 5) : null;
    }
}
