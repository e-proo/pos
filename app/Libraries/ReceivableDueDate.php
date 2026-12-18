<?php

namespace App\Libraries;

use InvalidArgumentException;

final class ReceivableDueDate
{
    public static function parse(mixed $input, ?string $earliest = null): ?string
    {
        if ($input === null || $input === '') {
            return null;
        }

        if (!is_string($input)
            || !preg_match('/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})\z/', $input, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || ($earliest !== null && $input < $earliest)) {
            throw new InvalidArgumentException('Invalid receivable due date.');
        }

        return $input;
    }
}
