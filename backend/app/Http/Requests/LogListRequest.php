<?php

namespace App\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query parameters shared by the administrator's log lists (activity and authentication):
 * free-text `search`, a `from`/`to` date range (Philippine calendar days), `direction`
 * (newest or oldest first) and `per_page`. Subclasses add their own filters.
 *
 * Access is decided by the route middleware (`role:admin` and the `view-audit-logs` gate).
 */
abstract class LogListRequest extends FormRequest
{
    public const TIMEZONE = 'Asia/Manila';

    public const DEFAULT_PER_PAGE = 20;

    public const MAX_PER_PAGE = 100;

    /** Rows an export may contain, so one request can't exhaust the server. */
    public const MAX_EXPORT_ROWS = 50000;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:'.self::MAX_PER_PAGE],
            'page' => ['nullable', 'integer', 'min:1'],
            ...$this->filterRules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'to.after_or_equal' => 'The end date must be on or after the start date.',
        ];
    }

    /**
     * The subclass's own filters.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    abstract protected function filterRules(): array;

    /**
     * Applies the subclass's own filters to the query.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     */
    abstract protected function applyFilters(Builder $query): void;

    /**
     * Applies every filter and the sort order to a log query.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function filter(Builder $query): Builder
    {
        $direction = $this->validated('direction') ?? 'desc';

        if ($from = $this->validated('from')) {
            $query->where('created_at', '>=', CarbonImmutable::createFromFormat('!Y-m-d', $from, self::TIMEZONE)->utc());
        }

        if ($to = $this->validated('to')) {
            $query->where('created_at', '<', CarbonImmutable::createFromFormat('!Y-m-d', $to, self::TIMEZONE)->addDay()->utc());
        }

        $this->applyFilters($query);

        return $query->orderBy('created_at', $direction)->orderBy('id', $direction);
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? self::DEFAULT_PER_PAGE);
    }

    /**
     * A LIKE pattern for the search term, with its wildcards escaped, or null when empty.
     */
    protected function searchPattern(): ?string
    {
        $term = trim((string) $this->validated('search'));

        return $term === '' ? null : '%'.addcslashes($term, '%_\\').'%';
    }
}
