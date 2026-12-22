<?php

namespace App\Services\Geo;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Keeps every Google Maps Platform call inside Google's free monthly calls.
 *
 * Google gives each SKU its own free calls a month (standard pricing:
 * Essentials 10,000, Pro 5,000, Enterprise 1,000; reset on the 1st, Pacific
 * time). Past that it bills. Each SKU here has its own counter for the month
 * and its own cap, from config('services.google_quota'). Past the cap the
 * call is not made, and the caller falls back (straight lines, no address,
 * no refresh until next month).
 *
 * The counters live in this server's cache. api-test and prod share one
 * Google project, so the defaults are under half of each free allowance: the
 * two servers together stay inside it. Raise a cap in .env only after
 * checking the Google Cloud console's usage.
 */
class GoogleQuota
{
    /** SKU => [config key, default cap a month on one server] */
    public const SKUS = [
        'places_text_search_pro'       => 2000,  // free 5,000
        'places_details_essentials'    => 4500,  // free 10,000
        'routes_compute_essentials'    => 4500,  // free 10,000
        'geocoding_essentials'         => 4500,  // free 10,000
    ];

    /** Counts one call against the month; false (and nothing counted) past the cap. */
    public static function take(string $sku): bool
    {
        $cap     = self::cap($sku);
        $counter = self::key($sku);

        Cache::add($counter, 0, now()->addDays(40));

        if ((int) Cache::get($counter, 0) >= $cap) {
            Log::warning('Google free monthly calls used up; not asking', ['sku' => $sku, 'cap' => $cap]);

            return false;
        }

        Cache::increment($counter);

        return true;
    }

    public static function used(string $sku): int
    {
        return (int) Cache::get(self::key($sku), 0);
    }

    public static function cap(string $sku): int
    {
        return (int) config("services.google_quota.{$sku}", self::SKUS[$sku] ?? 0);
    }

    private static function key(string $sku): string
    {
        // Google's month starts at midnight Pacific time.
        return "google-quota:{$sku}:" . now('America/Los_Angeles')->format('Y-m');
    }
}
