<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;

// use App\Http\Controllers\API\V1\{
//     AppVersionController,
//     ContactController,
//     RatingController,
//     RouteController,
//     // CategoryController,
//     ProjectsController,
//     ProductController,
//     RolesController,
//     PhotosController,
//     // LandingPageController,
//     PlaceController,
//     BlogController,
//     // HomeController,
//     CityController,
//     CommentController,
//     FavouriteController,
//     AddressController,
//     PlaceCategoryController,
//     FoodController,
//     SiteController
// };

use App\Http\Controllers\User\V2\{
    AppVersionController,
    SiteController,
    LandingPageController,
    CategoryController,
    CommentController,
    ContactController,
    FavouriteController,
    GalleryController,
    RatingController,
    RolesController,
    RouteController,
    EventController,
    EventTypeController,
    EventGalleryController,
    SiteGalleryController,
    TripCartController,
    OwnTripController,
    TripPlannerController,
    EventInteractionController,
    NotificationController,
    HealthCheckController,
    MessageController,
    UserRoleRequestController,
    VendorOnboardController,
    RouteStopsController,
    TimetableController,
    ProductCategoryController,
    ProductController,
    CatalogController,
    PublicPlaceController,
    VendorAnalyticsController,
    SubscriptionController,
    VendorController,
    BannerController,
    CommunityController,
};

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

// Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
//     return $request->user();
// });

// Route::group(['middleware' => 'api', 'prefix' => 'auth'], function ($router) {
//     Route::post('/login', [AuthController::class, 'login']);
//     Route::post('/register', [AuthController::class, 'register']);
//     Route::post('/refresh', [AuthController::class, 'refresh']);
//     Route::post('/users', [AuthController::class, 'index']);
//     Route::post('/sendOtp', [AuthController::class, 'sendOtp']);
//     Route::post('/verifyOtp', [AuthController::class, 'verifyOtp']);
// });

// Route::group(['middleware' => 'api', 'prefix' => 'v1'], function ($router) {
//     Route::get('roleDD', [RolesController::class, 'roleDD']);
// });

// Route::group(['middleware' => 'auth:api', 'prefix' => 'v1'], function ($router) {

//     Route::post('/addAppVersion', [AppVersionController::class, 'addAppVersion']);
//     Route::get('/getAppVersion', [AppVersionController::class, 'getAppVersion']);

//     Route::get('/user-profile', [AuthController::class, 'userProfile']);
//     Route::post('/updateProfile', [AuthController::class, 'updateProfile']);
//     Route::post('/logout', [AuthController::class, 'logout']);

//     Route::get('/landingpage', [LandingPageController::class, 'index']);
//     Route::post('/search', [HomeController::class, 'search']);

//     Route::get('/cities', [CityController::class, 'index']);
//     Route::get('/city/{id}', [CityController::class, 'show']);
//     Route::get('/city/{id}/detail', [CityController::class, 'getAllcities']);

//     Route::get('/placecategories', [PlaceCategoryController::class, 'index']);

//     Route::get('/places', [PlaceController::class, 'index']);
//     Route::get('/place/{id}', [PlaceController::class, 'show']);

//     // Route::get('/stops', [PlaceController::class, 'stops']);
//     // Route::post('/searchPlace', [PlaceController::class, 'searchPlace']);

//     Route::get('/listroutes', [RouteController::class, 'listroutes']);
//     Route::post('/routes', [RouteController::class, 'routes']);

//     Route::get('/contacts', [ContactController::class, 'index']);
//     Route::post('/contact', [ContactController::class, 'store']);
//     Route::get('/contact/{id}', [ContactController::class, 'show']);
//     Route::put('/contact/{id}', [ContactController::class, 'update']);
//     Route::delete('/contact/{id}', [ContactController::class, 'destroy']);

//     Route::post('/address', [AddressController::class, 'store']);
//     Route::put('/address/{id}', [AddressController::class, 'update']);
//     Route::delete('/address/{id}', [AddressController::class, 'destroy']);

