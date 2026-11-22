<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Weekly opening hours stored as JSON on a restaurant:
 * `{"mon": {"closed": false, "open": "08:00", "close": "20:00"}, …}`.
 *
 * A closing time earlier than the opening time means the restaurant closes after
 * midnight (e.g. 18:00–02:00). A day open around the clock is stored as
 * `{"closed": false, "all_day": true, "open": null, "close": null}`. Times are
 * local Philippine time.
 */
class OpeningHours
{
    public const TIMEZONE = 'Asia/Manila';

    /**
     * Day keys in display order, with their labels.
     *
     * @var array<string, string>
     */
    public const DAYS = [
        'mon' => 'Monday',
        'tue' => 'Tuesday',
        'wed' => 'Wednesday',
        'thu' => 'Thursday',
        'fri' => 'Friday',
        'sat' => 'Saturday',
        'sun' => 'Sunday',
    ];

    private const TIME_PATTERN = '/^([01]\d|2[0-3]):[0-5]\d$/';

    /**
     * Validation rules for an `opening_hours` request field. Every day is optional;
     * a day that is neither closed nor open 24 hours needs both times.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(string $field = 'opening_hours'): array
    {
        $rules = [$field => ['nullable', 'array:'.implode(',', array_keys(self::DAYS))]];

        foreach (array_keys(self::DAYS) as $day) {
            $prefix = "{$field}.{$day}";
            $timeRules = [
                "exclude_if:{$prefix}.closed,true",
                "exclude_if:{$prefix}.all_day,true",
                "required_if:{$prefix}.closed,false",
                'regex:'.self::TIME_PATTERN,
            ];
            $rules[$prefix] = ['nullable', 'array:closed,all_day,open,close'];
            $rules["{$prefix}.closed"] = ['required_with:'.$prefix, 'boolean'];
            $rules["{$prefix}.all_day"] = ['sometimes', 'boolean'];
            $rules["{$prefix}.open"] = $timeRules;
            $rules["{$prefix}.close"] = [...$timeRules, "different:{$prefix}.open"];
        }

        return $rules;
    }

    /**
     * Keep only known days, in order. Closed and 24-hour days drop their times; the
     * `all_day` key is only stored when it is true.
     *
     * @param  array<string, mixed>|null  $hours
     * @return array<string, array{closed: bool, all_day?: true, open: string|null, close: string|null}>|null
     */
    public static function normalize(?array $hours): ?array
    {
        if ($hours === null) {
            return null;
        }

        $normalized = [];

        foreach (array_keys(self::DAYS) as $day) {
            if (! isset($hours[$day]) || ! is_array($hours[$day])) {
                continue;
            }

            $closed = filter_var($hours[$day]['closed'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $allDay = ! $closed && filter_var($hours[$day]['all_day'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $withoutTimes = $closed || $allDay;

            $normalized[$day] = [
                'closed' => $closed,
                ...($allDay ? ['all_day' => true] : []),
                'open' => $withoutTimes ? null : ($hours[$day]['open'] ?? null),
                'close' => $withoutTimes ? null : ($hours[$day]['close'] ?? null),
            ];
        }

        return $normalized === [] ? null : $normalized;
    }

    /**
     * Every day in order for display, with "Not provided" when a day wasn't set.
     *
     * @param  array<string, mixed>|null  $hours
     * @return list<array{day: string, label: string, closed: bool, all_day: bool, open: string|null, close: string|null, text: string}>
     */
    public static function schedule(?array $hours): array
    {
        return collect(self::DAYS)->map(function (string $label, string $day) use ($hours) {
            $entry = $hours[$day] ?? null;

            return [
                'day' => $day,
                'label' => $label,
                'closed' => (bool) ($entry['closed'] ?? false),
                'all_day' => self::isAllDay($entry),
                'open' => $entry['open'] ?? null,
                'close' => $entry['close'] ?? null,
                'text' => match (true) {
                    $entry === null => 'Not provided',
                    (bool) ($entry['closed'] ?? false) => 'Closed',
                    self::isAllDay($entry) => 'Open 24 hours',
                    default => self::formatTime($entry['open']).' – '.self::formatTime($entry['close']),
                },
            ];
        })->values()->all();
    }

    /**
     * Whether the restaurant is open at the given moment, or null when the hours that
     * would decide it were never provided.
     *
     * @param  array<string, mixed>|null  $hours
     */
    public static function isOpenAt(?array $hours, ?CarbonInterface $moment = null): ?bool
    {
        if (empty($hours)) {
            return null;
        }

        $now = Carbon::instance($moment ?? now())->setTimezone(self::TIMEZONE);
        $today = strtolower($now->format('D'));
        $yesterday = strtolower($now->copy()->subDay()->format('D'));
        $time = $now->format('H:i');

        // Still open from a shift that started yesterday and runs past midnight?
        $previous = $hours[$yesterday] ?? null;
        if ($previous && ! ($previous['closed'] ?? false) && ! self::isAllDay($previous) && $previous['close'] < $previous['open'] && $time < $previous['close']) {
            return true;
        }

        $current = $hours[$today] ?? null;
        if ($current === null) {
            return $previous === null ? null : false;
        }

        if ($current['closed'] ?? false) {
            return false;
        }

        if (self::isAllDay($current)) {
            return true;
        }

        if ($current['close'] < $current['open']) {
            return $time >= $current['open'];
        }

        return $time >= $current['open'] && $time < $current['close'];
    }

    /**
     * Whether a stored day is open around the clock.
     *
     * @param  array<string, mixed>|null  $entry
     */
    public static function isAllDay(?array $entry): bool
    {
        return $entry !== null && ! ($entry['closed'] ?? false) && (bool) ($entry['all_day'] ?? false);
    }

    /**
     * "8:00 AM".
     */
    public static function formatTime(?string $time): string
    {
        return $time ? Carbon::createFromFormat('H:i', $time, self::TIMEZONE)->format('g:i A') : '';
    }
}
