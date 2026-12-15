<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp\Exception;

/**
 * The source contains no recognizable Mermaid diagram or has a syntax error.
 *
 * {@see getDiagnostic()} carries the diagnostic code, the diagram type and the byte span when available.
 */
class ParseException extends MermanException
{
    /**
     * Stable diagnostic id, for example `merman.parse.diagram_parse`.
     */
    public function getDiagnosticCode(): ?string
    {
        $code = $this->getDiagnostic()['code'] ?? null;

        return is_string($code) ? $code : null;
    }

    /**
     * Byte span of the error in the source: `['start' => int, 'end' => int, 'kind' => string]`.
     *
     * @return array<string, mixed>|null
     */
    public function getSpan(): ?array
    {
        $span = $this->getDiagnostic()['span'] ?? null;

        return is_array($span) ? $span : null;
    }
}