//     Route::get('/blogs', [BlogController::class, 'index']);
//     Route::post('/blog', [BlogController::class, 'store']);
//     Route::get('/blog/{id}', [BlogController::class, 'show']);
//     Route::get('/blog/category/{id}', [BlogController::class, 'blogByCategory']);
//     Route::put('/blog/{id}', [BlogController::class, 'update']);
//     Route::delete('/blog/{id}', [BlogController::class, 'destroy']);

//     Route::get('/categories', [CategoryController::class, 'index']);
//     Route::post('/category', [CategoryController::class, 'store']);
//     Route::get('/category/{id}', [CategoryController::class, 'show']);
//     Route::get('/category/{categories_id}/projects', [CategoryController::class, 'getAllProjects']);
//     Route::get('/category/{id}/productcategories', [CategoryController::class, 'getAllowedProductCategories']);
//     Route::post('/category/{id}', [CategoryController::class, 'update']);
//     Route::delete('/category/{id}', [CategoryController::class, 'destroy']);

//     Route::post('/projects', [ProjectsController::class, 'index']);
//     Route::post('/project', [ProjectsController::class, 'store']);
//     Route::get('/project/{id}', [ProjectsController::class, 'show']);
//     Route::post('/project/{id}', [ProjectsController::class, 'update']);
//     Route::delete('/project/{id}', [ProjectsController::class, 'destroy']);
//     // Route::get('/project/{id}/products', [ProjectsController::class, 'getAllProducts']); 

//     // Route::get('/products', [ProductsController::class, 'index']);   
//     Route::post('/project/{project_id}/products', [ProductController::class, 'getAllProductsByProjectId']);
//     // Route::post('/product', [ProductsController::class, 'store']);
//     // Route::post('/product/{id}', [ProductsController::class, 'update']);  
//     // Route::delete('/product/{id}', [ProductsController::class, 'destroy']);   


//     Route::get('/food/{id}', [FoodController::class, 'show']);


//     Route::get('/photos', [PhotosController::class, 'index']);
//     Route::post('/photo', [PhotosController::class, 'store']);
//     Route::get('/photo/{id}', [PhotosController::class, 'show']);
//     Route::post('/photo/{id}', [PhotosController::class, 'update']);
//     Route::delete('/photo/{id}', [PhotosController::class, 'destroy']);

//     Route::get('/roles', [RolesController::class, 'index']);
//     Route::post('/role', [RolesController::class, 'store']);
//     Route::get('/role/{id}', [RolesController::class, 'show']);
//     Route::put('/role/{id}', [RolesController::class, 'update']);
//     Route::delete('/role/{id}', [RolesController::class, 'destroy']);
//     Route::get('/role/{id}/users', [RolesController::class, 'getAllUsers']);

//     Route::get('/comments', [CommentController::class, 'index']);
//     Route::post('/comment', [CommentController::class, 'store']);
//     Route::get('/comment/{id}', [CommentController::class, 'show']);
//     Route::put('/comment/{id}', [CommentController::class, 'update']);
//     Route::delete('/comment/{id}', [CommentController::class, 'destroy']);

//     Route::get('/favourites', [FavouriteController::class, 'index']);
//     Route::post('/favourite', [FavouriteController::class, 'store']);
//     Route::get('/favourite/{user_id}', [AuthController::class, 'getAllFavourites']);
//     // Route::put('/favourite/{id}', [FavouriteController::class, 'update']);   
//     Route::delete('/favourite/{id}', [FavouriteController::class, 'destroy']);

//     Route::get('ratings', [RatingController::class, 'index']);
//     Route::post('rating', [RatingController::class, 'store']);
//     Route::put('rating/{id}', [RatingController::class, 'update']);
//     Route::delete('rating/{id}', [RatingController::class, 'destroy']);

//     // New Structure API
//     Route::post('listCities', [SiteController::class, 'listCities']);
//     Route::post('getCity/{id}', [SiteController::class, 'getCity']);
//     Route::post('stops', [SiteController::class, 'stops']);
//     Route::post('searchPlace', [SiteController::class, 'searchPlace']);
// });

