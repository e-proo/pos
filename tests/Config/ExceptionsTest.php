<?php

declare(strict_types=1);

namespace Tests\Config;

use Config\Exceptions;
use CodeIgniter\Test\CIUnitTestCase;
use ReflectionMethod;
use RuntimeException;
use Throwable;

final class ExceptionsTest extends CIUnitTestCase
{
    private function fixture(string $argument, ?Throwable $previous = null): RuntimeException
    {
        return new RuntimeException('synthetic error', 0, $previous);
    }

    public function testProductionArgumentFreeTraceUsesOnlyAnEphemeralConfig(): void
    {
        $configuration = new Exceptions();
        $originalKeys = $configuration->sensitiveDataInTrace;
        $this->assertNotEmpty($originalKeys);
        $select = new ReflectionMethod(Exceptions::class, 'configurationForTrace');

        $initial = ini_get('zend.exception_ignore_args');
        $this->assertNotFalse($initial);
        try {
            ini_set('zend.exception_ignore_args', '1');
            $error = $this->fixture('synthetic-fixture-argument');
            foreach ($error->getTrace() as $frame) {
                $this->assertArrayNotHasKey('args', $frame);
            }
            $guarded = $select->invoke($configuration, $error, 'production', true);
            $this->assertNotSame($configuration, $guarded);
            $this->assertSame([], $guarded->sensitiveDataInTrace);
            $this->assertSame($originalKeys, $configuration->sensitiveDataInTrace);
            $this->assertSame($configuration->errorViewPath, $guarded->errorViewPath);
            $this->assertSame('1', ini_get('zend.exception_ignore_args'));

            // The privacy setting and the environment both have to permit the
            // no-args case. Neither development nor ignore_args=Off bypasses masking.
            $this->assertSame($configuration, $select->invoke($configuration, $error, 'development', true));
            $this->assertSame($configuration, $select->invoke($configuration, $error, 'production', false));
        } finally {
            ini_set('zend.exception_ignore_args', $initial);
        }
    }

    public function testPresentArgumentsOrPreviousTraceNeverBypassMasking(): void
    {
        $configuration = new Exceptions();
        $originalKeys = $configuration->sensitiveDataInTrace;
        $select = new ReflectionMethod(Exceptions::class, 'configurationForTrace');
        $initial = ini_get('zend.exception_ignore_args');
        $this->assertNotFalse($initial);
        try {
            ini_set('zend.exception_ignore_args', '0');
            $withArgs = $this->fixture('synthetic-fixture-argument');
            $this->assertTrue(array_key_exists('args', $withArgs->getTrace()[0]));

            // The PHP setting may have changed after an exception was created.
            ini_set('zend.exception_ignore_args', '1');
            $this->assertSame($configuration, $select->invoke($configuration, $withArgs, 'production', true));
            $chain = $this->fixture('another-synthetic-fixture-argument', $withArgs);
            $this->assertSame($configuration, $select->invoke($configuration, $chain, 'production', true));
            $this->assertSame($originalKeys, $configuration->sensitiveDataInTrace);
            $this->assertSame('1', ini_get('zend.exception_ignore_args'));
        } finally {
            ini_set('zend.exception_ignore_args', $initial);
        }
    }
}
