<?php

namespace App\Http\Requests\Trip;

use App\Services\Trip\OwnTrip;

/** Turn the cart into a trip the traveller builds by hand. See OwnTrip. */
class StartOwnTripRequest extends CartRequest
{
    public function rules(): array
    {
        return [
            // The open cart when left out.
            'trip_id' => 'nullable|integer',
            'days'    => 'required|integer|min:1|max:' . OwnTrip::MAX_DAYS,
            'title'   => 'nullable|string|max:120',
            // The towns the trip is around: where "Find places" looks.
            'town_site_ids'   => 'nullable|array|max:8',
            'town_site_ids.*' => 'integer',
        ];
    }
}
