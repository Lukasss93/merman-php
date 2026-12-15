<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp;

use InvalidArgumentException;

/**
 * OpenType/TrueType font bytes handed to a Merman engine.
 *
 * Fonts are copied by the engine at construction time and are used both to measure labels and
 * to paint PNG, JPEG and PDF output. They are not embedded in SVG output.
 */
final readonly class Font
{
    private function __construct(public string $bytes, public ?string $path = null)
    {
        if ($bytes === '') {
            throw new InvalidArgumentException('Font data must not be empty');
        }
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException(sprintf('Font file "%s" does not exist or is not readable', $path));
        }

        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new InvalidArgumentException(sprintf('Unable to read font file "%s"', $path));
        }

        return new self($bytes, $path);
    }

    public static function fromBytes(string $bytes): self
    {
        return new self($bytes);
    }

    /**
     * Normalizes a font given either as a {@see Font} or as a file path.
     */
    public static function from(self|string $font): self
    {
        return $font instanceof self ? $font : self::fromFile($font);
    }
}
