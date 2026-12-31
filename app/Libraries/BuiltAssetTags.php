<?php

namespace App\Libraries;

use InvalidArgumentException;

final class BuiltAssetTags
{
    private const GROUPS = [
        'header-debug-css', 'header-prod-css', 'header-debug-js', 'header-prod-js',
        'login-debug', 'login-prod', 'config-debug', 'config-prod', 'reports-debug', 'reports-prod',
    ];

    public static function render(string $group): string
    {
        if (!in_array($group, self::GROUPS, true)) {
            throw new InvalidArgumentException('Unknown generated asset group.');
        }

        // Generated local markup is part of the built application, not executable
        // PHP or request data. A source-only checkout has no compiled assets.
        $file = FCPATH . 'resources/asset-tags/' . $group . '.html';
        if (!is_file($file)) {
            return '';
        }

        $markup = file_get_contents($file);

        return $markup === false ? '' : $markup;
    }
}
