<?php

namespace App\Services\Community;

use App\Models\Gallery;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The admin side of shared places: approve, reject, merge, and what the
 * review screen shows about each one.
 *
 * Only for community places (a `meta_data.community` block). A vendor's
 * business keeps its own path in Admin\V2\SiteController — approval there
 * makes it the vendor's primary business and sends the vendor message, and
 * neither may happen to a public place nobody owns.
 */
class CommunityReview
{
    public function __construct(
        private CommunityRewards $rewards,
        private CommunityNotifier $notifier,
        private PlacesAround $around,
    ) {
    }

    /**
     * Make the place live and pay everyone behind it, once.
     *
     * The row is locked for the whole of it, so two approvals of the same
     * place (a double click, or an admin and the auto-approval at once) run
     * one after the other, and the second finds every payment already
     * booked and pays nothing. Notifications go out after the commit, and
     * only to the people paid by THIS call.
     *
     * Refused, under that lock, for a place merged into another: its people
     * are confirmers of the place it was merged into and are paid when THAT
     * is approved, so approving the duplicate would list the place twice and
     * pay them twice (a stale review screen, two admins, a direct call). The
     * auto-approval also refuses a place no longer waiting for review: an
     * admin may have rejected it since the confirmation that tipped it over.
     *
     * @return array{ok:bool, reason?:string, site:Site}
     */
    public function approve(Site $site, bool $auto = false): array
    {
        $paid = [];

        $result = DB::transaction(function () use ($site, $auto, &$paid) {
            $locked = Site::lockForUpdate()->findOrFail($site->id);
            $block  = CommunityMeta::of($locked) ?? [];

            if (($block['merged_into'] ?? null) !== null) {
                return ['ok' => false, 'reason' => 'merged', 'site' => $locked];
            }

            if ($auto && $locked->submission_status !== 'pending') {
                return ['ok' => false, 'reason' => 'not_pending', 'site' => $locked];
            }

            $locked->forceFill([
                'submission_status' => 'approved',
                'status'            => true,
                'rejection_reason'  => null,
            ]);

            $contributor = (int) ($block['submitted_by'] ?? 0);

            if ($contributor) {
                $amount = $this->rewards->pay($contributor, 'added', $locked->id);
                if ($amount !== null) {
                    $paid[] = ['added', $contributor, $amount];
                }
            }

            foreach ($block['confirmer_ids'] ?? [] as $confirmer) {
                if ((int) $confirmer === $contributor) {
                    continue;
                }

                $amount = $this->rewards->pay((int) $confirmer, 'confirmed', $locked->id);
                if ($amount !== null) {
                    $paid[] = ['confirmed', (int) $confirmer, $amount];
                }
            }

            if ($block !== []) {
                $block['rewarded_at'] ??= now()->toIso8601String();
                CommunityMeta::put($locked, $block);
            }

            $locked->save();

            return ['ok' => true, 'site' => $locked];
        });

        foreach ($paid as [$role, $userId, $amount]) {
            $role === 'added'
                ? $this->notifier->addedApproved($userId, $site, $amount)
                : $this->notifier->confirmedApproved($userId, $site, $amount);
        }

        return ['site' => $site->fresh()] + $result;
    }

    /** Not added. Nobody is paid; the person who shared it is told why. */
    public function reject(Site $site, string $reason): Site
    {
        $site->update([
            'submission_status' => 'rejected',
            'status'            => false,
            'rejection_reason'  => $reason,
        ]);

        $contributor = (int) (CommunityMeta::of($site)['submitted_by'] ?? 0);

        if ($contributor) {
            $this->notifier->rejected($contributor, $site, $reason);
        }

        return $site;
    }