// New Structure API


Route::group(['middleware' => 'premiddleware', 'prefix' => 'v2'], function ($router) {
    Route::get('roleDD', [RolesController::class, 'roleDD']);
    Route::post('addGuestQuery', [ContactController::class, 'addQuery'])->middleware('throttle:queries');
    Route::post('deleteMyAccount', [AuthController::class, 'deleteMyAccount']);
    Route::post('eventTypeDD', [EventTypeController::class, 'index']);
    // Places anyone may read, for the website's pages and search engines.
    Route::get('publicPlaces', [PublicPlaceController::class, 'index'])->middleware('throttle:public');
    // The bus timetable anyone may read, for the website's route pages.
    Route::get('publicRoutes', [\App\Http\Controllers\User\V2\PublicRouteController::class, 'index'])->middleware('throttle:public');
    // Events anyone may read, for the website's event pages.
    Route::get('publicEvents', [\App\Http\Controllers\User\V2\PublicEventController::class, 'index'])->middleware('throttle:public');
    Route::get('advertisingPackages', function () {
        $packages = \App\Models\BannerPackage::where('is_active', true)->orderBy('price')->get();
        return response()->json(['success' => true, 'data' => $packages]);
    });
});

Route::group(['middleware' => ['premiddleware', 'throttle:auth'], 'prefix' => 'v2/auth'], function ($router) {
    Route::post('login', [AuthController::class, 'login']);
    Route::post('register', [AuthController::class, 'register']);
    Route::post('refresh', [AuthController::class, 'refresh']);
    Route::post('updateEmail', [AuthController::class, 'updateEmail']);
    Route::post('isVerifiedEmail', [AuthController::class, 'isVerifiedEmail']);
    Route::post('deleteMyAccount', [AuthController::class, 'deleteMyAccount']); // As per need make changes not tested
    Route::post('googleAuth', [AuthController::class, 'googleAuth']);

    // OTP: stricter limit — 3/min per IP to prevent SMS abuse
    Route::middleware('throttle:otp')->group(function () {
        Route::post('sendOtp', [AuthController::class, 'sendOtp']);
        Route::post('verifyOtp', [AuthController::class, 'verifyOtp']);
    });
});

