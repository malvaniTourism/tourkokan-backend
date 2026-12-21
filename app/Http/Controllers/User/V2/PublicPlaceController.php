<?php

namespace App\Http\Controllers\User\V2;

use App\Http\Controllers\BaseController as BaseController;
use App\Models\Site;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Places anyone may read, without signing in: the website builds a page for
 * each one, and search engines index those pages.
 *
 * Only approved, live places, and not bus stops (a stop's name and nothing
 * else makes no page). Each place is written out field by field, so nothing
 * reaches the public that is not listed here: no owner, no contact numbers,
 * no registration details, no comments or the people behind them.
 */
class PublicPlaceController extends BaseController
{
    /** Enough for a whole website build in about ten requests. */
    private const MAX_PER_PAGE = 500;

    public function index(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:' . self::MAX_PER_PAGE,
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        // Bus stops make no page, but a town that is also a stop or depot
        // (Devgad) does: it must stay marked for the bus search.
        $page = Site::approved()
            ->where(fn ($q) => $q->whereNull('bus_stop_type')
                ->orWhereHas('categories', fn ($c) => $c->whereIn('code', ['city', 'district'])))
            ->select([
                'id', 'name', 'mr_name', 'parent_id', 'tag_line', 'mr_tag_line',
                'description', 'mr_description', 'latitude', 'longitude', 'image', 'updated_at',
            ])
            ->with([
                'categories:id,name,mr_name,code',
                'parentSite' => fn ($q) => $q->approved()->select('id', 'name', 'mr_name'),
                // The cover first, then the gallery's own order; reviewed photos only.
                'gallery' => fn ($q) => $q->where('status', true)
                    ->orderByDesc('is_cover')->orderBy('sort_order')->orderBy('id')
                    ->select('id', 'path', 'is_url', 'galleryable_id', 'galleryable_type')
                    ->limit(6),
            ])
            ->withAvg('rating', 'rate')
            ->withCount('rating')
            ->orderBy('id')
            ->paginate((int) $request->input('per_page', 100));

        return $this->sendResponse([
            'data' => $page->getCollection()->map(fn (Site $site) => $this->present($site))->values(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ], 'Places');
    }

    /** One place, as the public may see it. */
    private function present(Site $site): array
    {
        $parent = $site->parentSite;

        return [
            'id' => $site->id,
            'name' => $site->name,
            'mr_name' => $site->getRawOriginal('mr_name'),
            'tag_line' => $site->tag_line,
            'mr_tag_line' => $site->getRawOriginal('mr_tag_line'),
            'description' => $site->description,
            'mr_description' => $site->getRawOriginal('mr_description'),
            'latitude' => $site->latitude !== null ? (float) $site->latitude : null,
            'longitude' => $site->longitude !== null ? (float) $site->longitude : null,
            'image' => $site->image ?: null,
            'photos' => $site->gallery
                ->map(fn ($g) => ['path' => $g->path, 'is_url' => (bool) $g->is_url])
                ->values(),
            'categories' => $site->categories
                ->map(fn ($c) => ['name' => $c->name, 'mr_name' => $c->mr_name, 'code' => $c->code])
                ->values(),
            'parent' => $parent ? [
                'id' => $parent->id,
                'name' => $parent->name,
                'mr_name' => $parent->getRawOriginal('mr_name'),
            ] : null,
            'rating' => $site->rating_count > 0 ? round((float) $site->rating_avg_rate, 1) : null,
            'rating_count' => (int) $site->rating_count,
            'updated_at' => $site->updated_at?->toIso8601String(),
        ];
    }
}
