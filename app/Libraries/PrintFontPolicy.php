<?php

namespace App\Libraries;

/** Store-wide Arabic/Latin printing preference. Missing or invalid legacy settings are safe. */
final class PrintFontPolicy
{
    public const KEY = 'pos_print_font';
    public const DEFAULT = 'tajawal';
    public const OPTIONS = [
        'tajawal' => 'Tajawal',
        'ibm-plex' => 'IBM Plex Sans Arabic',
        'noto-sans' => 'Noto Sans Arabic',
        'cairo' => 'Cairo',
    ];

    public static function valid(mixed $value): bool
    {
        return is_string($value) && array_key_exists($value, self::OPTIONS);
    }

    public static function selected(array $settings): string
    {
        $value = $settings[self::KEY] ?? null;
        return self::valid($value) ? $value : self::DEFAULT;
    }

    public static function label(string $key): string
    {
        $name = 'PrintFonts.' . $key;
        $translated = lang($name);
        return $translated === $name ? lang($name, [], 'en') : $translated;
    }
}
