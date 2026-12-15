<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp\Ffi;

use Lukasss93\MermanPhp\Exception\LibraryException;

/**
 * Host targets for which Merman publishes a prebuilt native C SDK.
 */
enum Platform: string
{
    case LinuxX64 = 'x86_64-unknown-linux-gnu';
    case LinuxArm64 = 'aarch64-unknown-linux-gnu';
    case MacosX64 = 'x86_64-apple-darwin';
    case MacosArm64 = 'aarch64-apple-darwin';
    case WindowsX64 = 'x86_64-pc-windows-msvc';

    /**
     * Detects the platform of the running PHP process.
     */
    public static function current(): self
    {
        $arch = strtolower(php_uname('m'));
        $isX64 = in_array($arch, ['x86_64', 'amd64', 'x64'], true);
        $isArm64 = in_array($arch, ['aarch64', 'arm64', 'armv8', 'arm64e'], true);

        $platform = match (true) {
            PHP_OS_FAMILY === 'Linux' && $isX64 => self::LinuxX64,
            PHP_OS_FAMILY === 'Linux' && $isArm64 => self::LinuxArm64,
            PHP_OS_FAMILY === 'Darwin' && $isX64 => self::MacosX64,
            PHP_OS_FAMILY === 'Darwin' && $isArm64 => self::MacosArm64,
            PHP_OS_FAMILY === 'Windows' && $isX64 => self::WindowsX64,
            default => null,
        };

        if ($platform === null) {
            throw new LibraryException(sprintf(
                'Merman publishes no prebuilt native library for %s/%s. Build crates/merman-ffi from source and set MERMAN_FFI_LIBRARY.',
                PHP_OS_FAMILY,
                $arch,
            ));
        }

        if (($platform === self::LinuxX64 || $platform === self::LinuxArm64) && self::isMusl()) {
            throw new LibraryException(
                'Merman\'s prebuilt Linux library targets glibc; musl-based systems (e.g. Alpine) need a source build of crates/merman-ffi. Set MERMAN_FFI_LIBRARY to its path.',
            );
        }

        return $platform;
    }

    /**
     * File name of the shared library inside the SDK.
     */
    public function libraryFileName(): string
    {
        return match ($this) {
            self::LinuxX64, self::LinuxArm64 => 'libmerman_ffi.so',
            self::MacosX64, self::MacosArm64 => 'libmerman_ffi.dylib',
            self::WindowsX64 => 'merman_ffi.dll',
        };
    }

    /**
     * Extension of the SDK archive published on GitHub releases.
     */
    public function archiveExtension(): string
    {
        return $this === self::WindowsX64 ? 'zip' : 'tar.xz';
    }

    private static function isMusl(): bool
    {
        foreach (glob('/lib/ld-musl-*') ?: [] as $loader) {
            if (is_file($loader)) {
                return true;
            }
        }

        return false;
    }
}
