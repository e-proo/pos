<?php

namespace App\Libraries;

use InvalidArgumentException;

final class BuiltAssetTags
{
    private const GROUPS = [
        'header-debug-css', 'header-prod-css', 'header-debug-js', 'header-prod-js',
        'login-debug', 'login-prod', 'config-debug', 'config-prod', 'reports-debug', 'reports-prod',
    ];

    /**
     * Give directly served local CSS/JS the same cache-invalidation property as
     * generated bundles. Only code-owned, public static paths are supported.
     */
    public static function versionedUrl(string $asset): string
    {
        if (preg_match('~^(?:css/[a-zA-Z0-9_-]+\.css|js/[a-zA-Z0-9_-]+\.js)$~D', $asset) !== 1) {
            throw new InvalidArgumentException('Invalid local static asset.');
        }

        $path = FCPATH . $asset;
        $hash = is_file($path) ? hash_file('sha256', $path) : false;

        return base_url($asset) . ($hash === false ? '' : '?v=' . substr($hash, 0, 16));
    }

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
