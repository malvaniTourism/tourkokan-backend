<?php

namespace App\Services\Community;

use App\Models\Site;

/**
 * The `meta_data.community` block of a shared place.
 *
 * A community place is an ordinary `sites` row; what makes it one is this
 * block, which records who added it, who confirmed it and what was paid.
 *
 * Read defensively, always. `Site` casts `meta_data` to an array, but older
 * rows hold a JSON *string* inside the JSON column (`"{\"type\": \"taluka\"}"`),
 * so the cast hands back a string for those. Nothing here may assume
 * an array, and a row that is not a community place must read as `null`
 * rather than throw.
 *
 * Only CommunityPlaces writes the block, and only on a row with no owner. The
 * block names whom approval pays, so a business (a row with `user_id`) is
 * never a community place whatever its meta_data says, and the vendor forms
 * take it out of what they are sent (`scrub`). It is never serialised either
 * (Site::attributesToArray): it says which users stood at the place, where
 * and when.
 */
final class CommunityMeta
{
    private const DEFAULTS = [
        'submitted_by'        => null,
        'access'              => 'public',
        'accuracy_m'          => null,
        'submitted_at'        => null,
        'confirmations'       => [],
        'confirmer_ids'       => [],
        'possible_duplicates' => [],
        'merged_into'         => null,
        'rewarded_at'         => null,
    ];

    /** The whole of `meta_data` as an array, whatever shape the row holds. */
    public static function all(Site $site): array
    {
        $meta = $site->meta_data;

        if (is_string($meta)) {
            $meta = json_decode($meta, true);
        }

        return is_array($meta) ? $meta : [];
    }

    /** The community block with every key present, or null for any other site. */
    public static function of(Site $site): ?array
    {
        // A business, whatever a vendor's form put in its meta_data. Raw, as
        // `user_id` may not have been selected, and that must not throw.
        if (($site->getAttributes()['user_id'] ?? null) !== null) {
            return null;
        }

        $block = self::all($site)['community'] ?? null;

        if (!is_array($block)) {
            return null;
        }

        $block += self::DEFAULTS;

        foreach (['confirmations', 'confirmer_ids', 'possible_duplicates'] as $list) {
            $block[$list] = is_array($block[$list]) ? array_values($block[$list]) : [];
        }

        $block['confirmer_ids'] = array_map('intval', $block['confirmer_ids']);

        return $block;
    }

    public static function isCommunity(Site $site): bool
    {
        return self::of($site) !== null;
    }

    /**
     * `meta_data` without the community block, in whichever shape it came: for
     * what a client sent (a JSON string or an array) and for what is
     * serialised. Anything without the block is handed back untouched.
     */
    public static function scrub(mixed $meta): mixed
    {
        $decoded = is_string($meta) && str_contains($meta, 'community') ? json_decode($meta, true) : $meta;

        if (!is_array($decoded) || !array_key_exists('community', $decoded)) {
            return $meta;
        }

        unset($decoded['community']);

        return $decoded === [] ? null : $decoded;
    }

    /** Puts the block back on the row, keeping whatever else meta_data held. Does not save. */
    public static function put(Site $site, array $block): void
    {
        $meta = self::all($site);
        $meta['community'] = $block;

        $site->meta_data = $meta;
    }

    /**
     * Everyone who stands behind the place: the person who added it and each
     * confirmer, once each.
     *
     * @return array<int,int>
     */
    public static function people(array $block): array
    {
        return array_values(array_unique(array_filter(array_map('intval', array_merge(
            [$block['submitted_by'] ?? 0],
            $block['confirmer_ids'] ?? []
        )))));
    }
}
