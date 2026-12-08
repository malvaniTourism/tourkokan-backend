<?php

namespace App\Http\Controllers\User\V2;

use App\Http\Controllers\BaseController as BaseController;
use App\Models\Gallery;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariant;
use App\Models\Site;
use App\Services\ProductService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Vendor product management — the surface the React Native app drives.
 *
 * Products start as `draft` so a vendor can save a half-finished listing on a patchy Kokan
 * network and finish later; `submitProductForReview` moves them to `pending`.
 *
 * See docs/VENDOR_PRODUCTS_DESIGN.md §7 and §8.
 */
class ProductController extends BaseController
{
    public function __construct(private ProductService $products)
    {
        $this->middleware('auth:api');
    }

    /**
     * POST /api/v2/myProducts
     */
    public function myProducts(Request $request)
    {
        $products = Product::ownedBy(auth()->id())
            ->with(['productCategory:id,name,mr_name,code,booking_type', 'site:id,name,mr_name', 'defaultVariant', 'cover'])
            ->when($request->filled('site_id'), fn($q) => $q->where('site_id', $request->site_id))
            ->when($request->filled('status'), fn($q) => $q->where('status', $request->status))
            ->when($request->filled('search'), fn($q) => $q->where('name', 'like', "%{$request->search}%"))
            ->latest()
            ->paginateSafe();

        return $this->sendResponse($products, 'Products fetched.');
    }

