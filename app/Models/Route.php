<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notifiable;
use App\Traits\Hashidable;

class Route extends Model
{
    use Hashidable, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var string[]
     */
    protected $fillable = [
        'route_no',
        'source_place_id',
        'destination_place_id',
        'bus_type_id',
        'name',
        'description',
        'distance',
        'meta_data',
        'start_time',
        'end_time',
        'total_time',
        'delayed_time',
        'working_days',
        'status',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array
     */
    protected $hidden = [];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'meta_data' => 'array',
        'status'    => 'boolean',
    ];

    /**
     * Get the sourcePlace that owns the Route
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function sourcePlace()
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Get the sourcePlace that owns the Route
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function destinationPlace()
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Get all of the routeStops for the Route
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function routeStops()
    {
        return $this->hasMany(RouteStops::class, 'route_id');
    }

    /**
     * Get the busType that owns the Route
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function busType()
    {
        return $this->belongsTo(BusType::class);
    }

    /**
     * meta_data as an array. The timetable import saved it as JSON inside a
     * JSON string, so the cast hands back a string for those rows.
     */
    public function meta(): array
    {
        $meta = $this->meta_data;
        if (is_string($meta)) {
            $meta = json_decode($meta, true);
        }

        return is_array($meta) ? $meta : [];
    }

    /** The MSRTC depot that runs this route (routes:link-depots), or null. */
    public function depotSiteId(): ?int
    {
        $id = $this->meta()['depot_site_id'] ?? null;

        return is_numeric($id) ? (int) $id : null;
    }
}
