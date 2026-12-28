<?php

declare(strict_types=1);

namespace Tests\Config;

use Config\Exceptions;
use CodeIgniter\Test\CIUnitTestCase;
use Exception;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Throwable;

final class ExceptionsTest extends CIUnitTestCase
{
    /**
     * Supply deterministic synthetic exception frames independently of
     * PHPUnit's own exception/backtrace settings. The production browser
     * check separately exercises genuine engine-generated 404 exceptions.
     */
    private function fixture(array $frames, ?Throwable $previous = null): RuntimeException
    {
        $exception = new RuntimeException('synthetic error', 0, $previous);
        $trace = new ReflectionProperty(Exception::class, 'trace');
        $trace->setValue($exception, $frames);
        $this->assertSame($frames, $exception->getTrace());

        return $exception;
    }

    public function testProductionArgumentFreeTraceUsesOnlyAnEphemeralConfig(): void
    {
        $configuration = new Exceptions();
        $originalKeys = $configuration->sensitiveDataInTrace;
        $this->assertNotEmpty($originalKeys);
        $select = new ReflectionMethod(Exceptions::class, 'configurationForTrace');
        $initial = ini_get('zend.exception_ignore_args');

        $error = $this->fixture([
            ['function' => 'syntheticFirstFrame'],
            ['function' => 'syntheticSecondFrame'],
        ]);
        $guarded = $select->invoke($configuration, $error, 'production', true);
        $this->assertNotSame($configuration, $guarded);
        $this->assertSame([], $guarded->sensitiveDataInTrace);
        $this->assertSame($originalKeys, $configuration->sensitiveDataInTrace);
        $this->assertSame($configuration->errorViewPath, $guarded->errorViewPath);
        $this->assertSame($initial, ini_get('zend.exception_ignore_args'));

        // The privacy setting and environment both have to permit the no-args
        // case. Neither development nor ignore_args=Off bypasses masking.
        $this->assertSame($configuration, $select->invoke($configuration, $error, 'development', true));
        $this->assertSame($configuration, $select->invoke($configuration, $error, 'production', false));
    }

    public function testPresentArgumentsOrPreviousTraceNeverBypassMasking(): void
    {
        $configuration = new Exceptions();
        $originalKeys = $configuration->sensitiveDataInTrace;
        $select = new ReflectionMethod(Exceptions::class, 'configurationForTrace');
        $initial = ini_get('zend.exception_ignore_args');
        $withArgs = $this->fixture([
            ['function' => 'syntheticFrame', 'args' => ['synthetic-fixture-argument']],
        ]);
        $mixed = $this->fixture([
            ['function' => 'syntheticWithoutArgs'],
            ['function' => 'syntheticWithArgs', 'args' => []],
        ]);
        $chain = $this->fixture([['function' => 'syntheticWrapper']], $withArgs);

        $this->assertSame($configuration, $select->invoke($configuration, $withArgs, 'production', true));
        $this->assertSame($configuration, $select->invoke($configuration, $mixed, 'production', true));
        $this->assertSame($configuration, $select->invoke($configuration, $chain, 'production', true));
        $this->assertSame($originalKeys, $configuration->sensitiveDataInTrace);
        $this->assertSame($initial, ini_get('zend.exception_ignore_args'));
    }
}
