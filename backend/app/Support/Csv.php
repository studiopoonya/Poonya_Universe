<?php

namespace App\Support;

/**
 * Text typed by customers (names, notes) goes into Excel exports. A value starting with
 * = + - @ would run as a formula when the file is opened ("CSV injection"), so it's
 * prefixed with an apostrophe, which Excel shows as plain text.
 */
class Csv
{
    public static function text(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') return $value;

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $value : $value;
    }
}
