<?php

namespace App\Http\Controllers\User\V2;

use App\Http\Controllers\BaseController;
use App\Http\Requests\Trip\MarkContactedRequest;
use App\Http\Requests\Trip\SaveOwnTripRequest;
use App\Http\Requests\Trip\StartOwnTripRequest;
use App\Models\SavedTrip;
use App\Services\Trip\CandidateFetcher;
use App\Services\Trip\ItineraryAssembler;
use App\Services\Trip\OwnTrip;
use App\Services\Trip\TripCart;
use Illuminate\Http\Request;

/**
 * "Build my own trip": a shortlist and the traveller's own days, with no AI.
 *
 * Free, so none of this sits behind verified.email or throttle:trip; the
 * writes carry throttle:writes like the cart's. See OwnTrip.
 */
class OwnTripController extends BaseController
{
    public function __construct(
        private OwnTrip $own,
        private TripCart $cart,
        private CandidateFetcher $candidates,
        private ItineraryAssembler $assembler,
    ) {
    }

    public function start(StartOwnTripRequest $request)
    {
        $trip = $this->cart->resolve(auth()->user(), $request->integer('trip_id') ?: null, create: true);

        if (!$trip) {
            return $this->sendError('That trip is no longer available.', ['reason' => 'trip_not_found'], 200);
        }

        $result = $this->own->start(
            $trip,
            $request->integer('days'),
            $request->input('title'),
            $request->has('town_site_ids') ? (array) $request->input('town_site_ids') : null,
        );

        if (!$result['ok']) {
            return $this->sendError($this->message($result['reason']), ['reason' => $result['reason']], 200);
        }

        return $this->sendResponse($this->present($trip->fresh()), 'Your trip is ready to fill in.');
    }

    public function show(Request $request)
    {
        $trip = $this->own((int) $request->input('trip_id'));

        if (!$trip) {
            return $this->sendError('That trip is no longer available.', ['reason' => 'trip_not_found'], 200);
        }

        return $this->sendResponse($this->present($trip), 'Your trip.');
    }

    public function save(SaveOwnTripRequest $request)
    {
        $trip = $this->own($request->integer('trip_id'));

        if (!$trip) {
            return $this->sendError('That trip is no longer available.', ['reason' => 'trip_not_found'], 200);
        }

        $result = $this->own->save(
            $trip,
            (array) $request->validated('days'),
            $request->input('title'),
            $request->has('town_site_ids') ? (array) $request->input('town_site_ids') : null,
        );

        if (!$result['ok']) {
            return $this->sendError($this->message($result['reason']), ['reason' => $result['reason']], 200);
        }

        return $this->sendResponse($this->present($trip->fresh()), 'Your changes are saved.');
    }

    public function contacted(MarkContactedRequest $request)
    {
        $trip = $this->own($request->integer('trip_id'));

        if (!$trip) {
            return $this->sendError('That trip is no longer available.', ['reason' => 'trip_not_found'], 200);
        }

        $this->own->setContacted($trip, $request->integer('site_id'), $request->boolean('contacted'));

        return $this->sendResponse(['contacted' => $this->own->contacted($trip->fresh())], 'Saved.');
    }

    /** The caller's own hand-built trip, or null. */
    private function own(int $tripId): ?SavedTrip
    {
        $trip = SavedTrip::where('user_id', auth()->id())->where('id', $tripId)->first();

        return $trip && $trip->status === 'generated' && OwnTrip::isSelfBuilt($trip) ? $trip : null;
    }

    private function present(SavedTrip $trip): array
    {
        return [
            'trip_id'    => (int) $trip->id,
            'self_built' => true,
            'title'      => $trip->title,
            'days'       => (int) $trip->days,
            'itinerary'  => $this->assembler->withPlaceFacts((array) $trip->itinerary),
            'shortlist'  => $this->own->shortlist($trip, $this->candidates),
            'contacted'  => $this->own->contacted($trip),
            'town_site_ids' => array_map('intval', (array) data_get($trip->filters, 'town_site_ids', [])),
            'max_days'   => OwnTrip::MAX_DAYS,
        ];
    }

    /** Copy for a refusal. The app says these in the reader's language. */
    private function message(?string $reason): string
    {
        return match ($reason) {
            'not_a_draft'       => 'This trip is already planned. Start a new one from your trip list.',
            'days_out_of_range' => 'A trip can have 1 to ' . OwnTrip::MAX_DAYS . ' days.',
            'day_too_full'      => 'That is too many places for one day. Move some to another day.',
            'already_in_plan'   => 'A place appears twice in your trip. Keep it on one day only.',
            'place_unavailable' => 'One of the places is no longer listed. Take it out and save again.',
            default             => 'We could not save your trip.',
        };
    }
}
