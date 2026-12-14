<?php

namespace App\Http\Requests\Community;

/**
 * "Yes, I'm here" — confirming a place someone else shared.
 */
class ConfirmPlaceRequest extends CommunityRequest
{
    protected bool $membersOnly = true;

    public function rules(): array
    {
        return $this->positionRules() + [
            'site_id'    => 'required|integer',
            'accuracy_m' => 'required|numeric|min:0',
        ];
    }
}
