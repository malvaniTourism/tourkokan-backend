<?php

namespace App\Services\Trip;

use App\Models\SavedTrip;
use App\Models\Site;
use App\Models\TripPlacement;

/**
 * The traveller's own changes to a generated plan: stops reordered, moved to
 * another day, taken out or added, and times set by hand.
 *
 * The app edits the plan on the phone and sends the whole of it back in one
 * request — the order of each day's places and the times beside them. This
 * treats that the way ItineraryAssembler treats the model's answer: an
 * ordering to check, not facts to store. Every place is checked against what
 * the plan already held or what is live in the catalogue, and every stop,
 * leg and bus time is rebuilt from our own rows.
 *
 * Free: nothing here reaches a model, so no credit is spent.
 */
class TripEditor
{
    /**
     * Places to visit in one day, the night's stay not counted. Above what the
     * planner itself puts in a day, because this is the traveller's call —
     * but bounded, since every stop is a leg to resolve.
     */
    public const MAX_STOPS_PER_DAY = 12;

    public function __construct(private ItineraryAssembler $assembler)
    {
    }

    /**
     * Replace a generated plan with the traveller's arrangement of it.
     *
     * @param  array<int,array{stops: array<int,array<string,mixed>>}>  $days
     *         one entry per day of the plan, each stop `{site_id, arrive,
     *         depart, stay}`, times as HH:MM or null
     *
     * @return array{ok: bool, itinerary: array<string,mixed>|null, reason: string|null}
     */
    public function update(SavedTrip $trip, array $days): array
    {
        $plan    = (array) $trip->itinerary;
        $current = array_values((array) ($plan['days'] ?? []));

        // Days are not added or dropped here: the days were what was planned
        // and paid for, and an empty day is not something to rebuild.
        if (count($days) !== count($current)) {
            return $this->fail('days_changed');
        }

        // What the plan already holds, by site id: the note the planner wrote
        // for each place, whether the traveller chose it, which places were
        // slept at, and the traveller's own pins, which have no row to read.
        $known = [];
        $stays = [];
        $pins  = collect();

        foreach ($current as $day) {
            foreach ((array) ($day['stops'] ?? []) as $stop) {
                $site = (array) ($stop['site'] ?? []);
                $id   = (int) ($site['id'] ?? 0);

                if ($id === 0) {
                    continue;
                }

                $known[$id] = [
                    'note'   => (string) ($stop['note'] ?? ''),
                    'picked' => !empty($site['picked']),
                ];

                if (!empty($stop['stay'])) {
                    $stays[$id] = true;
                }

                if ($id < 0) {
                    $pins->put($id, $this->pin($id, $site));
                }
            }
        }

        // A place the plan did not have must be one anybody could find in the
        // app now. A pin cannot be added here: pins come from the trip's own
        // pasted links, and those were already offered to the planner.
        $asked = collect($days)
            ->flatMap(fn ($day) => array_column((array) ($day['stops'] ?? []), 'site_id'))
            ->map(fn ($id) => (int) $id);
        $new = $asked->reject(fn ($id) => isset($known[$id]))->unique()->values();

        if ($new->contains(fn ($id) => $id <= 0)) {
            return $this->fail('place_unavailable');
        }

        if ($new->isNotEmpty()
            && Site::approved()->whereIn('id', $new->all())->count() !== $new->count()) {
            return $this->fail('place_unavailable');
        }

        $clean  = [];
        $seen   = [];
        $picked = array_keys(array_filter($known, fn ($k) => $k['picked']));

        foreach (array_values($days) as $index => $day) {
            $list   = array_values((array) ($day['stops'] ?? []));
            $stops  = [];
            $sights = 0;
            // When the traveller is free to arrive at the next stop.
            $free   = null;

            foreach ($list as $n => $stop) {
                $id     = (int) $stop['site_id'];
                $stay   = !empty($stop['stay']);
                $arrive = $stop['arrive'] ?? null;
                $depart = $stay ? null : ($stop['depart'] ?? null);

                if ($stay) {
                    // A night's stay closes its day, and only somewhere the
                    // plan already had them sleeping can be one: choosing a
                    // new place to sleep is a booking question, not an edit.
                    if (!isset($stays[$id])) {
                        return $this->fail('not_a_stay');
                    }
                    if ($n !== count($list) - 1) {
                        return $this->fail('stay_not_last');
                    }
                } else {
                    // One visit per place, as in a generated plan. A homestay
                    // slept in twice is one place used twice, so a stay is
                    // not counted here.
                    if (isset($seen[$id])) {
                        return $this->fail('already_in_plan');
                    }
                    $seen[$id] = true;
                    $sights++;
                }

                // Leaving before arriving, or arriving before the last place
                // has been left, is a day that cannot be lived. HH:MM strings
                // order correctly as strings.
                if ($arrive !== null && $depart !== null && $depart < $arrive) {
                    return $this->fail('times_out_of_order');
                }
                if ($free !== null && ($arrive ?? $depart) !== null && ($arrive ?? $depart) < $free) {
                    return $this->fail('times_out_of_order');
                }
                $free = $depart ?? $arrive ?? $free;

                if (!isset($known[$id])) {
                    // Added by the traveller, so theirs.
                    $picked[] = $id;
                }

                $stops[] = [
                    'site_id' => $id,
                    'arrive'  => $arrive,
                    'depart'  => $depart,
                    'note'    => $known[$id]['note'] ?? '',
                    'stay'    => $stay,
                ];
            }

            if ($sights === 0) {
                return $this->fail('empty_day');
            }
            if ($sights > self::MAX_STOPS_PER_DAY) {
                return $this->fail('day_too_full');
            }

            $clean[] = [
                'day'   => $index + 1,
                'theme' => (string) ($current[$index]['theme'] ?? ''),
                'stops' => $stops,
            ];
        }

        $itinerary = $this->assembler->rehydrate(
            ['trip' => (array) ($plan['trip'] ?? []), 'warnings' => (array) ($plan['warnings'] ?? [])],
            $clean,
            $pins->values(),
            $picked,
        );

        // Not about the order of the places, so they stand: how the traveller
        // gets in on day one, and the notices the plan was given.
        foreach (['arrival', 'notices'] as $key) {
            if (isset($plan[$key])) {
                $itinerary[$key] = $plan[$key];
            }
        }

        $itinerary['edited_at'] = now()->toIso8601String();

        $trip->forceFill(['itinerary' => $itinerary])->save();
        TripPlacement::recordFor($trip);

        return ['ok' => true, 'itinerary' => $itinerary, 'reason' => null];
    }

