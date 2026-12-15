<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp;

use InvalidArgumentException;

/**
 * An IconifyJSON icon collection registered on an engine (used for example by
 * `architecture-beta` diagrams: `service db(logos:postgresql)[Database]`).
 *
 * The pack prefix is taken from the JSON unless a registration name is given.
 */
final readonly class IconPack
{
    public function __construct(public string $json, public ?string $name = null)
    {
        if ($json === '') {
            throw new InvalidArgumentException('Icon pack JSON must not be empty');
        }

        if ($name === '') {
            throw new InvalidArgumentException('Icon pack registration name must not be empty; use null to keep the JSON prefix');
        }
    }

    public static function fromFile(string $path, ?string $name = null): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException(sprintf('Icon pack file "%s" does not exist or is not readable', $path));
        }

        $json = file_get_contents($path);
        if ($json === false) {
            throw new InvalidArgumentException(sprintf('Unable to read icon pack file "%s"', $path));
        }

        return new self($json, $name);
    }

    /**
     * @param array<string, mixed> $pack Decoded IconifyJSON document
     */
    public static function fromArray(array $pack, ?string $name = null): self
    {
        return new self(json_encode($pack, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $name);
    }
}
