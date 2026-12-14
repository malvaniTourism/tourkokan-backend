<?php

namespace App\Services\Geo;

use App\Services\Community\PlaceNameMatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every site with where it belongs: its taluka and village (from parent_id,
 * up through the tree), its categories, and whether MSRTC buses use it.
 * Loaded once, for the location commands that go through all sites.
 *
 * MSRTC stops mostly have no parent, so their taluka is unknown from the
 * tree. When a village (or other place under a taluka) has the stop's name
 * ("Ajgaon" the stop, "Ajgaon" the village in Sawantwadi), the stop is taken
 * to be in that taluka; when the name is in more than one taluka, it is not
 * guessed.
 */
class SiteAreas
{
    /** @var Collection<int, object> */
    public Collection $sites;

    /** @var array<int, string> taluka site id => name */
    public array $talukaIds = [];

    /** @var array<int, string> site id => category names, comma separated */
    public array $categories = [];

    /** @var array<int, int> site id => routes that use it */
    public array $routeUse = [];

    /** @var array<int, string[]> site id => category codes */
    private array $codes = [];

    /** @var array<string, string> normalised name => the one taluka that has it */
    private array $talukaOfName = [];

    public function __construct(array $talukaNames, private readonly PlaceNameMatcher $names)
    {
        $this->sites = DB::table('sites')
            ->select('id', 'name', 'mr_name', 'parent_id', 'user_id', 'latitude', 'longitude', 'bus_stop_type', 'meta_data')
            ->get()
            ->keyBy('id');

        $district = $this->sites->first(fn ($s) => $s->name === 'Sindhudurg' && $s->parent_id === null);

        foreach ($this->sites as $site) {
            if ($district && $site->parent_id === $district->id && in_array($site->name, $talukaNames, true)) {
                $this->talukaIds[$site->id] = $site->name;
            }
        }

        foreach (DB::table('category_site')
            ->join('categories', 'categories.id', '=', 'category_site.category_id')
            ->select('category_site.site_id', 'categories.name', 'categories.code')
            ->get()
            ->groupBy('site_id') as $siteId => $rows) {
            $this->categories[$siteId] = $rows->pluck('name')->unique()->implode(', ');
            $this->codes[$siteId]      = $rows->pluck('code')->all();
        }

        foreach (DB::table('route_stops')->select('site_id', DB::raw('COUNT(DISTINCT route_id) n'))->groupBy('site_id')->get() as $r) {
            $this->routeUse[$r->site_id] = (int) $r->n;
        }
        foreach (['source_place_id', 'destination_place_id'] as $column) {
            foreach (DB::table('routes')->whereNotNull($column)->select($column . ' as site_id', DB::raw('COUNT(*) n'))->groupBy($column)->get() as $r) {
                $this->routeUse[$r->site_id] = max($this->routeUse[$r->site_id] ?? 0, (int) $r->n);
            }
        }

        $seen = [];
        foreach ($this->sites as $site) {
            [$taluka] = $this->place($site);
            if ($taluka && ! $this->isStop($site)) {
                $seen[$this->names->normalise((string) $site->name)][$taluka] = true;
            }
        }
        foreach ($seen as $name => $talukas) {
            if ($name !== '' && count($talukas) === 1) {
                $this->talukaOfName[$name] = array_key_first($talukas);
            }
        }
    }

    /**
     * The taluka a site hangs under (by name), and the village between them
     * when there is one.
     *
     * @return array{0: ?string, 1: ?object}
     */
    public function place(object $site): array
    {
        $chain = [];
        $node  = $site;

        for ($depth = 0; $node && $depth < 8; $depth++) {
            if (isset($this->talukaIds[$node->id])) {
                $below   = $chain[count($chain) - 1] ?? null;
                $village = $below && $below->id !== $site->id ? $below : null;

                return [$this->talukaIds[$node->id], $village];
            }
            $chain[] = $node;
            $node    = $node->parent_id ? ($this->sites[$node->parent_id] ?? null) : null;
        }

        return [null, null];
    }

    /** The site's taluka from the tree, or for a stop, from a place of its name. */
    public function talukaOf(object $site): ?string
    {
        [$taluka] = $this->place($site);

        if ($taluka === null && $this->isStop($site)) {
            $taluka = $this->talukaOfName[$this->names->normalise((string) $site->name)] ?? null;
        }

        return $taluka;
    }

    public function isStop(object $site): bool
    {
        return ($this->routeUse[$site->id] ?? 0) > 0 || in_array($site->bus_stop_type, ['Stop', 'Depo'], true);
    }

    public function isVillage(object $site): bool
    {
        return (bool) array_intersect($this->codes[$site->id] ?? [], ['village', 'city', 'area']);
    }

    /** @return string[] */
    public function codes(object $site): array
    {
        return $this->codes[$site->id] ?? [];
    }

    public function meta(object $site): array
    {
        $meta = is_string($site->meta_data) ? json_decode($site->meta_data, true) : $site->meta_data;

        return is_array($meta) ? $meta : [];
    }
}
