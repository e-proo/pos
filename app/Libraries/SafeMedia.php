<?php

namespace App\Libraries;

use CodeIgniter\HTTP\Files\UploadedFile;
use RuntimeException;
use Throwable;

/**
 * Local raster media only. User-supplied names are never filesystem paths and
 * uploads are decoded/re-encoded, not copied into the public web directory.
 */
final class SafeMedia
{
    public const EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    private const TYPES = [
        'jpg' => IMAGETYPE_JPEG, 'jpeg' => IMAGETYPE_JPEG,
        'png' => IMAGETYPE_PNG, 'gif' => IMAGETYPE_GIF, 'webp' => IMAGETYPE_WEBP,
    ];
    private const MAX_BYTES = 10 * 1024 * 1024;
    private const MAX_PIXELS = 8_000_000;

    public static function allowedExtensions(string $configured): array
    {
        return array_values(array_intersect(self::EXTENSIONS, array_map(
            static fn(string $extension): string => strtolower(trim($extension)),
            preg_split('/[,|]/', $configured) ?: []
        )));
    }

    /** Safe existing/legacy filename, with extension optional for older item references. */
    public static function validReference(string $name, bool $legacy = false): bool
    {
        if (strlen($name) > 180 || !preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]*\z/D', $name)
            || str_contains($name, '..')
            || preg_match('/\.(?:php[0-9]*|phtml|phar|cgi|pl|asp|aspx|shtml)(?:\.|$)/i', $name)) {
            return false;
        }
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return ($legacy && $extension === '') || isset(self::TYPES[$extension]);
    }

    /** Resolve only a regular raster file inside the designated upload directory. */
    public static function resolve(string $directory, string $name, bool $legacy = false): ?string
    {
        if (!self::validReference($name, $legacy)) {
            return null;
        }
        $root = realpath($directory);
        if ($root === false) {
            return null;
        }
        $candidates = [$name];
        if ($legacy && pathinfo($name, PATHINFO_EXTENSION) === '') {
            $candidates = array_map(static fn(string $ext): string => $name . '.' . $ext, self::EXTENSIONS);
        }
        foreach ($candidates as $candidate) {
            $path = $root . DIRECTORY_SEPARATOR . $candidate;
            $real = realpath($path);
            if ($real === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)
                || is_link($path) || !is_file($real)) {
                continue;
            }
            $extension = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
            if (self::inspect($real, self::TYPES[$extension] ?? -1, self::MAX_BYTES, 4096, 4096) !== null) {
                return $real;
            }
        }
        return null;
    }

    private static function inspect(string $path, int $type, int $maxBytes, int $maxWidth, int $maxHeight): ?array
    {
        $bytes = @filesize($path);
        if ($bytes === false || $bytes < 1 || $bytes > min($maxBytes, self::MAX_BYTES)) {
            return null;
        }
        $size = @getimagesize($path);
        if ($size === false || $size[2] !== $type || $size[0] < 1 || $size[1] < 1
            || $size[0] > min(4096, $maxWidth) || $size[1] > min(4096, $maxHeight)
            || $size[0] * $size[1] > self::MAX_PIXELS) {
            return null;
        }
        return $size;
    }

    /** Return a newly generated filename, never overwrite an existing image. */
    public static function store(UploadedFile $file, string $directory, array $allowed, int $maxBytes, int $maxWidth, int $maxHeight): string
    {
        OnlineBackupMediaLock::assertManagedWriteAllowed();
        $extension = strtolower($file->getClientExtension());
        if (!$file->isValid() || $file->hasMoved() || !isset(self::TYPES[$extension])
            || !in_array($extension, $allowed, true)) {
            throw new RuntimeException('invalid_image');
        }
        $path = $file->getTempName();
        if (self::inspect($path, self::TYPES[$extension], $maxBytes, $maxWidth, $maxHeight) === null) {
            throw new RuntimeException('invalid_image');
        }
        $raw = @file_get_contents($path);
        $image = $raw === false ? false : @imagecreatefromstring($raw);
        if ($image === false) {
            throw new RuntimeException('invalid_image');
        }
        $extension = $extension === 'jpeg' ? 'jpg' : $extension;
        $name = 'pos-' . bin2hex(random_bytes(16)) . '.' . $extension;
        $root = realpath($directory);
        if ($root === false || !is_dir($root) || !is_writable($root)) {
            throw new RuntimeException('image_storage');
        }
        $target = $root . DIRECTORY_SEPARATOR . $name;
        $temp = tempnam($root, '.pos-image-');
        try {
            if ($temp === false) {
                throw new RuntimeException('image_storage');
            }
            if (in_array($extension, ['png', 'webp'], true)) {
                imagealphablending($image, false);
                imagesavealpha($image, true);
            }
            $saved = match ($extension) {
                'jpg' => imagejpeg($image, $temp, 90),
                'png' => imagepng($image, $temp, 6),
                'gif' => imagegif($image, $temp),
                'webp' => function_exists('imagewebp') && imagewebp($image, $temp, 90),
            };
            if (!$saved || self::inspect($temp, self::TYPES[$extension], self::MAX_BYTES, $maxWidth, $maxHeight) === null
                || file_exists($target) || !@rename($temp, $target)) {
                throw new RuntimeException('image_storage');
            }
            // tempnam starts private; public raster files must be readable by
            // the static web-server process, not executable.
            @chmod($target, 0644);
            $temp = null;
            return $name;
        } finally {
            if (is_string($temp) && is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    /**
     * Read the same bounded raster bytes that will be returned to the browser.
     */
    public static function readRaster(string $directory, string $name): ?array
    {
        $path = self::resolve($directory, $name);
        if ($path === null) {
            return null;
        }
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        $size = @getimagesizefromstring($bytes);
        $type = self::TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? -1;
        if ($size === false || $size[2] !== $type || $size[0] < 1 || $size[1] < 1
                            || $size[0] > 4096 || $size[1] > 4096 || $size[0] * $size[1] > self::MAX_PIXELS) {
            return null;
        }

        return ['bytes' => $bytes, 'mime' => image_type_to_mime_type($type)];
    }

    /** Read a confined, verified source and generate the thumbnail in memory. */
    public static function thumbnail(string $path): ?string
    {
        $raw = @file_get_contents($path);
        $source = $raw === false ? false : @imagecreatefromstring($raw);
        if ($source === false) {
            return null;
        }
        $width = max(1, (int) round(imagesx($source) * min(52 / imagesx($source), 32 / imagesy($source), 1)));
        $height = max(1, (int) round(imagesy($source) * min(52 / imagesx($source), 32 / imagesy($source), 1)));
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagecopyresampled($image, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }

    /** Only discard an image generated by this upload flow after a failed save. */
    public static function discardGenerated(string $directory, string $name): void
    {
        try {
            OnlineBackupMediaLock::assertManagedWriteAllowed();
        } catch (Throwable) {
            // An orphaned failed upload is safer than mutation outside the lease.
            return;
        }
        if (!preg_match('/\Apos-[a-f0-9]{32}\.(?:jpg|png|gif|webp)\z/D', $name)) {
            return;
        }
        $path = self::resolve($directory, $name);
        if ($path !== null) {
            @unlink($path);
        }
    }

    public static function logoName(string $name): string
    {
        $path = self::resolve(FCPATH . 'uploads', $name);
        return $path === null ? '' : basename($path);
    }

    public static function logoDataUri(string $name): string
    {
        $path = self::resolve(FCPATH . 'uploads', $name);
        if ($path === null || filesize($path) > 1048576) {
            return '';
        }
        $size = @getimagesize($path);
        $bytes = @file_get_contents($path);
        return $size === false || $bytes === false ? '' : 'data:' . $size['mime'] . ';base64,' . base64_encode($bytes);
    }

    public static function rejectionMessage(): string
    {
        return str_starts_with(current_language_code(), 'ar')
            ? 'الصورة غير صالحة أو تتجاوز الحجم المسموح. استخدم PNG أو JPG أو GIF أو WebP.'
            : 'Invalid or oversized image. Use PNG, JPG, GIF or WebP.';
    }
}
