<?php

declare(strict_types=1);

namespace App\Libraries;

final class TableExportPolicy
{
    public static function showsExtraFormats(): bool
    {
        return env('POS_EXTRA_EXPORT_FORMATS', 'off') === 'on';
    }

    /** @return list<string> */
    public static function formats(string $excel = 'excel'): array
    {
        $primary = ['pdf', $excel];

        return self::showsExtraFormats()
            ? [...$primary, 'csv', 'json', 'xml', 'txt', 'sql']
            : $primary;
    }
}
