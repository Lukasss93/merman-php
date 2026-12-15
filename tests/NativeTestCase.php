<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp\Tests;

use Lukasss93\MermanPhp\Exception\MermanException;
use Lukasss93\MermanPhp\Ffi\NativeLibrary;
use PHPUnit\Framework\TestCase;

/**
 * Base class for tests that need the native library. They are skipped when it is not installed
 * (run `composer merman-install` or set MERMAN_FFI_LIBRARY).
 */
abstract class NativeTestCase extends TestCase
{
    protected const FLOWCHART = "flowchart LR\n  A[Hello] --> B[World]";

    protected static function library(): NativeLibrary
    {
        try {
            return NativeLibrary::load();
        } catch (MermanException $e) {
            self::markTestSkipped('Merman native library unavailable: ' . $e->getMessage());
        }
    }
}