    /**
     * POST /api/v2/getProduct
     */
    public function getProduct(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|numeric|exists:products,id',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $product = Product::with([
            'productCategory:id,name,mr_name,code,booking_type,attribute_schema',
            'site:id,name,mr_name,user_id',
            'variants',
            'gallery',
        ])->find($request->id);

        if (!auth()->user()->can('view', $product)) {
            return $this->sendError('Product not found or not yours.', '', 404);
        }

        return $this->sendResponse($product, 'Product fetched.');
    }

    /**
     * POST /api/v2/addProduct
     */
    public function addProduct(Request $request)
    {
        $request->merge($this->decodeJsonInput($request));

        $validator = Validator::make($request->all(), $this->rules(null) + [
            'site_id'             => 'required|numeric|exists:sites,id',
            'product_category_id' => 'required|numeric|exists:product_categories,id',
            'name'                => 'required|string|between:2,150',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $site = Site::find($request->site_id);

        // Ability is resolved from the model class, so Product::class must be passed
        // explicitly — can('createOn', $site) would look for a SitePolicy instead.
        if (!auth()->user()->can('createOn', [Product::class, $site])) {
            return $this->sendError(
                $site->user_id === auth()->id()
                    ? 'This business listing was rejected. Please update and resubmit it before adding products.'
                    : 'You can only add products to your own business listings.',
                '',
                403
            );
        }

        $permission = $this->products->permissionFor($site, (int) $request->product_category_id);

        if (!$permission) {
            return $this->sendError(
                'This product category is not available for this site\'s categories.',
                '',
                422
            );
        }

        if ($this->products->quotaExceeded($site, $permission)) {
            return $this->sendError(
                "You have reached the limit of {$permission->max_products} products in this category for this site.",
                '',
                422
            );
        }

        $category = ProductCategory::find($request->product_category_id);

        // A new product is always a draft, and a draft may be half-filled — required
        // details are enforced when it is submitted for review, not on every save.
        [$attributes, $attributeErrors] = $this->products->validateAttributes(
            $category,
            $request->input('attributes') ?? [],
            false
        );

        if ($attributeErrors) {
            return $this->sendError($attributeErrors, '', 422);
        }

        $product = DB::transaction(function () use ($request, $site, $attributes) {
            $product = Product::create($this->payload($request) + [
                'site_id'             => $site->id,
                'product_category_id' => $request->product_category_id,
                'name'                => $request->name,
                'slug'                => $this->products->uniqueSlug($site->id, $request->name),
                'attributes'          => $attributes,
                'status'              => 'draft',
            ]);

            $this->products->syncDefaultVariant($product);

            return $product;
        });

        return $this->sendResponse(
            $product->load(['variants', 'productCategory:id,name,mr_name,code']),
            $site->submission_status === 'approved'
                ? 'Product saved as a draft. Submit it for review when you are ready.'
                : 'Product saved as a draft. It will go live once both your business listing and this product are approved.'
        );
    }

    /**
     * POST /api/v2/updateProduct
     */
    public function updateProduct(Request $request)
    {
        $request->merge($this->decodeJsonInput($request));

        $idCheck = Validator::make($request->all(), [
            'id' => ['required', 'numeric', Rule::exists('products', 'id')->whereNull('deleted_at')],
        ]);

        if ($idCheck->fails()) {
            return $this->sendError($idCheck->errors(), '', 422);
        }

        $product = Product::with('site', 'productCategory')->find($request->id);

        $validator = Validator::make($request->all(), $this->rules($product) + [
            'name' => 'sometimes|string|between:2,150',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        if (!auth()->user()->can('update', $product)) {
            return $this->sendError('Product not found or not yours.', '', 404);
        }

        $input = $this->payload($request);

        if ($request->has('attributes')) {
            // Only a draft may stay half-filled; any other edit sends the listing back to
            // review, so it must be complete.
            [$attributes, $attributeErrors] = $this->products->validateAttributes(
                $product->productCategory,
                $request->input('attributes') ?? [],
                $product->status !== 'draft'
            );

            if ($attributeErrors) {
                return $this->sendError($attributeErrors, '', 422);
            }

            $input['attributes'] = $attributes;
        }

        if ($request->filled('name') && $request->name !== $product->name) {
            $input['name'] = $request->name;
            $input['slug'] = $this->products->uniqueSlug($product->site_id, $request->name, $product->id);
        }

        $wasApproved = $product->status === 'approved';

        DB::transaction(function () use ($product, $input) {
            $product->update($input + $this->products->statusAfterEdit($product));
            $this->products->syncDefaultVariant($product->fresh());
        });

        return $this->sendResponse(
            $product->fresh()->load(['variants', 'productCategory:id,name,mr_name,code']),
            $wasApproved
                ? 'Product updated and sent for re-approval.'
                : 'Product updated.'
        );
    }

    /**
     * POST /api/v2/submitProductForReview
     */
    public function submitProductForReview(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|numeric|exists:products,id',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $product = Product::with('site', 'productCategory')->find($request->id);

        if (!auth()->user()->can('update', $product)) {
            return $this->sendError('Product not found or not yours.', '', 404);
        }

        if (!in_array($product->status, ['draft', 'rejected'], true)) {
            return $this->sendError('Only draft or rejected products can be submitted.', '', 422);
        }

        // A listing with no price is not reviewable — R1 means the price lives on the
        // default variant, so check there rather than on the product.
        if ($product->price === null) {
            return $this->sendError('Add a price before submitting this product.', '', 422);
        }

        $missing = $this->missingRequiredAttributes($product);

        if ($missing) {
            return $this->sendError(
                ['attributes' => ['Complete these required details first: ' . implode(', ', $missing)]],
                '',
                422
            );
        }

        $product->update(['status' => 'pending', 'rejection_reason' => null]);

        return $this->sendResponse($product, 'Product submitted for review.');
    }

    /**
     * Pause or resume an approved listing. POST /api/v2/toggleProductStatus
     */
    public function toggleProductStatus(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|numeric|exists:products,id',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $product = Product::with('site')->find($request->id);

        if (!auth()->user()->can('update', $product)) {
            return $this->sendError('Product not found or not yours.', '', 404);
        }

        if (!in_array($product->status, ['approved', 'paused'], true)) {
            return $this->sendError('Only an approved product can be paused or resumed.', '', 422);
        }

        $product->update(['status' => $product->status === 'approved' ? 'paused' : 'approved']);

        return $this->sendResponse(
            $product->only(['id', 'status']),
            $product->status === 'paused' ? 'Product paused.' : 'Product is live again.'
        );
    }

    /**
     * POST /api/v2/bulkProductStatus  { ids: [], status: paused|approved }
     *
     * A restaurant menu is easily sixty items; pausing for the monsoon one call at a time
     * is not a workflow. Restricted to the pause/resume pair — bulk-submitting for review
     * would let a vendor push unchecked listings into the moderation queue en masse.
     */
    public function bulkProductStatus(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids'    => 'required|array|min:1|max:200',
            'ids.*'  => 'numeric',
            'status' => 'required|string|in:paused,approved',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        // Scoped to the caller's own products, and only ones already in the opposite state,
        // so a stray id cannot flip someone else's listing or resurrect a draft.
        $from = $request->status === 'paused' ? 'approved' : 'paused';

        $affected = Product::ownedBy(auth()->id())
            ->whereIn('id', $request->ids)
            ->where('status', $from)
            ->update(['status' => $request->status]);

        $skipped = count($request->ids) - $affected;

        return $this->sendResponse(
            ['updated' => $affected, 'skipped' => $skipped],
            $affected === 0
                ? 'Nothing to change — those listings are not ' . $from . '.'
                : "{$affected} listing(s) " . ($request->status === 'paused' ? 'paused' : 'resumed') . '.'
        );
    }

    /**
     * POST /api/v2/deleteProduct
     */
    public function deleteProduct(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required|numeric|exists:products,id',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $product = Product::with('site')->find($request->id);

        if (!auth()->user()->can('delete', $product)) {
            return $this->sendError('Product not found or not yours.', '', 404);
        }

        $product->delete();

        return $this->sendResponse($product->only(['id']), 'Product deleted.');
    }

    // ── Media (reuses the Gallery morph) ─────────────────────────────────────────

    /**
     * POST /api/v2/uploadProductMedia
     */
    public function uploadProductMedia(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id'    => 'required|numeric|exists:products,id',
            'image' => 'required|mimes:jpeg,jpg,png,webp|max:4096',
            'title' => 'nullable|string|max:150',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $product = Product::with('site')->find($request->id);

        if (!auth()->user()->can('update', $product)) {
            return $this->sendError('Product not found or not yours.', '', 404);
        }

        $path = uploadFile($request->file('image'), config('constants.upload_path.product'))['path'];

        $media = $product->gallery()->create([
            // galleries.title is NOT NULL and the app does not prompt for a caption, so
            // fall back to the product name — it also serves as sensible alt text.
            'title'      => $request->title ?: $product->name,
            'path'       => $path,
            'status'     => true,
            'sort_order' => (int) $product->gallery()->max('sort_order') + 1,
            // the first image uploaded becomes the cover until the vendor says otherwise
            'is_cover'   => !$product->gallery()->where('is_cover', true)->exists(),
        ]);

        return $this->sendResponse($media, 'Image uploaded.');
    }

    /**
     * POST /api/v2/deleteProductMedia
     */
    public function deleteProductMedia(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id'       => 'required|numeric|exists:products,id',
            'media_id' => 'required|numeric|exists:galleries,id',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $product = Product::with('site')->find($request->id);

        if (!auth()->user()->can('update', $product)) {
            return $this->sendError('Product not found or not yours.', '', 404);
        }

        $media = $product->gallery()->where('id', $request->media_id)->first();

        if (!$media) {
            return $this->sendError('Image not found on this product.', '', 404);
        }

        $wasCover = $media->is_cover;

        if ($media->path && Storage::exists($media->path)) {
            Storage::delete($media->path);
        }

        $media->delete();

        // never leave a product with images but no cover
        if ($wasCover) {
            $product->gallery()->orderBy('sort_order')->first()?->update(['is_cover' => true]);
        }

        return $this->sendResponse(['id' => $request->media_id], 'Image deleted.');
    }

    /**
     * POST /api/v2/setProductCover  { id, media_id }
     */
    public function setProductCover(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id'       => 'required|numeric|exists:products,id',
            'media_id' => 'required|numeric|exists:galleries,id',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $product = Product::with('site')->find($request->id);

        if (!auth()->user()->can('update', $product)) {
            return $this->sendError('Product not found or not yours.', '', 404);
        }

        $media = $product->gallery()->where('id', $request->media_id)->first();

        if (!$media) {
            return $this->sendError('Image not found on this product.', '', 404);
        }

        DB::transaction(function () use ($product, $media) {
            $product->gallery()->update(['is_cover' => false]);
            $media->update(['is_cover' => true]);
        });

        return $this->sendResponse($media->fresh(), 'Cover image updated.');
    }

    /**
     * POST /api/v2/reorderProductMedia  { id, media_ids: [3, 1, 2] }
     *
     * The app sends the full ordering after a drag. Positions are rewritten from the array
     * index so the result can never end up with duplicate or missing sort values.
     */
    public function reorderProductMedia(Request $request)
    {
        if (is_string($request->input('media_ids'))) {
            $request->merge(['media_ids' => json_decode($request->input('media_ids'), true) ?? []]);
        }

        $validator = Validator::make($request->all(), [
            'id'          => 'required|numeric|exists:products,id',
            'media_ids'   => 'required|array|min:1',
            'media_ids.*' => 'numeric|exists:galleries,id',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $product = Product::with('site')->find($request->id);

        if (!auth()->user()->can('update', $product)) {
            return $this->sendError('Product not found or not yours.', '', 404);
        }

        $ownIds = $product->gallery()->pluck('id')->all();
        $sent   = array_map('intval', $request->input('media_ids'));

        // Reject a partial or foreign list outright rather than reordering what matches —
        // a silently ignored id would leave the app's view and the stored order disagreeing.
        if (array_diff($sent, $ownIds) || count($sent) !== count($ownIds)) {
            return $this->sendError('Send every image id for this product, and only those.', '', 422);
        }

        DB::transaction(function () use ($product, $sent) {
            foreach ($sent as $position => $mediaId) {
                $product->gallery()->where('id', $mediaId)->update(['sort_order' => $position + 1]);
            }
        });

        return $this->sendResponse($product->fresh()->gallery, 'Image order updated.');
    }

    // ── Variants ─────────────────────────────────────────────────────────────────

    /**
     * POST /api/v2/saveProductVariant — creates when `variant_id` is absent.
     */
    public function saveProductVariant(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id'         => 'required|numeric|exists:products,id',
            'variant_id' => 'nullable|numeric|exists:product_variants,id',
            'name'       => 'required|string|max:120',
            'sku'        => 'nullable|string|max:60',
            'price'      => 'required|numeric|min:0',
            'sale_price' => 'nullable|numeric|min:0|lte:price',
            'stock'         => 'nullable|integer|min:0',
            'min_order_qty' => 'nullable|integer|min:1',
            'max_order_qty' => ['nullable', 'integer', 'min:1', function ($attr, $value, $fail) use ($request) {
                $min = $request->input('min_order_qty');
                if ($value !== null && is_numeric($min) && (int) $value < (int) $min) {
                    $fail('The max order quantity must be at least the min order quantity.');
                }
            }],
            'is_default'    => ['nullable', 'in:0,1,true,false,on,off'],
            'sort_order'    => 'nullable|integer|min:0',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $product = Product::with('site')->find($request->id);

        if (!auth()->user()->can('update', $product)) {
            return $this->sendError('Product not found or not yours.', '', 404);
        }

        $data = $request->only([
            'name', 'sku', 'price', 'sale_price', 'stock',
            'min_order_qty', 'max_order_qty', 'sort_order',
        ]);

        $wasApproved = $product->status === 'approved';

        $variant = DB::transaction(function () use ($request, $product, $data) {
            if ($request->filled('variant_id')) {
                $variant = $product->variants()->where('id', $request->variant_id)->first();

                if (!$variant) {
                    return null;
                }

                $variant->update($data);
            } else {
                $variant = $product->variants()->create($data + ['status' => true]);
            }

            if ($request->boolean('is_default')) {
                $product->variants()->where('id', '!=', $variant->id)->update(['is_default' => false]);
                $variant->update(['is_default' => true]);
            }

            // A price tier is what the traveller pays, so changing one on a live listing
            // goes through moderation just like editing the product itself.
            $product->update($this->products->statusAfterEdit($product));

            return $variant;
        });

        if (!$variant) {
            return $this->sendError('Variant not found on this product.', '', 404);
        }

        return $this->sendResponse(
            $product->fresh()->load('variants'),
            $wasApproved ? 'Variant saved and the listing sent for re-approval.' : 'Variant saved.'
        );
    }

    /**
     * POST /api/v2/deleteProductVariant
     */
    public function deleteProductVariant(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id'         => 'required|numeric|exists:products,id',
            'variant_id' => 'required|numeric|exists:product_variants,id',
        ]);

        if ($validator->fails()) {
            return $this->sendError($validator->errors(), '', 422);
        }

        $product = Product::with('site')->find($request->id);

        if (!auth()->user()->can('update', $product)) {
            return $this->sendError('Product not found or not yours.', '', 404);
        }

        $variant = $product->variants()->where('id', $request->variant_id)->first();

        if (!$variant) {
            return $this->sendError('Variant not found on this product.', '', 404);
        }

        // R1 — a product must always keep a priced variant, or its price disappears.
        if ($product->variants()->count() <= 1) {
            return $this->sendError('A product must keep at least one variant.', '', 422);
        }

        $wasDefault = $variant->is_default;
        $variant->delete();

        if ($wasDefault) {
            $product->variants()->orderBy('sort_order')->first()?->update(['is_default' => true]);
        }

        $product->update($this->products->statusAfterEdit($product));

        return $this->sendResponse($product->fresh()->load('variants'), 'Variant deleted.');
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────

    /**
     * Validation rules shared by add and update.
     */
    private function rules(?Product $product): array
    {
        // `lte:base_price` and `after_or_equal:available_from` fail outright when the other
        // field is not in the request, so an edit that sends only a sale price (or only an
        // end date) was refused. Compare against the stored value instead.
        $effective = fn (string $field) => fn () => request()->has($field)
            ? request()->input($field)
            : $product?->getRawOriginal($field);

        return [
            'mr_name'        => 'nullable|string|between:2,150',
            'description'    => 'nullable|string|max:5000',
            'mr_description' => 'nullable|string|max:5000',
            'attributes'     => 'nullable|array',
            'base_price'     => 'nullable|numeric|min:0',
            'sale_price'     => ['nullable', 'numeric', 'min:0', function ($attr, $value, $fail) use ($effective) {
                $base = $effective('base_price')();
                if ($value !== null && is_numeric($value) && is_numeric($base) && (float) $value > (float) $base) {
                    $fail('The sale price must not be more than the base price.');
                }
            }],
            'unit'           => ['nullable', 'string', 'in:' . implode(',', Product::UNITS)],

            // C3 — collected from the day a listing is created, so the data is already
            // there when commerce switches on. Constrained to the GST slabs; a free-text
            // rate becomes a tax liability the moment orders start snapshotting it.
            'hsn_code'           => 'nullable|string|max:12|regex:/^[0-9]+$/',
            'tax_rate'           => ['nullable', 'numeric', 'in:' . implode(',', Product::TAX_RATES)],
            'price_includes_tax' => ['nullable', 'in:0,1,true,false,on,off'],
            'available_from' => 'nullable|date',
            'available_to'   => ['nullable', 'date', function ($attr, $value, $fail) use ($effective) {
                $from = $effective('available_from')();
                if ($value && $from && strtotime((string) $value) !== false
                    && strtotime(substr((string) $value, 0, 10)) < strtotime(substr((string) $from, 0, 10))) {
                    $fail('The end date must be on or after the start date.');
                }
            }],
            'sort_order'     => 'nullable|integer|min:0',
        ];
    }

    /**
     * Writable columns only.
     *
     * `status`, `is_featured`, `is_bookable` and `fulfilment_type` are deliberately absent —
     * a vendor must not be able to approve, feature, or make their own listing bookable or
     * orderable by posting a field. `fulfilment_type` opens up when the commerce layer
     * exists; until then every listing is enquiry-only (C4, design doc §3b).
     */
    private function payload(Request $request): array
    {
        $data = $request->only([
            'mr_name', 'description', 'mr_description',
            'base_price', 'sale_price', 'unit',
            'hsn_code', 'tax_rate', 'price_includes_tax',
            'available_from', 'available_to', 'sort_order',
        ]);

        // multipart sends "true"/"false"
        if (array_key_exists('price_includes_tax', $data) && $data['price_includes_tax'] !== null) {
            $data['price_includes_tax'] = filter_var($data['price_includes_tax'], FILTER_VALIDATE_BOOLEAN);
        }

        return $data;
    }

    /**
     * Required schema attributes the product has not filled in yet.
     *
     * @return array<int, string>
     */
    private function missingRequiredAttributes(Product $product): array
    {
        $schema = $product->productCategory->attribute_schema ?? [];

        // `attributes` collides with Eloquent's internal $attributes property, so read it
        // through getAttribute() rather than $product->attributes — inside model code the
        // latter returns the raw internal array instead of the cast value.
        $filled  = $product->getAttribute('attributes') ?? [];
        $missing = [];

        foreach ($schema as $key => $spec) {
            $value = $filled[$key] ?? null;

            if (($spec['required'] ?? false) && ($value === null || $value === '' || $value === [])) {
                $missing[] = $spec['label'] ?? $key;
            }
        }

        return $missing;
    }

    /**
     * Multipart requests send nested structures as JSON strings; normalise to arrays.
     */
    private function decodeJsonInput(Request $request, array $keys = ['attributes']): array
    {
        $merged = [];

        foreach ($keys as $key) {
            if (is_string($request->input($key))) {
                $merged[$key] = json_decode($request->input($key), true) ?? [];
            }
        }

        return $merged;
    }
}
