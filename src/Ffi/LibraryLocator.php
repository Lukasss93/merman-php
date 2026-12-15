<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp\Ffi;

use Lukasss93\MermanPhp\Exception\LibraryException;

/**
 * Resolves the path of the Merman shared library.
 *
 * Lookup order:
 *  1. the path passed explicitly;
 *  2. the `MERMAN_FFI_LIBRARY` environment variable;
 *  3. the copy installed by `vendor/bin/merman-install` in this package's `lib/<target>/` directory;
 *  4. the bare library file name, resolved by the system dynamic loader (e.g. `/usr/local/lib`).
 */
final class LibraryLocator
{
    public const ENV_VARIABLE = 'MERMAN_FFI_LIBRARY';

    public static function locate(?string $library = null): string
    {
        if ($library !== null && $library !== '') {
            return self::existing($library, 'The Merman library path');
        }

        $fromEnv = self::environment();
        if ($fromEnv !== null) {
            return self::existing($fromEnv, sprintf('The %s environment variable', self::ENV_VARIABLE));
        }

        $platform = Platform::current();
        $installed = self::installedPath($platform);

        return is_file($installed) ? $installed : $platform->libraryFileName();
    }

    /**
     * Directory used by the installer when no custom destination is given.
     */
    public static function defaultInstallDirectory(): string
    {
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'lib';
    }

    public static function installedPath(Platform $platform, ?string $directory = null): string
    {
        return ($directory ?? self::defaultInstallDirectory())
            . DIRECTORY_SEPARATOR . $platform->value
            . DIRECTORY_SEPARATOR . $platform->libraryFileName();
    }

    private static function environment(): ?string
    {
        $value = getenv(self::ENV_VARIABLE);
        if (!is_string($value) || $value === '') {
            $value = $_SERVER[self::ENV_VARIABLE] ?? $_ENV[self::ENV_VARIABLE] ?? null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function existing(string $path, string $origin): string
    {
        if (!is_file($path)) {
            throw new LibraryException(sprintf('%s points to "%s", which does not exist.', $origin, $path));
        }

        return realpath($path) ?: $path;
    }
}
