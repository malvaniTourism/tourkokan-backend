<?php

namespace App\Http\Requests\Trip;

use App\Services\Trip\TripEditor;

/**
 * A generated plan as the traveller rearranged it: each day's places, in
 * order, with the times beside them. See TripEditor, which checks the places
 * and rebuilds the rest.
 */
class UpdatePlanRequest extends CartRequest
{
    public function rules(): array
    {
        return [
            'trip_id' => 'required|integer',

            // The editor holds the count to the plan's own days; this only
            // bounds the payload.
            'days'         => 'required|array|min:1|max:30',
            'days.*'       => 'array',
            // A day's places plus the night's stay.
            'days.*.stops' => 'required|array|min:1|max:' . (TripEditor::MAX_STOPS_PER_DAY + 1),

            'days.*.stops.*.site_id' => 'required|integer',
            'days.*.stops.*.arrive'  => 'nullable|date_format:H:i',
            'days.*.stops.*.depart'  => 'nullable|date_format:H:i',
            'days.*.stops.*.stay'    => 'sometimes|boolean',
        ];
    }
}
