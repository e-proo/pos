<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\BuiltAssetTags;
use CodeIgniter\Test\CIUnitTestCase;
use InvalidArgumentException;

class BuiltAssetTagsTest extends CIUnitTestCase
{
    public function testVersionedUrl_UsesContentHashForLocalStaticAssets(): void
    {
        $asset = 'css/pos-app-header.css';
        $hash = substr(hash_file('sha256', FCPATH . $asset), 0, 16);
        $this->assertSame(base_url($asset) . '?v=' . $hash, BuiltAssetTags::versionedUrl($asset));
        $this->assertSame(base_url($asset) . '?v=' . $hash, BuiltAssetTags::versionedUrl($asset));
    }

    public function testVersionedUrl_RejectsUnsafePath(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BuiltAssetTags::versionedUrl('css/../index.php');
    }
}
