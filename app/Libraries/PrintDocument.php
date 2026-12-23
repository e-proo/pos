<?php

namespace App\Libraries;

use NumberFormatter;

/** Presentation-only metadata and formatting for authorized native PDF documents. */
final class PrintDocument
{
    private static function logoData(string $name): string
    {
        // Never read an arbitrary path, SVG, or remote URL from store configuration.
        $root = realpath(FCPATH . 'uploads');
        $file = $name !== '' && basename($name) === $name && $root !== false
            ? realpath($root . DIRECTORY_SEPARATOR . $name) : false;
        if ($file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)
            || filesize($file) > 1048576) {
            $file = FCPATH . 'images/logo.png';
        }
        $size = @getimagesize($file);
        if ($size === false || $size[0] > 2000 || $size[1] > 2000 || !in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF], true)) {
            $file = FCPATH . 'images/logo.png';
            $size = @getimagesize($file);
        }
        $bytes = $size === false ? false : @file_get_contents($file);
        return $bytes === false ? '' : 'data:' . $size['mime'] . ';base64,' . base64_encode($bytes);
    }

    public static function formatter(array $settings): callable
    {
        $formatter = new NumberFormatter($settings['number_locale'], NumberFormatter::DECIMAL);
        $precision = max(2, totals_decimals());
        $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $precision);
        $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $precision);
        $formatter->setAttribute(NumberFormatter::GROUPING_USED, !empty($settings['thousands_separator']) ? 1 : 0);
        return static fn ($value): string => $value === null ? '—' : $formatter->format((float) $value);
    }

    public static function branding(array $settings, string $title, string $currency = ''): array
    {
        return [
            'printFont' => PrintFontPolicy::selected($settings),
            'rtl' => preg_match('/^(ar|fa|he|ur|ckb)(-|$)/i', current_language_code()) === 1,
            'title' => $title,
            'storeName' => $settings['company'] ?? '',
            'address' => $settings['address'] ?? '',
            'phone' => $settings['phone'] ?? '',
            'logo' => self::logoData((string) ($settings['company_logo'] ?? '')),
            'currency' => $currency,
            'page' => self::label('page'),
        ];
    }

    // The existing translated print vocabulary is reused until all document
    // routes have migrated; no copy of the locale catalog is needed.
    public static function label(string $key): string
    {
        $name = 'CustomerStatementPrint.' . $key;
        $text = lang($name);
        return $text === $name ? lang($name, [], 'en') : $text;
    }

    /** The caller supplies rows already authorized, filtered and formatted. */
    public static function document(array $settings, string $title, array $sections, array $options = []): array
    {
        $wide = false;
        foreach ($sections as $section) {
            if (($section['type'] ?? '') === 'table' && count($section['columns'] ?? []) > 7) {
                $wide = true;
            }
        }
        return self::branding($settings, $title, (string) ($options['currency'] ?? '')) + [
            'version' => 1,
            'subtitle' => (string) ($options['subtitle'] ?? ''),
            'scopeLabel' => (string) ($options['scopeLabel'] ?? ''),
            'period' => (string) ($options['period'] ?? ''),
            'paper' => $options['paper'] ?? 'a4',
            'orientation' => $options['orientation'] ?? ($wide ? 'landscape' : 'portrait'),
            'paperHeight' => $options['paperHeight'] ?? null,
            'sections' => array_values($sections),
        ];
    }
}
