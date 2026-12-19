<?php

namespace App\Http\Requests\Trip;

/** The traveller's own mark that they have contacted a shortlisted place. */
class MarkContactedRequest extends CartRequest
{
    public function rules(): array
    {
        return [
            'trip_id'   => 'required|integer',
            'site_id'   => 'required|integer',
            'contacted' => 'required|boolean',
        ];
    }
}
