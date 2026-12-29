<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\SafeMedia;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class SafeMediaTest extends CIUnitTestCase
{
    public function testReadRasterAcceptsOnlyConfinedVerifiedImageBytes(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pos-media-' . bin2hex(random_bytes(16));
        mkdir($root);

        try {
            // Valid fixture generated locally, not a customer upload.
            $source = imagecreatetruecolor(8, 8);
            imagepng($source, $root . '/valid.png');
            $expected = file_get_contents($root . '/valid.png');
            $this->assertSame(
                ['bytes' => $expected, 'mime' => 'image/png'],
                SafeMedia::readRaster($root, 'valid.png'),
            );

            copy($root . '/valid.png', $root . '/mismatch.jpg');
            copy($root . '/valid.png', $root . '/active.php.png');
            file_put_contents($root . '/fake.png', 'not an image');
            file_put_contents($root . '/active.svg', '<svg/>');

            foreach (['../valid.png', 'mismatch.jpg', 'active.php.png', 'fake.png', 'active.svg', 'missing.png'] as $name) {
                $this->assertNull(SafeMedia::readRaster($root, $name), $name);
            }
            // A link may resolve to a perfectly valid raster, but not be a
            // permitted file within our own directory.
            if (@symlink($root . '/valid.png', $root . '/linked.png')) {
                $this->assertNull(SafeMedia::readRaster($root, 'linked.png'));
            }
        } finally {
            foreach (glob($root . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($root);
        }
    }
}
