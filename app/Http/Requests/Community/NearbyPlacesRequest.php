<?php

namespace App\Http\Requests\Community;

/**
 * Where the traveller is standing, for "Is it one of these?".
 */
class NearbyPlacesRequest extends CommunityRequest
{
    public function rules(): array
    {
        return $this->positionRules();
    }
}
