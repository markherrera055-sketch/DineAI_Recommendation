<?php

namespace App\Http\Requests;

use App\Enums\Municipality;
use App\Services\Analytics\AnalyticsFilters;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Filters shared by every analytics dashboard endpoint, plus the ranking table's
 * sorting and paging. Access is limited to administrators by the route middleware.
 */
class AnalyticsRequest extends FormRequest
{
    public const SORTS = ['engagement', 'rating', 'reviews', 'favorites', 'recommendations', 'name'];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $today = CarbonImmutable::now(AnalyticsFilters::TIMEZONE)->toDateString();

        return [
            'from' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'to' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today, 'after_or_equal:from'],
            'interval' => ['nullable', Rule::in(AnalyticsFilters::INTERVALS)],
            'municipality' => ['nullable', Rule::in(Municipality::secondDistrictValues())],
            'category' => ['nullable', 'integer', Rule::exists('food_categories', 'id')],
            'sort' => ['nullable', Rule::in(self::SORTS)],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'from.before_or_equal' => 'The start date can’t be in the future.',
            'to.before_or_equal' => 'The end date can’t be in the future.',
            'to.after_or_equal' => 'The end date must be on or after the start date.',
            'municipality.in' => 'Please choose one of the 2nd District municipalities.',
            'category.exists' => 'Please choose one of the listed food categories.',
        ];
    }

    /**
     * Keep ranges and time series to a size the dashboard can draw.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $filters = $this->filters();

                if ($filters->days() > AnalyticsFilters::MAX_RANGE_DAYS) {
                    $validator->errors()->add('from', 'Please choose a range of at most 5 years.');
                } elseif ($filters->interval === 'day' && $filters->days() > AnalyticsFilters::MAX_DAILY_DAYS) {
                    $validator->errors()->add('interval', 'Daily view covers up to one year. Choose weekly, monthly or yearly for longer ranges.');
                }
            },
        ];
    }

    public function filters(): AnalyticsFilters
    {
        return AnalyticsFilters::fromInput(
            $this->input('from'),
            $this->input('to'),
            $this->input('interval'),
            $this->input('municipality'),
            $this->filled('category') ? (int) $this->input('category') : null,
        );
    }
}
