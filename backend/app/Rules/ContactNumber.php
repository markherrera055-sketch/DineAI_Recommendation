<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A Philippine mobile or landline number, e.g. "0917 123 4567", "+63 917 123 4567" or "(043) 288-1234".
 */
class ContactNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $digits = preg_replace('/\D/', '', (string) $value);

        if (! preg_match('/^[0-9+()\-\s]+$/', (string) $value) || strlen($digits) < 7 || strlen($digits) > 13) {
            $fail('Please enter a valid :attribute, such as 0917 123 4567.');
        }
    }
}
