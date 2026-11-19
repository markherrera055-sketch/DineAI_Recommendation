<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Reads the optional `?include=` query parameter: a comma-separated list of related data
 * the client wants loaded with the response (e.g. `?include=categories,menu_items`).
 *
 * Only names the endpoint allows are accepted. Anything else is a validation error (422)
 * rather than being ignored, so a typo doesn't silently return less than the client asked for.
 */
final class IncludeParameter
{
    /**
     * @param  list<string>  $allowed
     * @return list<string> the requested includes, without duplicates
     *
     * @throws ValidationException
     */
    public static function parse(Request $request, array $allowed): array
    {
        $raw = $request->query('include');

        if ($raw === null || $raw === '') {
            return [];
        }

        if (! is_string($raw)) {
            throw ValidationException::withMessages([
                'include' => 'The include parameter must be a comma-separated list, e.g. include='.implode(',', $allowed).'.',
            ]);
        }

        $requested = array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)), fn (string $name) => $name !== '')));
        $unknown = array_diff($requested, $allowed);

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'include' => 'Unknown include: '.implode(', ', $unknown).'. Allowed: '.implode(', ', $allowed).'.',
            ]);
        }

        return $requested;
    }
}