Route::group(['middleware' => ['auth:api', 'premiddleware'], 'prefix' => 'v2'], function ($router) {
    Route::post('sites', [SiteController::class, 'sites']);
    Route::post('getSite', [SiteController::class, 'getSite']);
    // The towns a business can be registered in — the town pickers in the forms.
    Route::post('towns', [SiteController::class, 'towns']);

    Route::post('landingpage', [LandingPageController::class, 'index']);

    Route::post('user-profile', [AuthController::class, 'userProfile']);
    Route::post('updateProfile', [AuthController::class, 'updateProfile']);
    Route::post('logout', [AuthController::class, 'logout']);

    Route::post('listroutes', [RouteController::class, 'listroutes']);
    Route::post('routes', [RouteController::class, 'routes']);
    Route::post('getRouteStops', [RouteStopsController::class, 'getRouteStops']);
    Route::post('downloadRoute', [RouteController::class, 'downloadRoute']);
    // The whole timetable for the phone to search offline (TK-11).
    Route::post('timetableVersion', [TimetableController::class, 'version']);
    Route::post('timetable', [TimetableController::class, 'export']);

    Route::post('favourites', [FavouriteController::class, 'index']);
    Route::post('addDeleteFavourite', [FavouriteController::class, 'addDeleteFavourite']);

    Route::post('getQueries', [ContactController::class, 'getQueries']);
    Route::post('addQuery', [ContactController::class, 'addQuery'])->middleware('throttle:queries');
    Route::post('getQuery', [ContactController::class, 'getQuery']);
    Route::post('updateQuery', [ContactController::class, 'updateQuery'])->middleware('throttle:queries');
    Route::post('deleteQuery', [ContactController::class, 'deleteQuery']);

    Route::post('listcategories', [CategoryController::class, 'listcategories']);
    // Vendor-registrable categories for the "Register a business" picker. §4
    Route::post('businessCategories', [CategoryController::class, 'businessCategories']);
    Route::post('getCategory', [CategoryController::class, 'getCategory']);

    Route::post('ratings', [RatingController::class, 'index']);
    Route::middleware('throttle:writes')->group(function () {
        Route::post('addUpdateRating', [RatingController::class, 'addUpdateRating']);
        Route::delete('rating/{id}', [RatingController::class, 'destroy']);
    });

    Route::post('comments', [CommentController::class, 'index']);
    Route::post('getComment', [CommentController::class, 'getComment']);
    Route::middleware('throttle:writes')->group(function () {
        Route::post('comment', [CommentController::class, 'store']);
        Route::post('updateComment', [CommentController::class, 'updateComment']);
        Route::post('deleteComment', [CommentController::class, 'deleteComment']);
    });

    Route::post('getGallery', [GalleryController::class, 'getGallery']);

    // ── Events (User) ──────────────────────────────────────────────
    Route::post('listEvents', [EventController::class, 'index']);
    Route::post('myEvents', [EventController::class, 'myEvents']);
    Route::get('events/{slug}', [EventController::class, 'show']);   // GET kept for SEO

    Route::middleware(['vendor', 'throttle:writes'])->group(function () {
        Route::post('createEvent', [EventController::class, 'store']);
        Route::post('updateEvent', [EventController::class, 'update']);
        Route::post('deleteEvent', [EventController::class, 'destroy']);
        Route::post('cancelEvent', [EventController::class, 'cancel']);
    });

    // Event Gallery (completed events only)
    Route::post('getEventGallery', [EventGalleryController::class, 'index']);
    Route::post('uploadEventGallery', [EventGalleryController::class, 'upload'])->middleware('throttle:uploads');
    Route::post('deleteEventGallery', [EventGalleryController::class, 'destroy'])->middleware('throttle:writes');

    // Event Interactions
    Route::post('likeEvent', [EventInteractionController::class, 'like']);
    Route::post('goingEvent', [EventInteractionController::class, 'going']);
    Route::post('interestedEvent', [EventInteractionController::class, 'interested']);
    Route::post('favouriteEvent', [EventInteractionController::class, 'favourite']);
    Route::post('shareEvent', [EventInteractionController::class, 'share']);

    // ── Push Notifications ─────────────────────────────────────────
    Route::post('registerPushToken', [NotificationController::class, 'registerToken']);
    Route::post('unregisterPushToken', [NotificationController::class, 'unregisterToken']);
    Route::post('getDevices', [NotificationController::class, 'getDevices']);
    Route::post('testNotification', [NotificationController::class, 'testNotification']);

    // ── Health Check (auth required — not in admin panel) ──────────
    Route::get('healthcheck', [HealthCheckController::class, 'check']);

    // ── User Inbox (admin → user messages) ─────────────────────────
    Route::post('myMessages', [MessageController::class, 'inbox']);
    Route::post('readMessage', [MessageController::class, 'markRead']);
    Route::post('unreadMessageCount', [MessageController::class, 'unreadCount']);

    // ── Site Gallery (approved sites only) ────────────────────────────
    Route::post('getSiteGallery', [SiteGalleryController::class, 'index']);
    Route::post('uploadSiteGallery', [SiteGalleryController::class, 'upload'])->middleware('throttle:uploads');
    Route::post('deleteSiteGallery', [SiteGalleryController::class, 'destroy'])->middleware('throttle:writes');

    // ── Vendor profiles (one owner, several businesses) ─────────────
    // Identity comes from the vendor's primary business, never from the user record —
    // name/email/mobile are encrypted personal data.
    Route::post('listVendors', [VendorController::class, 'listVendors']);
    Route::post('vendorProfile', [VendorController::class, 'vendorProfile']);

    // ── Public Catalog (what tourists browse) ───────────────────────
    // Everything reads through Product::scopeLive — approved listing, approved and
    // published site, inside its availability window.
    Route::post('listProducts', [CatalogController::class, 'listProducts']);
    Route::post('productDetail', [CatalogController::class, 'productDetail']);
    Route::post('productsBySite', [CatalogController::class, 'productsBySite']);
    Route::post('featuredProducts', [CatalogController::class, 'featuredProducts']);

    // Engagement capture — starts on day one of the free period so there is data to
    // price on later. See docs/VENDOR_PRODUCTS_DESIGN.md §9.
    Route::post('recordProductView', [CatalogController::class, 'recordProductView'])
        ->middleware('throttle:writes');
    Route::post('recordProductLead', [CatalogController::class, 'recordProductLead'])
        ->middleware('throttle:writes');

    // The buyer's own enquiry history — mirror of the vendor's myLeads.
    Route::post('myEnquiries', [CatalogController::class, 'myEnquiries']);

    // ── Advertising performance ─────────────────────────────────────
    // Fire-and-forget, same contract as recordProductView. Impressions collapse per
    // session/placement/day; clicks always count. See docs/banner-tracking-backend-ask.md §1.
    Route::post('recordBannerImpression', [BannerController::class, 'recordBannerImpression'])
        ->middleware('throttle:writes');
    Route::post('recordBannerClick', [BannerController::class, 'recordBannerClick'])
        ->middleware('throttle:writes');

    // ── Site Onboarding (user-submitted places) ─────────────────────
    Route::post('parseMapUrl', [SiteController::class, 'parseMapUrl']);
    Route::post('mySubmissions', [SiteController::class, 'mySubmissions']);

    // Outside the vendor group on purpose: the web onboarding wizard (M5) resolves
    // product categories from chosen business categories before the vendor role exists.
    // Exposes taxonomy only; the site_id path still checks ownership.
    Route::post('allowedProductCategories', [ProductCategoryController::class, 'allowedProductCategories']);

    // ── Trip cart ───────────────────────────────────────────────────
    // Places a traveller ticked while browsing. Useful with no AI involved,
    // so it ships before generation exists. Generation itself is NOT routed
    // yet: it must sit behind the verified-email gate, the credit spend and
    // throttle:trip, or it is an uncapped spend endpoint.
    Route::post('trip/cart', [TripCartController::class, 'cart']);
    // Carries a trip built while browsing onto the account that just signed
    // in. Throttled like a write because it moves rows, and because the proof
    // it takes is a token — guessing at those should not be cheap.
    Route::post('trip/claim', [TripCartController::class, 'claim'])
        ->middleware('throttle:writes');
    Route::post('trip/addToCart', [TripCartController::class, 'addToCart'])
        ->middleware('throttle:writes');
    Route::post('trip/removeFromCart', [TripCartController::class, 'removeFromCart'])
        ->middleware('throttle:writes');
    Route::post('trip/reorderCart', [TripCartController::class, 'reorderCart'])
        ->middleware('throttle:writes');
    // ── A place the traveller found themselves ──────────────────────
    // Resolving a pasted Maps link is read-only; keeping the result writes to
    // the trip's custom_stops, never to `sites` — an unverified point must not
    // leak into everyone else's search results.
    Route::post('trip/resolveMapLink', [TripCartController::class, 'resolveMapLink'])
        ->middleware('throttle:writes');
    Route::post('trip/addCustomStop', [TripCartController::class, 'addCustomStop'])
        ->middleware('throttle:writes');
    // Keyed on the uuid the pin was stored with. Without this the X beside a
    // pasted place was a button that did nothing: removeFromCart takes a site
    // id, and a pin has no row in `sites` to delete.
    Route::post('trip/removeCustomStop', [TripCartController::class, 'removeCustomStop'])
        ->middleware('throttle:writes');

    Route::post('trip/updateCart', [TripCartController::class, 'updateCart'])
        ->middleware('throttle:writes');

    // ── The plan form ───────────────────────────────────────────────
    // Free and model-free. The form reads its own options from the live rows
    // and asks what a filter set would give before anything is spent, so a
    // traveller learns a two-day waterfall trip will not fill while they can
    // still change it.
    Route::post('trip/questionSet', [TripPlannerController::class, 'questionSet']);
    // Step 2 of the stepper: browse the places a trip could be built from.
    // Free and model-free, like the quote, so it carries the read throttle.
    Route::post('trip/places', [TripPlannerController::class, 'places'])
        ->middleware('throttle:api');
    Route::post('trip/quote', [TripPlannerController::class, 'quote'])
        ->middleware('throttle:writes');

    // ── Generation ──────────────────────────────────────────────────
    // The only routes that cost money per call, so they carry both gates:
    // verified.email because a guest holds a working JWT and is not an
    // identity, and throttle:trip because a credit check alone does not
    // bound how fast someone burns through what they have.
    //
    // THE ORDER BELOW IS NOT THE ORDER THEY RUN IN. Laravel's
    // $middlewarePriority lifts ThrottleRequests above anything not in that
    // list, so throttle:trip runs FIRST and an unverified guest is counted
    // before being refused. Reordering this array does not change it.
    //
    // Harmless, and deliberately so: the limiter's `after` callback only
    // counts a response that could have cost money, and the middleware's
    // refusal carries reason `verification_required`, which is on the
    // not-billable list. See AppServiceProvider's 'trip' limiter, and
    // TripRateLimitTest, which holds that behaviour in place.
    Route::middleware(['verified.email', 'throttle:trip'])->group(function () {
        Route::post('trip/planFromCart', [TripPlannerController::class, 'planFromCart']);
        Route::post('trip/plan', [TripPlannerController::class, 'plan']);
    });

    // ── Build my own trip ───────────────────────────────────────────
    // The traveller's own days from their shortlist. No model is asked and no
    // plan is spent, so these are free and carry only the write throttle.
    Route::post('trip/startOwn', [OwnTripController::class, 'start'])
        ->middleware('throttle:writes');
    Route::post('trip/getOwn', [OwnTripController::class, 'show']);
    Route::post('trip/saveOwn', [OwnTripController::class, 'save'])
        ->middleware('throttle:writes');
    Route::post('trip/markContacted', [OwnTripController::class, 'contacted'])
        ->middleware('throttle:writes');

    // ── Saved trips ─────────────────────────────────────────────────
    // Read-only and free. Deliberately NOT behind verified.email: the trip
    // was paid for when it was generated, and a traveller who has lost
    // access to their email should still be able to open the itinerary they
    // are standing in the middle of.
    Route::post('trip/myTrips', [TripPlannerController::class, 'myTrips']);
    Route::post('trip/getTrip', [TripPlannerController::class, 'getTrip']);
    // The traveller's own edits to a plan. Free like the two above — it
    // reaches no model — and throttled as a write.
    Route::post('trip/updatePlan', [TripPlannerController::class, 'updatePlan'])
        ->middleware('throttle:writes');
    // A day of a plan along the roads, for the trip map. Throttled as a
    // write: a miss is a paid request to Google (see DayRoute).
    Route::post('trip/dayRoute', [TripPlannerController::class, 'dayRoute'])
        ->middleware('throttle:writes');
    // In-app navigation: the road from where the traveller is to the next
    // stop. Throttled as a write — a miss is a paid request (DayRoute).
    Route::post('trip/navRoute', [TripPlannerController::class, 'navRoute'])
        ->middleware('throttle:writes');

    Route::middleware(['vendor', 'throttle:writes'])->group(function () {
        Route::post('addSite', [SiteController::class, 'submitSite'])
            ->middleware('plan.limit:max_sites');
        Route::post('updateMySubmission', [SiteController::class, 'updateSubmission']);
        Route::post('deleteMySubmission', [SiteController::class, 'deleteSubmission']);

        // ── Vendor business outlets ─────────────────────────────────
        Route::post('mySites', [SiteController::class, 'mySites']);
        Route::post('setPrimarySite', [SiteController::class, 'setPrimarySite']);

        // ── Product taxonomy lookups (drive the app's Add-Product form) ──
        Route::post('categoryAttributeSchema', [ProductCategoryController::class, 'categoryAttributeSchema']);

        // ── Vendor catalog ──────────────────────────────────────────────
        Route::post('myProducts', [ProductController::class, 'myProducts']);
        Route::post('getProduct', [ProductController::class, 'getProduct']);
        Route::post('addProduct', [ProductController::class, 'addProduct'])
            ->middleware('plan.limit:max_products');
        Route::post('updateProduct', [ProductController::class, 'updateProduct']);
        Route::post('deleteProduct', [ProductController::class, 'deleteProduct']);
        Route::post('submitProductForReview', [ProductController::class, 'submitProductForReview']);
        Route::post('toggleProductStatus', [ProductController::class, 'toggleProductStatus']);
        Route::post('bulkProductStatus', [ProductController::class, 'bulkProductStatus']);

        Route::post('saveProductVariant', [ProductController::class, 'saveProductVariant']);
        Route::post('deleteProductVariant', [ProductController::class, 'deleteProductVariant']);

        Route::post('deleteProductMedia', [ProductController::class, 'deleteProductMedia']);
        Route::post('setProductCover', [ProductController::class, 'setProductCover']);
        Route::post('reorderProductMedia', [ProductController::class, 'reorderProductMedia']);

        // ── Vendor analytics ────────────────────────────────────────────
        // Reads product_daily_stats, not the raw log, so history survives the 90-day prune.
        Route::post('myUsageStats', [VendorAnalyticsController::class, 'myUsageStats']);
        Route::post('productAnalytics', [VendorAnalyticsController::class, 'productAnalytics']);
        Route::post('myLeads', [VendorAnalyticsController::class, 'myLeads']);
        Route::post('markLeadRead', [VendorAnalyticsController::class, 'markLeadRead']);

        // ── Plan & quota ────────────────────────────────────────────────
        Route::post('mySubscription', [SubscriptionController::class, 'mySubscription']);
        Route::post('listPlans', [SubscriptionController::class, 'listPlans']);
    });

    // Image uploads carry their own throttle, matching the site/event gallery routes.
    Route::middleware(['vendor', 'throttle:uploads'])->group(function () {
        Route::post('uploadProductMedia', [ProductController::class, 'uploadProductMedia'])
            ->middleware('plan.limit:max_images_per_product');
    });

    // ── Role Requests ───────────────────────────────────────────────
    Route::post('requestRole', [UserRoleRequestController::class, 'store']);
    Route::get('myRoleRequests', [UserRoleRequestController::class, 'index']);

    // ── First-time vendor onboarding (web wizard, M5) ───────────────
    // Deliberately outside the vendor middleware: the submitter is not a vendor yet.
    // The controller guards it instead — web source header + zero existing sites.
    Route::post('vendorOnboard', [VendorOnboardController::class, 'store'])
        ->middleware('throttle:writes');

    // ── Share your place (community-added public places) ────────────
    // Any signed-in traveller adds a public place they are standing at, or
    // confirms one someone else added; guests are refused in the requests
    // (sign_in_required). Nothing is paid until an admin approves. See
    // App\Services\Community.
    Route::post('community/options', [CommunityController::class, 'options']);
    Route::post('community/nearby', [CommunityController::class, 'nearby']);
    Route::post('community/submit', [CommunityController::class, 'submit'])
        ->middleware('throttle:uploads');
    Route::post('community/confirm', [CommunityController::class, 'confirm'])
        ->middleware('throttle:writes');
    Route::post('community/mine', [CommunityController::class, 'mine']);
});

use Illuminate\Support\Facades\Mail;

Route::get('/send-test-email', function () {
    $details = [
        'subject' => 'Test Email from Laravel',
        'body' => 'This is a test email sent from Laravel using webmail configuration.'
    ];

    Mail::raw($details['body'], function($message) use ($details) {
        $message->to('kamblepranav747@gmail.com')
                ->subject($details['subject']);
    });

    return 'Test email sent successfully!';
});
