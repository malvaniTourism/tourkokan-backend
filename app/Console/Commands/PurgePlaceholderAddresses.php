<?php

namespace App\Console\Commands;

use App\Models\Address;
use Illuminate\Console\Command;

/**
 * Delete the addresses saved at the onboarding placeholder.
 *
 * From April 2026 the app's onboarding stored a fixed point (17.985222,
 * 48.6658998 — the Yemen–Saudi border) instead of reading the phone's GPS,
 * and new accounts that signed up with it were given an address there. Their
 * profile maps show the wrong country. Nothing real is lost by deleting
 * them: once gone, the profile offers "Set my location" and the next Google
 * sign-in saves the real one.
 *
 * Reports by default; deletes only with --force. The match is the same box
 * isPlaceholderLocation() uses, so this removes exactly what the server now
 * refuses to save.
 */
class PurgePlaceholderAddresses extends Command
{
    protected $signature = 'addresses:purge-placeholder {--force : Delete them instead of only counting}';

    protected $description = 'Report, or with --force delete, addresses saved at the old onboarding placeholder location';

    public function handle(): int
    {
        // The columns are strings; compared as strings, a range match is
        // lexicographic and quietly finds nothing. Compare them as numbers.
        $query = Address::query()
            ->whereRaw('CAST(latitude AS DECIMAL(12,7)) BETWEEN ? AND ?', [17.985222 - 0.001, 17.985222 + 0.001])
            ->whereRaw('CAST(longitude AS DECIMAL(12,7)) BETWEEN ? AND ?', [48.6658998 - 0.001, 48.6658998 + 0.001]);

        $byType = (clone $query)
            ->selectRaw('addressable_type, COUNT(*) AS total')
            ->groupBy('addressable_type')
            ->pluck('total', 'addressable_type');

        $count = (int) $byType->sum();

        if ($count === 0) {
            $this->info('No addresses at the placeholder location.');

            return self::SUCCESS;
        }

        foreach ($byType as $type => $total) {
            $this->line(sprintf('  %-30s %d', $type ?: '(none)', $total));
        }

        if (! $this->option('force')) {
            $this->warn("{$count} address(es) at the placeholder location. Run again with --force to delete them.");

            return self::SUCCESS;
        }

        $deleted = $query->delete();
        $this->info("Deleted {$deleted} address(es) at the placeholder location.");

        return self::SUCCESS;
    }
}
