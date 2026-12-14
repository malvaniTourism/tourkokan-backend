<?php

namespace App\Services\Geo;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Google Places API (New), for finding a site's place and keeping its
 * position fresh.
 *
 * WHAT IT ASKS, AND WHAT IT COSTS
 *
 * search(): Text Search with the place's id, name, position, types and
 * address — the Text Search Pro SKU. Once per site, when matching.
 *
 * location(): Place Details with the position only — the Place Details
 * Essentials SKU. Once per matched site a month, for the refresh.
 *
 * Both count against `services.google_places.monthly_cap`; past it nothing is
 * asked and the callers stop.
 *
 * WHAT MAY BE KEPT
 *
 * Google's terms let a place id be stored for good, but a position taken
 * from Places only for 30 days. Sites keep the id; their position is asked
 * again before the 30 days are up (sites:google-refresh).
 */
class GooglePlaces
{
    private const BASE = 'https://places.googleapis.com/v1/';

    private const SEARCH_FIELDS = 'places.id,places.displayName,places.location,places.types,places.formattedAddress';

    public function configured(): bool
    {
        return filled(config('services.google_places.key'));
    }

    /**
     * Places for a text query inside a rectangle, best first. Null when
     * nothing could be asked (no key, the month's cap, Google failed); an
     * empty list when Google found nothing.
     *
     * @param array{south: float, west: float, north: float, east: float} $box
     * @return array<int, array{place_id: string, name: string, lat: float, lng: float, types: string[], address: string}>|null
     */
    public function search(string $query, array $box, int $limit = 5): ?array
    {
        $response = $this->send('post', 'places:searchText', self::SEARCH_FIELDS, [
            'textQuery'          => $query,
            'pageSize'           => $limit,
            'languageCode'       => 'en',
            'regionCode'         => 'IN',
            'locationRestriction' => ['rectangle' => [
                'low'  => ['latitude' => $box['south'], 'longitude' => $box['west']],
                'high' => ['latitude' => $box['north'], 'longitude' => $box['east']],
            ]],
        ]);

        if ($response === null) {
            return null;
        }

        $places = [];
        foreach ($response['places'] ?? [] as $place) {
            if (! isset($place['id'], $place['location']['latitude'], $place['location']['longitude'])) {
                continue;
            }
            $places[] = [
                'place_id' => $place['id'],
                'name'     => (string) ($place['displayName']['text'] ?? ''),
                'lat'      => (float) $place['location']['latitude'],
                'lng'      => (float) $place['location']['longitude'],
                'types'    => (array) ($place['types'] ?? []),
                'address'  => (string) ($place['formattedAddress'] ?? ''),
            ];
        }

        return $places;
    }

    /**
     * A place's position now. `['gone' => true]` when Google no longer knows
     * the id; null when nothing could be asked.
     *
     * @return array{lat?: float, lng?: float, gone?: bool}|null
     */
    public function location(string $placeId): ?array
    {
        $response = $this->send('get', 'places/' . rawurlencode($placeId), 'location', null, $gone);

        if ($gone) {
            return ['gone' => true];
        }

        if (! isset($response['location']['latitude'], $response['location']['longitude'])) {
            return null;
        }

        return [
            'lat' => (float) $response['location']['latitude'],
            'lng' => (float) $response['location']['longitude'],
        ];
    }

    private function send(string $method, string $path, string $fields, ?array $body, ?bool &$gone = null): ?array
    {
        $gone = false;

        if (! $this->configured() || ! $this->withinCap()) {
            return null;
        }

        try {
            $request = Http::timeout(15)
                // A dropped connection or a busy Google is tried again, waiting
                // longer each time, before the run is stopped.
                ->retry([1000, 3000, 8000], fn ($e) => ! ($e instanceof \Illuminate\Http\Client\RequestException)
                    || in_array($e->response?->status(), [429, 500, 502, 503], true), throw: false)
                ->withHeaders([
                    'X-Goog-Api-Key'   => config('services.google_places.key'),
                    'X-Goog-FieldMask' => $fields,
                ]);

            $response = $method === 'post'
                ? $request->post(self::BASE . $path, $body)
                : $request->get(self::BASE . $path);
        } catch (\Throwable $e) {
            Log::warning('Google Places request failed', ['path' => $path, 'message' => $e->getMessage()]);

            return null;
        }

        // An id Google has retired, or one it never issued.
        if ($response->status() === 404
            || ($response->status() === 400 && str_contains((string) $response->body(), 'INVALID_ARGUMENT') && str_starts_with($path, 'places/'))) {
            $gone = true;

            return null;
        }

        if (! $response->successful()) {
            Log::warning('Google Places answered with an error', ['path' => $path, 'status' => $response->status()]);

            return null;
        }

        return (array) $response->json();
    }

    /** Counts this request against the month, and says whether it may go. */
    private function withinCap(): bool
    {
        $cap     = (int) config('services.google_places.monthly_cap', 0);
        $counter = 'google-places-count:' . now()->format('Y-m');

        Cache::add($counter, 0, now()->addDays(40));

        if ((int) Cache::get($counter, 0) >= $cap) {
            Log::warning('Google Places: monthly cap reached', ['cap' => $cap]);

            return false;
        }

        Cache::increment($counter);

        return true;
    }
}
