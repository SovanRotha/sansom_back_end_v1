<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * The record must exist and the signed-in person must be allowed to use it.
 * The "exists" rule skips the owner check, because it does not go through the model.
 */
class Own implements ValidationRule
{
    /** @param  class-string<Model>  $model */
    public function __construct(private readonly string $model) {}

    /** @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $isUsable = filter_var($value, FILTER_VALIDATE_INT) !== false
            && $this->model::query()->whereKey($value)->exists();

        if (! $isUsable) {
            $fail('validation.exists')->translate();
        }
    }
}
