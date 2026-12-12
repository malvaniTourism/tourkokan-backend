<?php

namespace App\Http\Requests\Trip;

/**
 * Which day of a saved plan to draw on the map. See DayRoute.
 */
class DayRouteRequest extends CartRequest
{
    public function rules(): array
    {
        return [
            'trip_id' => 'required|integer',
            'day'     => 'required|integer|min:1|max:30',
        ];
    }
}
