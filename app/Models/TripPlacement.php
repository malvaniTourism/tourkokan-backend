<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A place's appearance in a generated itinerary.
 *
 * Read by the vendor dashboard ("appeared in 40 itineraries") and by the
 * admin placement audit. Never exposes who the traveller was — a vendor sees
 * totals only.
 */
class TripPlacement extends Model
{
    use HasFactory;

    protected $fillable = ['site_id', 'trip_id', 'user_id', 'day', 'position'];

    public function site()
    {
        return $this->belongsTo(Site::class, 'site_id');
    }

    public function trip()
    {
        return $this->belongsTo(SavedTrip::class, 'trip_id');
    }

    /**
     * Record who appears in a trip's plan, replacing what was recorded before.
     *
     * Replaced rather than stacked, so a traveller regenerating five times
     * does not read as five separate exposures for every business involved —
     * and a place the traveller took out of their plan stops counting.
     */
    public static function recordFor(SavedTrip $trip): void
    {
        static::where('trip_id', $trip->id)->delete();

        $rows = [];
        $now  = now();

        foreach ((array) ($trip->itinerary['days'] ?? []) as $day) {
            foreach (array_values($day['stops'] ?? []) as $position => $stop) {
                // Negative ids are the traveller's own pins. No business sits
                // behind one, so there is no exposure to record — and no row
                // for the foreign key to point at.
                if ((int) ($stop['site']['id'] ?? 0) <= 0) {
                    continue;
                }

                $rows[] = [
                    'site_id'    => (int) $stop['site']['id'],
                    'trip_id'    => (int) $trip->id,
                    'user_id'    => (int) $trip->user_id,
                    'day'        => (int) $day['day'],
                    'position'   => $position,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($rows !== []) {
            static::insert($rows);
        }
    }

    /** Appearances for one business since a date. */
    public function scopeForSite($query, int $siteId)
    {
        return $query->where('site_id', $siteId);
    }

    public function scopeSince($query, $date)
    {
        return $query->where('created_at', '>=', $date);
    }
}
