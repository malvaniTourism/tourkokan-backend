<?php

namespace App\Rules;

use App\Models\Category;
use App\Models\Site;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A category a business may be registered under: one the "Register a business" picker
 * offers (CategoryController::businessCategories — `is_business`, live), not a place kind
 * such as a village, a bus stop or a hospital.
 *
 * When a business is edited, a category it already carries stays allowed, so a listing
 * registered before this rule can still be saved without being re-categorised.
 *
 * Usage: 'categories.*' => [new BusinessCategory]            when registering
 *        'categories.*' => [new BusinessCategory($siteId)]   when editing
 */
class BusinessCategory implements ValidationRule
{
    public function __construct(private ?int $siteId = null)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_numeric($value)) {
            $fail('Choose a business category from the list.');
            return;
        }

        $id = (int) $value;

        if (Category::whereKey($id)->where('is_business', true)->whereStatus(true)->exists()) {
            return;
        }

        if ($this->siteId && Site::whereKey($this->siteId)
            ->whereHas('categories', fn ($q) => $q->whereKey($id))->exists()) {
            return;
        }

        $fail('Choose a business category from the list.');
    }
}
