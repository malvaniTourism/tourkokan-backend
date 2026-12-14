<?php

namespace App\Http\Requests\Trip;

/**
 * Where the traveller is, and which place in their plan they are heading to.
 * See DayRoute::toPlace.
 */
class NavRouteRequest extends CartRequest
{
    public function rules(): array
    {
        return [
            'trip_id'   => 'required|integer',
            'site_id'   => 'required|integer',
            'latitude'  => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ];
    }
}
