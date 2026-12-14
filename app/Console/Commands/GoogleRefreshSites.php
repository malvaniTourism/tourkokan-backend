<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\Geo\SiteGooglePosition;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Ask Google again for the positions of sites matched to a Google place, so
 * none is held longer than Google's terms allow (30 days; we refresh after
 * `services.google_places.refresh_days`).
 *
 * Runs daily (routes/console.php) and takes the stalest first, at most
 * --limit a run, so a few thousand sites are spread over the month instead
 * of asked all on one night. Place Details, position only: the Essentials
 * SKU.
 *
 * A pin someone moved by hand is left as they put it and never refreshed
 * again; a place Google no longer knows is marked "gone" and listed, to be
 * matched again (sites:google-match --again --ids=...).
 */
class GoogleRefreshSites extends Command
{
    protected $signature = 'sites:google-refresh
        {--limit=400 : At most this many sites a run}
        {--all : Every matched site, however recently refreshed}';

    protected $description = 'Refresh site positions from their Google places before they are 30 days old';

    public function handle(SiteGooglePosition $positions): int
    {
        if (! filled(config('services.google_places.key'))) {
            $this->line('GOOGLE_PLACES_KEY is not set; nothing to refresh.');

            return self::SUCCESS;
        }

        $days  = (int) config('services.google_places.refresh_days', 25);
        $since = now()->subDays($days);

        $due = Site::query()
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(meta_data, '$.google.place_id')) IS NOT NULL")
            ->whereRaw("JSON_EXTRACT(meta_data, '$.google.status') IS NULL")
            ->get()
            ->filter(fn (Site $site) => $this->option('all')
                || Carbon::parse($site->meta_data['google']['refreshed_at'] ?? '2000-01-01')->lt($since))
            ->sortBy(fn (Site $site) => $site->meta_data['google']['refreshed_at'] ?? '')
            ->take((int) $this->option('limit'));

        $counts = [];
        $gone   = [];

        foreach ($due as $site) {
            $result          = $positions->refresh($site);
            $counts[$result] = ($counts[$result] ?? 0) + 1;

            if ($result === 'gone') {
                $gone[] = "#{$site->id} {$site->getRawOriginal('name')}";
            }
            if ($result === 'unavailable') {
                $this->warn('Google could not be asked (no key, the month\'s cap, or an error); stopping for today.');
                break;
            }
        }

        $this->line(sprintf(
            'Due: %d  Refreshed: %d  Moved by hand: %d  Gone: %d',
            $due->count(),
            $counts['refreshed'] ?? 0,
            $counts['moved_by_hand'] ?? 0,
            $counts['gone'] ?? 0,
        ));

        foreach ($gone as $line) {
            $this->warn("Google no longer knows {$line}; match it again.");
        }

        return self::SUCCESS;
    }
}