    /**
     * The towns a trip is around, for the places a traveller may add to it.
     *
     * The towns they chose. A trip planned before the stepper saved its towns
     * has none recorded, so the towns its own places are in stand in.
     *
     * @return array<int,int>
     */
    public function townIdsFor(SavedTrip $trip): array
    {
        $chosen = array_values(array_filter(array_map(
            'intval',
            (array) data_get($trip->filters, 'town_site_ids', [])
        )));

        if ($chosen !== []) {
            return $chosen;
        }

        // A hand-built trip may have no days filled in yet; its shortlist
        // (the cart rows) says where it is just as well.
        $placeIds = collect((array) ($trip->itinerary['days'] ?? []))
            ->flatMap(fn ($day) => array_column(array_column((array) ($day['stops'] ?? []), 'site'), 'id'))
            ->concat($trip->favourites()->pluck('favouritable_id'))
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->all();

        $parents = Site::whereIn('id', $placeIds)->whereNotNull('parent_id')->pluck('parent_id')->unique()->all();

        return Site::towns()->whereIn('id', $parents)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * A pasted pin, as the plan stored it, in the shape the rebuild reads.
     * Never saved: a pin must not become a row in `sites` (see TripCart).
     *
     * @param  array<string,mixed>  $site
     */
    private function pin(int $id, array $site): Site
    {
        $pin = new Site([
            'name'      => (string) ($site['name'] ?? 'Your place'),
            'latitude'  => $site['latitude'] ?? null,
            'longitude' => $site['longitude'] ?? null,
        ]);
        $pin->id = $id;
        $pin->syncOriginal();
        $pin->setRelation('categories', collect());

        return $pin;
    }

    private function fail(string $reason): array
    {
        return ['ok' => false, 'itinerary' => null, 'reason' => $reason];
    }
}
