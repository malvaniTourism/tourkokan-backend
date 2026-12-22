<?php

namespace App\Services\Geo;

use App\Models\Site;

/**
 * A site's position as Google has it, and keeping it so.
 *
 * Kept in `meta_data.google`:
 *   place_id      Google's id for the place — kept for good
 *   name          Google's name for it, when the place was matched
 *   lat, lng      the position last written from Google, to tell a later
 *                 hand edit from our own write
 *   refreshed_at  when the position was last asked of Google
 *   previous      the position the site had before Google's, for undoing
 *   status        absent while in use; "manual" once someone moved the pin
 *                 by hand (it is then never refreshed over); "gone" when
 *                 Google no longer knows the id
 *
 * Google's other spellings of the name go in `meta_data.aliases`, which the
 * name searches also match (NameSearch). The site's own name, Marathi name,
 * parent and stop type are never changed: the MSRTC route import and sync
 * find stops by that name.
 */
class SiteGooglePosition
{
    /** About a metre: a hand-moved pin moves further than rounding does. */
    private const SAME = 0.00001;

    public function __construct(private readonly GooglePlaces $google)
    {
    }

    /**
     * Write a matched Google place onto the site. $askedAt: when Google gave
     * this position (default now), so the refresh comes before it is 30 days
     * old even when it was asked long before being applied.
     */
    public function accept(Site $site, string $placeId, string $googleName, float $lat, float $lng, ?\DateTimeInterface $askedAt = null): void
    {
        $meta   = is_array($site->meta_data) ? $site->meta_data : [];
        $before = $meta['google']['previous'] ?? (
            is_numeric($site->latitude) && (float) $site->latitude != 0.0
                ? ['lat' => (float) $site->latitude, 'lng' => (float) $site->longitude]
                : null
        );

        $meta['google'] = array_filter([
            'place_id'     => $placeId,
            'name'         => $googleName,
            'lat'          => $lat,
            'lng'          => $lng,
            'refreshed_at' => ($askedAt ? \Illuminate\Support\Carbon::instance($askedAt) : now())->toIso8601String(),
            'previous'     => $before,
        ], fn ($v) => $v !== null);

        if ($googleName !== '' && ! $this->isOwnName($site, $googleName)) {
            $aliases = array_values(array_filter((array) ($meta['aliases'] ?? []), 'is_string'));
            if (! in_array(mb_strtolower($googleName), array_map('mb_strtolower', $aliases), true)) {
                $aliases[] = $googleName;
            }
            $meta['aliases'] = $aliases;
        }

        $site->forceFill(['latitude' => $lat, 'longitude' => $lng, 'meta_data' => $meta])->save();
    }

    /**
     * Ask Google for the site's position again.
     *
     * @return string refreshed | moved_by_hand | gone | unavailable | not_google
     */
    public function refresh(Site $site): string
    {
        $meta   = is_array($site->meta_data) ? $site->meta_data : [];
        $google = $meta['google'] ?? null;

        if (! is_array($google) || empty($google['place_id']) || isset($google['status'])) {
            return 'not_google';
        }

        // Someone moved the pin since we wrote it: theirs stands, and the
        // position we copied from Google is no longer held.
        if (isset($google['lat'], $google['lng'])
            && (abs((float) $site->latitude - (float) $google['lat']) > self::SAME
                || abs((float) $site->longitude - (float) $google['lng']) > self::SAME)) {
            unset($google['lat'], $google['lng']);
            $google['status'] = 'manual';
            $meta['google']   = $google;
            $site->forceFill(['meta_data' => $meta])->save();

            return 'moved_by_hand';
        }

        $now = $this->google->location($google['place_id']);

        if ($now === null) {
            return 'unavailable';
        }

        if (! empty($now['gone'])) {
            $google['status']  = 'gone';
            $google['gone_at'] = now()->toIso8601String();
            $meta['google']    = $google;
            $site->forceFill(['meta_data' => $meta])->save();

            return 'gone';
        }

        $google['lat']          = $now['lat'];
        $google['lng']          = $now['lng'];
        $google['refreshed_at'] = now()->toIso8601String();
        $meta['google']         = $google;
        $site->forceFill(['latitude' => $now['lat'], 'longitude' => $now['lng'], 'meta_data' => $meta])->save();

        return 'refreshed';
    }

    private function isOwnName(Site $site, string $name): bool
    {
        $key = fn (?string $n) => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $n));

        return in_array($key($name), [$key($site->getRawOriginal('name')), $key($site->getRawOriginal('mr_name'))], true);
    }
}
