<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * Several analytics dashboard sections in one request: the shared filters plus
 * `sections`, a comma-separated list (e.g. `summary,registrations,budgets`).
 */
class AnalyticsBatchRequest extends AnalyticsRequest
{
    /**
     * Sections that take only the shared filters. The ranking table has its own sorting
     * and paging, so it keeps its own endpoint.
     */
    public const SECTIONS = ['summary', 'registrations', 'restaurants', 'food-preferences', 'recommendations', 'engagement', 'budgets', 'ratings'];

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'sections' => ['required', 'array', 'min:1', 'max:'.count(self::SECTIONS)],
            'sections.*' => ['distinct', Rule::in(self::SECTIONS)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'sections.*.in' => 'Unknown dashboard section.',
        ];
    }

    /**
     * @return list<string>
     */
    public function sections(): array
    {
        return array_values($this->validated('sections'));
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('sections'))) {
            $this->merge(['sections' => array_values(array_filter(array_map('trim', explode(',', $this->input('sections')))))]);
        }
    }
}
