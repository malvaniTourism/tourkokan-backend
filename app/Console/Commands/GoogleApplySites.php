<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\Geo\SiteGooglePosition;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Write the accepted rows of a sites:google-match sheet onto the sites.
 *
 * Only rows whose `accept` column says yes, and that carry a Google place.
 * A row is skipped when the site's position has changed since the sheet was
 * made — someone fixed it meanwhile, and theirs stands — or when the site
 * goes by another name than the sheet's: a sheet made on another copy of the
 * database (local, api-test) can be applied to this one, and an id that is
 * another place here is left alone.
 *
 * Shows what it would do unless --force. With --force it writes in one
 * transaction, and saves an undo sheet (each site's position before) next to
 * the sheet; each site also keeps it in meta_data.google.previous.
 */
class GoogleApplySites extends Command
{
    protected $signature = 'sites:google-apply
        {sheet : The CSV written by sites:google-match, after review}
        {--force : Write the changes (otherwise only report them)}';

    protected $description = 'Apply the accepted rows of a Google match sheet to site positions';

    public function handle(SiteGooglePosition $positions): int
    {
        $path = $this->argument('sheet');

        if (! is_file($path)) {
            $this->error("No such sheet: {$path}");

            return self::FAILURE;
        }

        $rows = $this->read($path);
        $plan = ['apply' => [], 'not_accepted' => 0, 'no_place' => 0, 'missing' => 0, 'other_name' => 0, 'changed_since' => 0];

        foreach ($rows as $row) {
            if (! in_array(strtolower(trim($row['accept'] ?? '')), ['yes', 'y', '1', 'true'], true)) {
                $plan['not_accepted']++;
                continue;
            }
            if (empty($row['google_place_id']) || ! is_numeric($row['google_lat'] ?? null) || ! is_numeric($row['google_lng'] ?? null)) {
                $plan['no_place']++;
                continue;
            }
            $site = Site::find((int) $row['id']);
            if (! $site) {
                $plan['missing']++;
                continue;
            }
            // The sheet may come from another copy of the database: the same
            // id there may be another site here. A place with no position on
            // either side would pass the position check below, so the name
            // must be the sheet's too.
            if (! $this->sameName($site, $row)) {
                $plan['other_name']++;
                continue;
            }
            if ($this->changedSince($site, $row)) {
                $plan['changed_since']++;
                continue;
            }
            $plan['apply'][] = [$site, $row];
        }

        $this->table(['', 'Rows'], [
            ['To apply', count($plan['apply'])],
            ['Not accepted', $plan['not_accepted']],
            ['Accepted but no Google place', $plan['no_place']],
            ['Site no longer exists', $plan['missing']],
            ['Site has another name here (left alone)', $plan['other_name']],
            ['Position changed since the sheet (left alone)', $plan['changed_since']],
        ]);

        if (! $this->option('force')) {
            $this->line('Nothing written. Run again with --force to apply.');

            return self::SUCCESS;
        }

        $undo = [];

        DB::transaction(function () use ($plan, $positions, &$undo) {
            foreach ($plan['apply'] as [$site, $row]) {
                $undo[] = [$site->id, $site->latitude, $site->longitude];
                $positions->accept($site, $row['google_place_id'], (string) ($row['google_name'] ?? ''), (float) $row['google_lat'], (float) $row['google_lng']);
            }
        });

        $undoPath = preg_replace('/\.csv$/', '', $path) . '-undo-' . now()->format('Ymd-His') . '.csv';
        File::ensureDirectoryExists(dirname($undoPath));
        $out = fopen($undoPath, 'w');
        fputcsv($out, ['id', 'latitude', 'longitude']);
        foreach ($undo as $line) {
            fputcsv($out, $line);
        }
        fclose($out);

        $this->info('Applied ' . count($plan['apply']) . " sites. Their previous positions: {$undoPath}");

        return self::SUCCESS;
    }

    private function sameName(Site $site, array $row): bool
    {
        $key = fn (?string $n) => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $n)));

        return $key($site->getRawOriginal('name')) === $key($row['name'] ?? '');
    }

    private function changedSince(Site $site, array $row): bool
    {
        $then = is_numeric($row['current_lat'] ?? null) ? [(float) $row['current_lat'], (float) $row['current_lng']] : null;
        $now  = is_numeric($site->latitude) && (float) $site->latitude != 0.0 ? [(float) $site->latitude, (float) $site->longitude] : null;

        if ($then === null || $now === null) {
            return $then !== $now;
        }

        return abs($then[0] - $now[0]) > 0.000001 || abs($then[1] - $now[1]) > 0.000001;
    }

    /** @return array<int, array<string, string>> */
    private function read(string $path): array
    {
        $in     = fopen($path, 'r');
        $header = fgetcsv($in) ?: [];
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($header[0] ?? ''));
        $rows   = [];

        while (($line = fgetcsv($in)) !== false) {
            if (count($line) === count($header)) {
                $rows[] = array_combine($header, $line);
            }
        }
        fclose($in);

        return $rows;
    }
}
