<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp;

use JsonException;
use Lukasss93\MermanPhp\Exception\MermanException;
use RuntimeException;
use Stringable;

/**
 * Successful output of a Merman operation.
 *
 * `$data` holds the raw output bytes (SVG markup, PNG/JPEG/PDF binary, ASCII text or JSON) and
 * `$metadata` the decoded operation metadata (runtime policy, theme outcome, output plan, viewport...).
 */
final readonly class Result implements Stringable
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        public Operation $operation,
        public string $mediaType,
        public string $data,
        public array $metadata = [],
    ) {
    }

    /**
     * Decodes a JSON output (semantic model, layout, analysis, validation, theme, ...).
     *
     * @return array<mixed>
     */
    public function json(): array
    {
        try {
            $decoded = json_decode($this->data, true, 4096, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $e) {
            throw new MermanException(
                sprintf('The %s output is not valid JSON: %s', $this->operation->id(), $e->getMessage()),
                previous: $e,
            );
        }

        if (!is_array($decoded)) {
            throw new MermanException(sprintf('The %s output is not a JSON object or array', $this->operation->id()));
        }

        return $decoded;
    }

    /**
     * Output encoded as a `data:` URI, handy for `<img src="...">`.
     */
    public function toDataUri(): string
    {
        $mediaType = str_replace(' ', '', $this->mediaType);

        return 'data:' . $mediaType . ';base64,' . base64_encode($this->data);
    }

    /**
     * Writes the output bytes to a file.
     */
    public function save(string $path): void
    {
        if (@file_put_contents($path, $this->data) !== strlen($this->data)) {
            throw new RuntimeException(sprintf('Unable to write the %s output to "%s"', $this->operation->id(), $path));
        }
    }

    public function size(): int
    {
        return strlen($this->data);
    }

    public function __toString(): string
    {
        return $this->data;
    }
}
