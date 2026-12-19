<?php

namespace App\Http\Requests\Trip;

use App\Services\Trip\OwnTrip;
use App\Services\Trip\TripEditor;

/**
 * A hand-built trip as the traveller arranged it: each day's places in
 * order. Days may be empty. See OwnTrip, which checks the places.
 */
class SaveOwnTripRequest extends CartRequest
{
    public function rules(): array
    {
        return [
            'trip_id'                => 'required|integer',
            'title'                  => 'nullable|string|max:120',
            // The towns the trip is around: where "Find places" looks.
            'town_site_ids'   => 'nullable|array|max:8',
            'town_site_ids.*' => 'integer',
            'days'                   => 'required|array|min:1|max:' . OwnTrip::MAX_DAYS,
            'days.*'                 => 'array',
            'days.*.stops'           => 'present|array|max:' . TripEditor::MAX_STOPS_PER_DAY,
            'days.*.stops.*.site_id' => 'required|integer',
        ];
    }
}
