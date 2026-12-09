<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Reads a from/to date filter from the query string. Unparseable dates fall
 * back to the defaults instead of throwing, reversed ranges are swapped, and
 * the span is capped so a hand-edited URL can't make a report loop for years.
 *
 * from and to are the store's calendar dates; bounds() turns them into the
 * UTC moments those local days start and end, for timestamp queries.
 */
class DateRange
{
    public function __construct(
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
    ) {}

    public static function fromRequest(Request $request, CarbonImmutable $defaultFrom, int $maxDays = 366): self
    {
        $from = self::parse($request->string('from')->toString()) ?? $defaultFrom;
        $to = self::parse($request->string('to')->toString()) ?? Local::today();

        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        if ($from->diffInDays($to) > $maxDays) {
            $from = $to->subDays($maxDays);
        }

        return new self($from->startOfDay(), $to->endOfDay());
    }

    public function fromString(): string
    {
        return $this->from->toDateString();
    }

    public function toString(): string
    {
        return $this->to->toDateString();
    }

    public function bounds(): array
    {
        return Local::between($this->from, $this->to);
    }

    private static function parse(string $value): ?CarbonImmutable
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (\Throwable) {
            return null;
        }
    }
}
