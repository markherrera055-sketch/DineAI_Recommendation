<?php

namespace App\Services\Analytics;

use App\Enums\Municipality;
use App\Models\FoodCategory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The slice of data the analytics dashboard shows: a date range (whole days in DineAI's
 * local time), how to group it over time, and optional municipality and food category.
 *
 * Timestamps are stored in UTC, but a "day" means a day in Oriental Mindoro, so range
 * bounds are converted to UTC instants and day grouping shifts by the local offset.
 */
final readonly class AnalyticsFilters
{
    public const TIMEZONE = 'Asia/Manila';

    public const INTERVALS = ['day', 'week', 'month', 'year'];

    /** Longest range the dashboard accepts. */
    public const MAX_RANGE_DAYS = 1830;

    /** Longest range that can still be shown one point per day. */
    public const MAX_DAILY_DAYS = 366;

    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public string $interval,
        public ?Municipality $municipality = null,
        public ?FoodCategory $category = null,
    ) {}

    /**
     * Build from validated `Y-m-d` dates. Defaults to the last 30 days, grouped by day.
     */
    public static function fromInput(?string $from, ?string $to, ?string $interval, ?string $municipality, ?int $categoryId): self
    {
        $end = $to ? CarbonImmutable::createFromFormat('!Y-m-d', $to, self::TIMEZONE) : CarbonImmutable::now(self::TIMEZONE);
        $start = $from ? CarbonImmutable::createFromFormat('!Y-m-d', $from, self::TIMEZONE) : $end->subDays(29);

        return new self(
            from: $start->startOfDay(),
            to: $end->endOfDay(),
            interval: $interval ?? 'day',
            municipality: $municipality ? Municipality::from($municipality) : null,
            category: $categoryId ? FoodCategory::find($categoryId) : null,
        );
    }

    /** First instant of the range, in UTC (as stored). */
    public function start(): CarbonImmutable
    {
        return $this->from->utc();
    }

    /** Last instant of the range, in UTC (as stored). */
    public function end(): CarbonImmutable
    {
        return $this->to->utc();
    }

    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to->addSecond()->startOfDay());
    }

    /**
     * The period of equal length right before this one, for "vs previous period" changes.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable} UTC start (inclusive) and end (exclusive)
     */
    public function previousPeriod(): array
    {
        return [$this->from->subDays($this->days())->utc(), $this->start()];
    }

    public function hasRestaurantFilter(): bool
    {
        return $this->municipality !== null || $this->category !== null;
    }

    /**
     * Every time bucket in the range, in order, clipped to the range's first and last day.
     *
     * @return list<array{key: string, start: string, end: string}>
     */
    public function buckets(): array
    {
        $buckets = [];
        $cursor = $this->bucketStart($this->from);
        $lastDay = $this->to->startOfDay();

        while ($cursor <= $lastDay) {
            $next = match ($this->interval) {
                'day' => $cursor->addDay(),
                'week' => $cursor->addWeek(),
                'month' => $cursor->addMonth(),
                'year' => $cursor->addYear(),
            };

            $buckets[] = [
                'key' => $cursor->toDateString(),
                'start' => max($cursor, $this->from->startOfDay())->toDateString(),
                'end' => min($next->subDay(), $lastDay)->toDateString(),
            ];
            $cursor = $next;
        }

        return $buckets;
    }

    /**
     * The bucket a local `Y-m-d` date falls into (the bucket's `key`).
     */
    public function bucketKey(string $date): string
    {
        return $this->bucketStart(CarbonImmutable::createFromFormat('!Y-m-d', $date, self::TIMEZONE))->toDateString();
    }

    /**
     * SQL that turns a stored UTC timestamp column into a local `Y-m-d` date.
     * The Philippines has no daylight saving time, so a fixed offset is exact.
     */
    public static function localDateSql(string $column): string
    {
        $minutes = CarbonImmutable::now(self::TIMEZONE)->utcOffset();

        return match (DB::connection()->getDriverName()) {
            'sqlite' => sprintf("date(%s, '%+d minutes')", $column, $minutes),
            'pgsql' => sprintf("(%s + interval '%d minutes')::date", $column, $minutes),
            default => sprintf('DATE(DATE_ADD(%s, INTERVAL %d MINUTE))', $column, $minutes),
        };
    }

    /**
     * The filters as applied, echoed back so the dashboard can label what it shows.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'from' => $this->from->toDateString(),
            'to' => $this->to->toDateString(),
            'interval' => $this->interval,
            'days' => $this->days(),
            'municipality' => $this->municipality?->value,
            'municipality_label' => $this->municipality?->label(),
            'category' => $this->category?->id,
            'category_label' => $this->category?->name,
            'timezone' => self::TIMEZONE,
        ];
    }

    private function bucketStart(CarbonImmutable $date): CarbonImmutable
    {
        return match ($this->interval) {
            'day' => $date->startOfDay(),
            'week' => $date->startOfWeek(CarbonImmutable::MONDAY),
            'month' => $date->startOfMonth(),
            'year' => $date->startOfYear(),
        };
    }
}
