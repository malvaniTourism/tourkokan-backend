<?php

namespace App\Services\Trip;

use App\Models\SavedTrip;
use App\Models\Site;
use App\Models\TripPlacement;
use Illuminate\Support\Collection;

/**
 * A trip the traveller builds by hand: no model, no free plan spent.
 *
 * Two lists on one `saved_trips` row, with nothing new in the schema:
 *
 *  - the **shortlist** is the trip's cart: `favourites` rows carrying its
 *    `trip_id`, plus the pins in `custom_stops`, exactly as before planning;
 *  - **my trip** is the `itinerary` JSON, the same shape a generated plan is
 *    stored in, holding only the places the traveller has confirmed, on the
 *    day they put them, in their order.
 *
 * `filters.self_built` marks the row; `filters.contacted` holds the places
 * they have marked as contacted. The row is `generated` from the start, so it
 * shows in My trips and every read path (getTrip, dayRoute) works on it.
 *
 * Nothing here is asked of a model. Stops carry no times and no notes: the
 * traveller has not given any, and inventing them is what the AI plan is for.
 */
class OwnTrip
{
    /** Longer than the planner offers: the traveller is not spending a plan. */
    public const MAX_DAYS = 14;

    public function __construct(
        private ItineraryAssembler $assembler,
        private TripCart $cart,
    ) {
    }

    public static function isSelfBuilt(?SavedTrip $trip): bool
    {
        return (bool) data_get($trip?->filters, 'self_built', false);
    }

    /**
     * Turn the traveller's cart into their own trip, with empty days.
     *
     * The cart's places stay where they are and become the shortlist, so the
     * traveller can go on adding to it from anywhere in the app by trip id.
     *
     * @return array{ok: bool, reason: string|null}
     */
    public function start(SavedTrip $trip, int $days, ?string $title, ?array $townIds = null): array
    {
        if ($trip->status !== 'draft') {
            return $this->fail('not_a_draft');
        }

        $days = max(1, min(self::MAX_DAYS, $days));

        $trip->forceFill([
            'status'  => 'generated',
            'days'    => $days,
            'title'   => $this->title($title) ?? $trip->title,
            'filters' => $this->withTowns(
                array_merge((array) $trip->filters, ['self_built' => true]),
                $townIds
            ),
        ]);
        $trip->forceFill(['itinerary' => $this->build($trip, array_fill(0, $days, []))])->save();

        TripPlacement::recordFor($trip);

        return ['ok' => true, 'reason' => null];
    }

    /**
     * Save my trip: each day's places, in order. Days may be empty, and the
     * number of days may change, up to MAX_DAYS.
     *
     * A place must be on the shortlist, one of the trip's own pins, or an
     * approved place anybody could find in the app.
     *
     * @param  array<int,array{stops?: array<int,array{site_id:int}>}>  $days
     * @return array{ok: bool, reason: string|null}
     */
    public function save(SavedTrip $trip, array $days, ?string $title = null, ?array $townIds = null): array
    {
        if (!self::isSelfBuilt($trip)) {
            return $this->fail('not_self_built');
        }
        if (count($days) < 1 || count($days) > self::MAX_DAYS) {
            return $this->fail('days_out_of_range');
        }

        // Validated input can come back with the day keys out of order (an
        // empty day is listed after the full ones), so order them first.
        ksort($days);

        $pins      = $this->cart->customSites($trip)->keyBy(fn (Site $s) => (int) $s->id);
        $shortlist = $this->shortlistIds($trip);

        $byDay = [];
        $seen  = [];

        foreach (array_values($days) as $day) {
            $ids = array_map(
                fn ($stop) => (int) ($stop['site_id'] ?? 0),
                array_values((array) ($day['stops'] ?? []))
            );

            if (count($ids) > TripEditor::MAX_STOPS_PER_DAY) {
                return $this->fail('day_too_full');
            }

            foreach ($ids as $id) {
                if ($id === 0 || ($id < 0 && !$pins->has($id))) {
                    return $this->fail('place_unavailable');
                }
                if (isset($seen[$id])) {
                    return $this->fail('already_in_plan');
                }
                $seen[$id] = true;
            }

            $byDay[] = $ids;
        }

        // A place not on the shortlist must still be one the app lists.
        $others = array_values(array_filter(
            array_keys($seen),
            fn ($id) => $id > 0 && !isset($shortlist[$id])
        ));
        if ($others !== [] && Site::approved()->whereIn('id', $others)->count() !== count($others)) {
            return $this->fail('place_unavailable');
        }

        $trip->forceFill([
            'days'    => count($byDay),
            'title'   => $this->title($title) ?? $trip->title,
            'filters' => $this->withTowns((array) $trip->filters, $townIds),
        ]);
        $trip->forceFill(['itinerary' => $this->build($trip, $byDay, $pins->values())])->save();

        TripPlacement::recordFor($trip);

        return ['ok' => true, 'reason' => null];
    }

