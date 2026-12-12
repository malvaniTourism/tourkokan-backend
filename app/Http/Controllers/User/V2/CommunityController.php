<?php

namespace App\Http\Controllers\User\V2;

use App\Http\Controllers\BaseController;
use App\Http\Requests\Community\CommunityOptionsRequest;
use App\Http\Requests\Community\ConfirmPlaceRequest;
use App\Http\Requests\Community\NearbyPlacesRequest;
use App\Http\Requests\Community\SubmitPlaceRequest;
use App\Services\Community\CommunityPlaces;

/**
 * Share your place — a traveller adds a public place they are standing at,
 * or confirms one someone else added. See App\Services\Community.
 *
 * Refusals are HTTP 200 with `success: false` and `data.reason`, like the
 * trip endpoints, so the app says each one in the reader's language; the
 * English messages here are a fallback. Guests are refused by the requests
 * (`sign_in_required`) before any of this runs.
 */
class CommunityController extends BaseController
{
    public function __construct(private CommunityPlaces $places)
    {
    }

    public function options(CommunityOptionsRequest $request)
    {
        return $this->sendResponse(
            $this->places->options($this->float($request, 'latitude'), $this->float($request, 'longitude')),
            'Share a place.'
        );
    }

    public function nearby(NearbyPlacesRequest $request)
    {
        return $this->sendResponse(
            $this->places->nearby(auth()->user(), (float) $request->input('latitude'), (float) $request->input('longitude')),
            'Places near you.'
        );
    }

    public function submit(SubmitPlaceRequest $request)
    {
        $result = $this->places->submit(
            auth()->user(),
            $request->safe()->except('photos'),
            (array) $request->file('photos', [])
        );

        if (!$result['ok']) {
            return $this->refusal($result);
        }

        return $this->sendResponse(
            ['outcome' => $result['outcome'], 'place' => $result['place']],
            $result['outcome'] === 'confirmed'
                ? 'Someone already added this — we counted you as confirming it.'
                : "Thanks! We'll check it."
        );
    }

    public function confirm(ConfirmPlaceRequest $request)
    {
        $result = $this->places->confirm(
            auth()->user(),
            $request->integer('site_id'),
            (float) $request->input('latitude'),
            (float) $request->input('longitude'),
            (float) $request->input('accuracy_m')
        );

        if (!$result['ok']) {
            return $this->refusal($result);
        }

        return $this->sendResponse(['place' => $result['place']], 'Thanks for confirming!');
    }

    public function mine()
    {
        return $this->sendResponse($this->places->mine(auth()->user()), 'Your contributions.');
    }

    private function refusal(array $result)
    {
        return $this->sendError(
            $this->message($result['reason']),
            ['reason' => $result['reason']] + ($result['data'] ?? []),
            200
        );
    }

    private function float(CommunityOptionsRequest $request, string $key): ?float
    {
        return $request->filled($key) ? (float) $request->input($key) : null;
    }

    /** English fallback for each refusal. The app says these in the reader's language. */
    private function message(string $reason): string
    {
        return match ($reason) {
            'inaccurate_location' => 'Your location is not accurate enough yet. Step outside or wait a moment, then try again.',
            'invalid_category'    => 'That kind of place cannot be shared here. Running a business? List it as a vendor.',
            'town_too_far'        => 'That town is too far from where you are standing.',
            'daily_limit'         => 'You have reached today\'s limit. Please try again tomorrow.',
            'already_listed'      => 'This place is already on Tourkokan.',
            'already_submitted'   => 'You have already shared this place. We will check it soon.',
            'already_confirmed'   => 'You have already confirmed this place.',
            'not_found'           => 'That place is no longer waiting for confirmation.',
            'own_place'           => 'You added this place, so you cannot confirm it.',
            'too_far'             => 'You need to be at the place to confirm it.',
            default               => 'That could not be done.',
        };
    }
}
