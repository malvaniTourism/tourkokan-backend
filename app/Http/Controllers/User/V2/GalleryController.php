<?php

namespace App\Http\Controllers\User\V2;

use App\Models\Gallery;
use App\Models\Site;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use App\Http\Controllers\BaseController;

class GalleryController extends BaseController
{
    /**
     * Flat paginated gallery with optional search (by image title or site name)
     * and optional category filter. Both filters are independent and combinable.
     */
    public function getGallery(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'search'   => 'sometimes|nullable|string|max:255',
            'category' => 'sometimes|nullable|exists:categories,code',
            // A site the caller may open (Site::visibleTo); any other id fails
            // as one that does not exist does, as on getSite.
            'site_id'  => ['sometimes', 'nullable', Rule::exists('sites', 'id')->where(
                fn ($q) => $q->whereIn('id', Site::visibleTo(auth()->id())->select('id'))
            )],
            'per_page' => 'sometimes|nullable|integer|min:1|max:30',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 200);
        }

        $search   = $request->input('search');
        $category = $request->input('category');
        $siteId   = $request->input('site_id');

        // Product galleries share this table but have no `parent_id`/`categories` — exclude
        // them from the place gallery so the constrained morph load cannot crash.
        $gallery = Gallery::whereNot('galleryable_type', (new \App\Models\Product())->getMorphClass())
            ->with([
                'galleryable:id,name,mr_name,parent_id',
                'galleryable.categories:id,name,mr_name,code,parent_id'
            ])->where('status', true);

        $siteType = (new Site())->getMorphClass();

        if (!empty($siteId)) {
            // Site is in the morph map, so rows store 'site' rather than the FQCN.
            $gallery->where('galleryable_type', $siteType)
                    ->where('galleryable_id', $siteId);
        } else {
            // The open feed: a place's photos only once the place itself is
            // public. A shared place's photos are on it from the moment it is
            // submitted, unreviewed, and a pending business's too.
            $gallery->where(fn ($q) => $q
                ->where('galleryable_type', '!=', $siteType)
                ->orWhere(fn ($site) => $site
                    ->where('galleryable_type', $siteType)
                    ->whereIn('galleryable_id', Site::approved()->select('id'))));
        }

        if (!empty($category)) {
            $gallery->whereHas('galleryable.categories', function ($query) use ($category) {
                $query->where('code', $category);
            });
        }

        if (!empty($search)) {
            $gallery->where(function ($query) use ($search) {
                $query->where('title', 'like', '%' . $search . '%')
                      ->orWhereHas('galleryable', function ($query) use ($search) {
                          $query->where('name', 'like', '%' . $search . '%')
                                ->orWhere('mr_name', 'like', '%' . $search . '%');
                      });
            });
        }

        $gallery = $gallery->latest()->paginateSafe();

        return $this->sendResponse($gallery, 'Gallery images successfully retrieved.');
    }


}