    /**
     * Mark a shortlisted place as contacted, or not. The traveller's own note
     * that they have called, kept with the trip; Tourkokan does not check it.
     */
    public function setContacted(SavedTrip $trip, int $siteId, bool $contacted): array
    {
        if (!self::isSelfBuilt($trip)) {
            return $this->fail('not_self_built');
        }

        $list = array_values(array_filter(
            array_map('intval', (array) data_get($trip->filters, 'contacted', [])),
            fn ($id) => $id !== $siteId
        ));
        if ($contacted) {
            $list[] = $siteId;
        }

        $trip->forceFill([
            'filters' => array_merge((array) $trip->filters, ['contacted' => $list]),
        ])->save();

        return ['ok' => true, 'reason' => null];
    }

    /**
     * The shortlist as the app lists it: the cart's places then its pins, in
     * the same shape a cart row has.
     *
     * @return array<int,array<string,mixed>>
     */
    public function shortlist(SavedTrip $trip, CandidateFetcher $candidates): array
    {
        return $candidates->present($this->cart->contents($trip)->concat($this->cart->customSites($trip)));
    }

    /** @return array<int,int> */
    public function contacted(SavedTrip $trip): array
    {
        return array_values(array_unique(array_map('intval', (array) data_get($trip->filters, 'contacted', []))));
    }

    /**
     * The itinerary JSON for the given days, built from our own rows the same
     * way an edited plan is: legs, bus options and place facts all read live.
     *
     * @param  array<int,array<int,int>>  $byDay  site ids per day, in order
     */
    private function build(SavedTrip $trip, array $byDay, ?Collection $pins = null): array
    {
        $clean = [];
        foreach (array_values($byDay) as $i => $ids) {
            $clean[] = [
                'day'   => $i + 1,
                'theme' => '',
                'stops' => array_map(fn ($id) => [
                    'site_id' => (int) $id,
                    'arrive'  => null,
                    'depart'  => null,
                    'note'    => '',
                    'stay'    => false,
                ], $ids),
            ];
        }

        $all = array_merge([], ...array_values($byDay));

        $itinerary = $this->assembler->rehydrate(
            ['trip' => ['title' => $trip->title ?: 'My own trip', 'summary' => ''], 'warnings' => []],
            $clean,
            $pins ?? collect(),
            // Every place in it is the traveller's own choice.
            $all,
        );

        $itinerary['self_built'] = true;
        $itinerary['edited_at']  = now()->toIso8601String();

        return $itinerary;
    }

    /** @return array<int,bool> site id => true */
    private function shortlistIds(SavedTrip $trip): array
    {
        return $trip->favourites()
            ->where('favouritable_type', (new Site())->getMorphClass())
            ->pluck('favouritable_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }

    /**
     * The towns the traveller chose, when they sent any: only real towns, in
     * their order. Left as they were when none are sent.
     */
    private function withTowns(array $filters, ?array $townIds): array
    {
        if ($townIds === null) {
            return $filters;
        }

        $ids   = array_values(array_unique(array_map('intval', $townIds)));
        $towns = Site::towns()->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $filters['town_site_ids'] = array_values(array_filter($ids, fn ($id) => in_array($id, $towns, true)));

        return $filters;
    }

    private function title(?string $title): ?string
    {
        $title = trim((string) $title);

        return $title === '' ? null : mb_substr($title, 0, 120);
    }

    private function fail(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason];
    }
}
