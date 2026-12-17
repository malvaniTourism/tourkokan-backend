<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use App\Traits\Hashidable;
use App\Traits\HasStorageFiles;

class Site extends Model
{
    use HasFactory, Hashidable, Notifiable, HasStorageFiles;

    protected array $fileFields = ['logo', 'icon', 'image', 'reg_doc'];

    /**
     * Clean up polymorphic children the FK cascade cannot reach.
     *
     * The FK cascade deletes products and their FK-backed children, but morph rows
     * (galleries, comments, ratings, favourites, contacts, banners) and the product gallery
     * files have no FK and would orphan. This fires before the cascade, while the products
     * are still queryable. See {@see \App\Services\SiteDeletionCleaner}.
     */
    protected static function booted(): void
    {
        static::deleting(function (Site $site) {
            app(\App\Services\SiteDeletionCleaner::class)->clean($site);
        });
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var string[]
     */
    protected $fillable = [
        'name',
        'locality',
        'parent_id',
        'user_id',
        'is_primary',
        'bus_stop_type',
        'tag_line',
        'mr_tag_line',
        'description',
        'mr_description',
        'domain_name',
        'phone',
        'whatsapp',
        'logo',
        'icon',
        'image',
        'status',
        'is_hot_place',
        'latitude',
        'longitude',
        'pin_code',
        'speciality',
        'rules',
        'social_media',
        'meta_data',
        'submission_status',
        'rejection_reason',
        'reg_type',
        'reg_number',
        'reg_doc',
        'verification_status',
        'verified_at',
    ];

    /**
     * What a vendor's own business form may write: addSite, updateMySubmission
     * and the web's vendorOnboard. Callers take the intersection of this and
     * the fields they validated, never `$request->except(...)`.
     *
     * Everything else that is fillable is decided by the server or an admin:
     * `status`, `submission_status`, `rejection_reason`, `is_primary` (its own
     * endpoint, approved sites only), `verification_status`, `verified_at`,
     * `meta_data`, `user_id`, `is_hot_place`, `bus_stop_type`. A blacklist of
     * those let a vendor send `submission_status=approved&status=1` and go
     * live without review.
     */
    public const VENDOR_FIELDS = [
        'name',
        'parent_id',
        'description',
        'tag_line',
        'domain_name',
        'phone',
        'whatsapp',
        'latitude',
        'longitude',
        'pin_code',
        'social_media',
        'speciality',
        'rules',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array
     */
    protected $hidden = [
        'mr_name',
        'mr_tag_line',
        'mr_description',
        // Government registration details — owner PII. Public payloads carry only
        // verification_status; admin endpoints makeVisible() these two explicitly.
        'reg_number',
        'reg_doc',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'speciality' => 'array',
        'rules' => 'array',
        'social_media' => 'array',
        'meta_data' => 'array',
        'is_primary' => 'boolean',
        // Government registration number — encrypted at rest like users' PII.
        // The column is TEXT so the ciphertext is never truncated.
        'reg_number' => 'encrypted',
        'verified_at' => 'datetime',
    ];

    /**
     * Same guard as User::castAttribute — a reg_number encrypted under a different
     * APP_KEY decrypts to null instead of throwing, so one bad row cannot 500 an
     * admin list.
     */
    protected function castAttribute($key, $value)
    {
        try {
            return parent::castAttribute($key, $value);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return null;
        }
    }

    /**
     * Never serialise a shared place's `meta_data.community`: it names the users
     * who added and confirmed it, with where each of them stood and when, and
     * every site payload (getSite, the site lists, a town's places) would hand
     * that to any signed-in user. Admins see what they need of it through
     * CommunityReview::describe; the rest of meta_data is sent as before.
     */
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();

        if (array_key_exists('meta_data', $attributes)) {
            $attributes['meta_data'] = \App\Services\Community\CommunityMeta::scrub($attributes['meta_data']);
        }

        return $attributes;
    }

    /**
     * Sites owned by a given user — a vendor's business outlets.
     */
    public function scopeOwnedBy($query, $userId)
    {
        return $query->where('user_id', $userId);
    }

    /**
     * Approved and live — publicly visible.
     */
    public function scopeApproved($query)
    {
        return $query->where('submission_status', 'approved')->where('status', true);
    }

    /**
     * The sites one caller may open on a public single-site endpoint
     * (getSite, a site's gallery, its comments).
     *
     * Anyone, once a site is approved and live. Its owner (`user_id`) whatever
     * its state, so a vendor can open and edit a business still under review
     * or sent back. Nobody else: a pending or rejected site's exact position,
     * gallery and unreviewed photos are not public. A shared place has no
     * owner, so until it is approved it is nobody's to open — its contributor
     * follows it through community/mine. Admins read through the admin API.
     */
    public function scopeVisibleTo($query, ?int $userId)
    {
        return $query->where(fn ($q) => $q
            ->where(fn ($live) => $live->approved())
            ->when($userId, fn ($own) => $own->orWhere('user_id', $userId)));
    }

    /** The kinds of place a business can be in. */
    public const TOWN_CATEGORY_CODES = ['city', 'village'];

    /**
     * The towns a business can be registered in: live cities and villages.
     */
    public function scopeTowns($query)
    {
        return $query->approved()
            ->whereHas('categories', fn ($q) => $q->whereIn('code', self::TOWN_CATEGORY_CODES));
    }

    /**
     * Products listed against this business.
     */
    public function products()
    {
        return $this->hasMany(Product::class, 'site_id');
    }

    public function getNameAttribute($value)
    {
        $language = auth()->user()?->language ?? 'en';

        // return $language === 'en' ? $value :  ($this->mr_name == "" ? $value :  $this->mr_name);
        return empty($language) || $language === 'en' ? $value : ($this->mr_name == "" ? $value : $this->mr_name);
    }

    /**
     * Get the tag_line attribute, with translation support.
     *
     * @param  string  $value
     * @return string
     */
    public function getTagLineAttribute($value)
    {
        $language = auth()->user()?->language ?? 'en';
        return empty($language) || $language === 'en' ? $value : ($this->mr_tag_line == "" ? $value : $this->mr_tag_line);
    }

    /**
     * Get the description attribute, with translation support.
     *
     * @param  string  $value
     * @return string
     */
    public function getDescriptionAttribute($value)
    {
        $language = auth()->user()?->language ?? 'en';
        return empty($language) || $language === 'en' ? $value : ($this->mr_description == "" ? $value : $this->mr_description);
    }

    /**
     * Get the mr_name attribute.
     *
     * @param  string  $value
     * @return string
     */
    public function getMrNameAttribute($value)
    {
        return $value;
    }

    /**
     * Get the mr_tag_line attribute.
     *
     * @param  string  $value
     * @return string
     */
    public function getMrTagLineAttribute($value)
    {
        return $value;
    }

    /**
     * Get the mr_description attribute.
     *
     * @param  string  $value
     * @return string
     */
    public function getMrDescriptionAttribute($value)
    {
        return $value;
    }

    /**
     * Get the site that owns the Site
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function user()
    {
        return $this->belongsTo(\App\Models\User::class, 'user_id');
    }

    public function site()
    {
        return $this->belongsTo(Site::class, 'parent_id');
    }

    /**
     * Get all of the sites for the Site
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function sites()
    {
        return $this->hasMany(Site::class, 'parent_id');
    }

    // /**
    //  * Get the category that owns the Site
    //  *
    //  * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
    //  */
    // public function category()
    // {
    //     return $this->belongsTo(Category::class, 'category_id', 'id');
    // }

    public function categories()
    {
        return $this->belongsToMany(Category::class);
    }

    /**
     * Get all of the photos for the Place
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function photos()
    {
        return $this->hasMany(Photos::class, 'place_id');
    }

    /**
     * Get all of the comment for the Site
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function comment()
    {
        return $this->morphMany(Comment::class, 'commentable')->whereNull('parent_id')->where('status', true);
    }

    /**
     * Get all of the address's projects.
     */
    public function rating()
    {
        return $this->morphMany(Rating::class, 'rateable');
    }

    /**
     * Get all of the address's projects.
     */
    public function rate()
    {
        return $this->morphOne(Rating::class, 'rateable')->where('user_id', auth()->id());
    }

    /**
     * Get all of the contact's comments.
     */
    public function contacts()
    {
        return $this->morphMany(Contact::class, 'contactable');
    }

    public function favourites()
    {
        return $this->morphMany(Favourite::class, 'favouritable');
    }

    public function address()
    {
        return $this->morphMany(Address::class, 'addressable');
    }

    public function banners()
    {
        return $this->morphMany(Banner::class, 'bannerable');
    }

    /**
     * Get all of the comment for the Site
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function gallery()
    {
        return $this->morphMany(Gallery::class, 'galleryable');
    }

    /** The town or taluka a place sits under. */
    public function parentSite()
    {
        return $this->belongsTo(Site::class, 'parent_id');
    }
}
