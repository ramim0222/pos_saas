<?php

namespace App\Support;

/**
 * Neutralises spreadsheet formula injection in exported CSV cells: a value a
 * user typed that starts with =, +, -, @, tab or carriage return is prefixed
 * with an apostrophe so Excel and Sheets treat it as text.
 */
class CsvSafe
{
    public static function row(array $cells): array
    {
        return array_map([self::class, 'cell'], $cells);
    }

    public static function cell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '' || is_numeric($value)) {
            return $value;
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
