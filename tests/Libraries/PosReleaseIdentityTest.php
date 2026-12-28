<?php

declare(strict_types=1);

namespace Tests\Libraries;

use App\Libraries\PosReleaseIdentity;
use PHPUnit\Framework\TestCase;

final class PosReleaseIdentityTest extends TestCase
{
    public function testExactPackageIdentityAndMalformedMetadata(): void
    {
        $sha = str_repeat('AB', 20);
        $this->assertSame(
            ['version' => '3.4.5-epro.1', 'commit' => strtolower($sha)],
            PosReleaseIdentity::decode(json_encode(['version' => '3.4.5-epro.1', 'commit' => $sha]))
        );
        foreach ([
            '',
            '{}',
            json_encode(['version' => '<script>', 'commit' => $sha]),
            json_encode(['version' => '3.4.5', 'commit' => 'dev']),
            json_encode(['version' => '3.4.5', 'commit' => $sha, 'unexpected' => true]),
            json_encode(['version' => ['3.4.5'], 'commit' => $sha]),
            str_repeat(' ', 1025),
        ] as $bad) {
            $this->assertNull(PosReleaseIdentity::decode($bad));
        }
    }

    public function testAbsentSourceCheckoutMetadataRetainsOriginalConfiguration(): void
    {
        $this->assertSame(
            ['version' => '3.4.5-dev', 'commit' => 'dev'],
            PosReleaseIdentity::display(__DIR__, '3.4.5-dev', 'dev')
        );
    }
}
