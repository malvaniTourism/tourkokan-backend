<?php

namespace App\Http\Requests\Community;

/**
 * Admin: fold a shared place into the place it duplicates.
 * Admin-only by route middleware.
 */
class MergeSiteRequest extends CommunityRequest
{
    public function rules(): array
    {
        return [
            'site_id'      => 'required|integer|exists:sites,id',
            'into_site_id' => 'required|integer|exists:sites,id|different:site_id',
        ];
    }
}
