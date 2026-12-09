<?php

namespace App\Support;

use App\Models\StoreSetting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The store's own clock, calendar and money format (B41).
 *
 * Timestamps are stored in UTC. "Today", day boundaries and everything shown
 * to people follow the store's timezone, date format and currency.
 *
 * Two kinds of value come out of here:
 * - calendar dates (today(), businessToday()): midnight UTC of the local
 *   date, so they compare correctly with `date` columns and DateRange;
 * - instants (dayStart(), dayEnd()): real moments in UTC, for querying
 *   timestamp columns such as sold_at.
 */
class Local
{
    public const DATE_FORMATS = ['d M Y', 'M d, Y', 'Y-m-d', 'd/m/Y'];

    public const DEFAULTS = [
        'timezone' => 'Asia/Dhaka',
        'date_format' => 'd M Y',
        'currency_symbol' => '৳',
        'currency_code' => 'BDT',
    ];

    /** @var array<int, array{timezone: string, date_format: string, currency_symbol: string, currency_code: string}> */
    private static array $cache = [];

    /** The current store's settings, with safe fallbacks for anything blank or invalid. */
    public static function settings(): array
    {
        $storeId = CurrentStore::id();

        if (! $storeId) {
            return self::DEFAULTS;
        }

        return self::$cache[$storeId] ??= self::clean(StoreSetting::query()->first());
    }

    /** Settings change rarely; their save() clears the copy kept for this request. */
    public static function forget(): void
    {
        self::$cache = [];
    }

    public static function timezone(): string
    {
        return self::settings()['timezone'];
    }

    /** The store's current calendar date. */
    public static function today(): CarbonImmutable
    {
        return self::dateIn(self::timezone());
    }

    /**
     * Today's date where Dokan does business. Billing uses this for every
     * store, so renewals don't depend on each store's own setting.
     */
    public static function businessToday(): CarbonImmutable
    {
        return self::dateIn(config('app.business_timezone', self::DEFAULTS['timezone']));
    }

    /** The moment a local calendar day starts, in UTC. */
    public static function dayStart(CarbonInterface|string $date): CarbonImmutable
    {
        return CarbonImmutable::parse(self::dateString($date), self::timezone())->startOfDay()->utc();
    }

    /** The last moment of a local calendar day, in UTC. */
    public static function dayEnd(CarbonInterface|string $date): CarbonImmutable
    {
        return CarbonImmutable::parse(self::dateString($date), self::timezone())->endOfDay()->utc();
    }

    /** UTC bounds covering whole local days, for whereBetween on timestamps. */
    public static function between(CarbonInterface|string $from, CarbonInterface|string $to): array
    {
        return [self::dayStart($from), self::dayEnd($to)];
    }

    /** A stored instant in the store's timezone. */
    public static function at(?CarbonInterface $instant): ?CarbonImmutable
    {
        return $instant ? CarbonImmutable::instance($instant)->setTimezone(self::timezone()) : null;
    }

    /** The local calendar date (Y-m-d) an instant falls on. */
    public static function dateOf(CarbonInterface $instant): string
    {
        return self::at($instant)->toDateString();
    }

    /**
     * A date in the store's format. Timestamps are moved into the store's
     * timezone first; pass $isDate for `date` columns, which have no time.
     */
    public static function date(?CarbonInterface $value, bool $isDate = false): ?string
    {
        if (! $value) {
            return null;
        }

        return ($isDate ? $value : self::at($value))->format(self::settings()['date_format']);
    }

    public static function dateTime(?CarbonInterface $value): ?string
    {
        return $value ? self::at($value)->format(self::settings()['date_format'].', g:i A') : null;
    }

    public static function time(?CarbonInterface $value): ?string
    {
        return $value ? self::at($value)->format('g:i A') : null;
    }

    public static function symbol(): string
    {
        return self::settings()['currency_symbol'];
    }

    public static function money(float|int|string|null $amount, int $decimals = 2): string
    {
        $value = (float) $amount;
        $sign = $value < 0 ? '-' : '';

        return $sign.self::symbol().' '.number_format(abs($value), $decimals);
    }

    /** What the browser needs to show money and dates the same way. */
    public static function forFrontend(): array
    {
        return self::settings();
    }

    private static function dateIn(string $timezone): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($timezone)->toDateString(), config('app.timezone'));
    }

    private static function dateString(CarbonInterface|string $date): string
    {
        return $date instanceof CarbonInterface ? $date->toDateString() : $date;
    }

    private static function clean(?StoreSetting $settings): array
    {
        $timezone = $settings?->timezone;
        $format = $settings?->date_format;

        return [
            'timezone' => $timezone && in_array($timezone, timezone_identifiers_list(), true) ? $timezone : self::DEFAULTS['timezone'],
            'date_format' => in_array($format, self::DATE_FORMATS, true) ? $format : self::DEFAULTS['date_format'],
            'currency_symbol' => trim((string) $settings?->currency_symbol) ?: self::DEFAULTS['currency_symbol'],
            'currency_code' => trim((string) $settings?->currency_code) ?: self::DEFAULTS['currency_code'],
        ];
    }
}
