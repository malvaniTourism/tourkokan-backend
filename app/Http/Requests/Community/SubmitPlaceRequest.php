<?php

namespace App\Http\Requests\Community;

/**
 * A new place, as the Share-a-place form sends it (multipart).
 *
 * Whether the category may be added, the town is a live town close enough
 * and the position is accurate enough are refusals with a reason, decided by
 * CommunityPlaces — not validation errors — so the app can explain each. A
 * town hidden after the form loaded its options is `town_too_far`, not a 422.
 */
class SubmitPlaceRequest extends CommunityRequest
{
    protected bool $membersOnly = true;

    public function rules(): array
    {
        return $this->positionRules() + [
            'name'        => 'required|string|between:2,100',
            'mr_name'     => 'nullable|string|max:100',
            'category_id' => 'required|integer',
            // Picked from community/options, which lists only towns.
            'parent_id'   => 'required|integer',
            'description' => 'nullable|string|max:1000',
            'access'      => 'required|in:public,private',
            'accuracy_m'  => 'required|numeric|min:0',
            'photos'      => 'required|array|min:1|max:' . (int) config('community.max_photos', 3),
            'photos.*'    => 'required|image|mimes:jpeg,jpg,png,webp|max:5120',
        ];
    }
}
