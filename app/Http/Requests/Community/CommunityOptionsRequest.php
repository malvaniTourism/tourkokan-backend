<?php

namespace App\Http\Requests\Community;

/**
 * What the Share-a-place form offers. The position is optional: with one,
 * towns come back nearest first.
 */
class CommunityOptionsRequest extends CommunityRequest
{
    public function rules(): array
    {
        return $this->positionRules(false);
    }
}