    /**
     * Fold a duplicate into the place it duplicates.
     *
     * The duplicate is rejected ("Duplicate of …") and remembers where it
     * went. When the target is itself a community place still waiting for
     * review, everyone behind the duplicate becomes a confirmer of the target
     * (so approval pays them there) and its photos move across. When the
     * target is already live, nobody is paid for re-adding it.
     *
     * @return array{ok:bool, reason?:string, site?:Site, into?:Site}
     */
    public function merge(int $siteId, int $intoId): array
    {
        $outcome = null;

        $result = DB::transaction(function () use ($siteId, $intoId, &$outcome) {
            // Both rows, locked in id order so two merges cannot deadlock.
            $rows   = Site::whereKey([$siteId, $intoId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $source = $rows->get($siteId);
            $target = $rows->get($intoId);
            $block  = $source ? CommunityMeta::of($source) : null;

            if (!$source || !$block || $source->submission_status !== 'pending') {
                return ['ok' => false, 'reason' => 'not_pending_community'];
            }

            if (!$target || $target->id === $source->id || $target->submission_status === 'rejected') {
                return ['ok' => false, 'reason' => 'invalid_target'];
            }

            $targetBlock = CommunityMeta::of($target);
            $contributor = (int) ($block['submitted_by'] ?? 0);
            $joinsTarget = $targetBlock !== null && $target->submission_status === 'pending';

            if ($joinsTarget) {
                $targetBlock = $this->adoptConfirmers($source, $block, $targetBlock);
                CommunityMeta::put($target, $targetBlock);
                $target->save();

                $moved = $this->movePhotos($source, $target);

                // The cover went with its gallery row. Left on the duplicate,
                // its `image` would share the file with the target's gallery:
                // deleting either place would delete the other's photo. It
                // keeps a photo that stayed behind, if any did.
                if (in_array($source->getRawOriginal('image'), $moved, true)) {
                    $source->forceFill([
                        'image' => $source->gallery()->orderBy('sort_order')->orderBy('id')->value('path'),
                    ]);
                }
            }

            $block['merged_into'] = $target->id;
            CommunityMeta::put($source, $block);
            $source->forceFill([
                'submission_status' => 'rejected',
                'status'            => false,
                'rejection_reason'  => 'Duplicate of ' . $target->getRawOriginal('name'),
            ])->save();

            $outcome = match (true) {
                !$contributor                                                  => null,
                !$joinsTarget && $target->submission_status === 'approved'     => 'listed',
                !$joinsTarget                                                  => 'duplicate',
                (int) $targetBlock['submitted_by'] === $contributor            => 'own',
                default                                                        => 'confirming',
            };

            return ['ok' => true, 'site' => $source, 'into' => $target];
        });

        if ($result['ok'] && $outcome !== null) {
            $this->notifier->merged(
                (int) CommunityMeta::of($result['site'])['submitted_by'],
                $result['site'],
                $result['into'],
                $outcome,
                $this->rewards->amount('confirmed')
            );
        }

        return $result;
    }

    /**
     * The `community` block on each community place in an admin listing.
     * Other sites are left exactly as they were.
     *
     * @param  Collection<int,Site>  $sites
     */
    public function describe(Collection $sites): void
    {
        $blocks = $sites
            ->mapWithKeys(fn (Site $site) => [$site->id => CommunityMeta::of($site)])
            ->filter();

        if ($blocks->isEmpty()) {
            return;
        }

        $userIds = $blocks->flatMap(fn (array $b) => CommunityMeta::people($b))->unique()->values();
        $names   = User::withTrashed()->whereIn('id', $userIds)->get(['id', 'name'])
            ->mapWithKeys(fn (User $u) => [$u->id => $u->name]);

        $photos = Gallery::where('galleryable_type', (new Site)->getMorphClass())
            ->whereIn('galleryable_id', $blocks->keys())
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['galleryable_id', 'path'])
            ->groupBy('galleryable_id');

        $person = fn (int $id) => ['id' => $id, 'name' => $names[$id] ?? null];

        foreach ($sites as $site) {
            $block = $blocks->get($site->id);

            if (!$block) {
                continue;
            }

            $contributor = (int) ($block['submitted_by'] ?? 0);

            $site->setAttribute('community', [
                'submitted_by'        => $contributor ? $person($contributor) : null,
                'access'              => $block['access'],
                'accuracy_m'          => $block['accuracy_m'] === null ? null : (float) $block['accuracy_m'],
                'confirmations'       => count($block['confirmations']),
                'confirmers'          => array_map($person, $block['confirmer_ids']),
                'photos'              => ($photos->get($site->id) ?? collect())
                    ->map(fn (Gallery $g) => storageUrl($g->path))
                    ->values()
                    ->all(),
                'nearby'              => $this->nearbyFor($site),
                'possible_duplicates' => array_map('intval', $block['possible_duplicates']),
                'merged_into'         => $block['merged_into'] === null ? null : (int) $block['merged_into'],
            ]);
        }
    }

    /** Other places an admin might merge this into: not rejected, nearest first. */
    private function nearbyFor(Site $site): array
    {
        if ($site->latitude === null || $site->longitude === null) {
            return [];
        }

        return $this->around
            ->find(
                (float) $site->latitude,
                (float) $site->longitude,
                (float) config('community.nearby_radius_m', 100),
                fn ($q) => $q->where('sites.id', '!=', $site->id)->where('submission_status', '!=', 'rejected')
            )
            ->map(fn (array $row) => [
                'id'         => (int) $row['site']->id,
                'name'       => $row['site']->getRawOriginal('name'),
                'distance_m' => (int) round($row['distance_m']),
                'status'     => $row['site']->submission_status,
            ])
            ->all();
    }

    /**
     * The duplicate's contributor and confirmers, as confirmers of the target.
     *
     * Never the target's own contributor, nobody twice. Each keeps the
     * position they stood at; the contributor's is the duplicate's own pin.
     * Marked `via: merge` so it does not count against their daily cap.
     */
    private function adoptConfirmers(Site $source, array $block, array $target): array
    {
        $entries = array_merge(
            [[
                'user_id'    => (int) ($block['submitted_by'] ?? 0),
                'latitude'   => (float) $source->latitude,
                'longitude'  => (float) $source->longitude,
                'accuracy_m' => $block['accuracy_m'],
                'at'         => $block['submitted_at'] ?? $source->created_at?->toIso8601String(),
            ]],
            $block['confirmations']
        );

        $owner = (int) ($target['submitted_by'] ?? 0);

        foreach ($entries as $entry) {
            $userId = (int) ($entry['user_id'] ?? 0);

            if (!$userId || $userId === $owner || in_array($userId, $target['confirmer_ids'], true)) {
                continue;
            }

            $target['confirmations'][] = array_merge($entry, [
                'user_id'     => $userId,
                'via'         => 'merge',
                'merged_from' => (int) $source->id,
            ]);
            $target['confirmer_ids'][] = $userId;
        }

        return $target;
    }

    /**
     * The duplicate's photos join the target's gallery, up to its limit, behind its own.
     *
     * @return array<int,string> the stored paths that moved
     */
    private function movePhotos(Site $source, Site $target): array
    {
        $room = (int) config('community.max_gallery', 10) - $target->gallery()->count();

        if ($room <= 0) {
            return [];
        }

        $next = (int) $target->gallery()->max('sort_order') + 1;

        return $source->gallery()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit($room)
            ->get()
            ->each(function (Gallery $photo) use ($target, &$next) {
                $photo->forceFill([
                    'galleryable_id' => $target->id,
                    'is_cover'       => false,
                    'sort_order'     => $next++,
                ])->save();
            })
            ->pluck('path')
            ->all();
    }
}
