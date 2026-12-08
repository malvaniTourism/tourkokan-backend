<?php

namespace App\Rules;

use App\Models\Site;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A business's `parent_id`: one of the towns it can be registered in (Site::towns),
 * not any place at all — a temple, a district, or a town not yet live.
 *
 * Usage: 'parent_id' => ['required', new Town]
 */
class Town implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_numeric($value) || !Site::towns()->whereKey((int) $value)->exists()) {
            $fail('Choose the town or village your business is in.');
        }
    }
}
