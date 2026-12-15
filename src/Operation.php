<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp;

use ValueError;

/**
 * Operations exposed by the Merman native ABI 4 (`MERMAN_NATIVE_OPERATION_*`).
 *
 * Availability depends on the loaded artifact: an operation whose capability was not compiled in
 * fails with {@see Exception\UnsupportedOperationException}.
 */
enum Operation: int
{
    case Svg = 1;
    case Png = 2;
    case Jpeg = 3;
    case Pdf = 4;
    case Ascii = 5;
    case SemanticJson = 6;
    case LayoutJson = 7;
    case AnalysisJson = 8;
    case AnalysisFactsJson = 9;
    case ValidationJson = 10;
    case DocumentAnalysisJson = 11;
    case DocumentAnalysisFactsJson = 12;
    case SvgPlanJson = 13;
    case EdgeGeometryJson = 14;
    case ResolveTheme = 18;
    case ExportThemePreset = 19;
    case DrawListJson = 20;

    /**
     * Stable operation identifier used by the runtime catalog (for example `svg` or `semantic-json`).
     */
    public function id(): string
    {
        return match ($this) {
            self::Svg => 'svg',
            self::Png => 'png',
            self::Jpeg => 'jpeg',
            self::Pdf => 'pdf',
            self::Ascii => 'ascii',
            self::SemanticJson => 'semantic-json',
            self::LayoutJson => 'layout-json',
            self::AnalysisJson => 'analysis-json',
            self::AnalysisFactsJson => 'analysis-facts-json',
            self::ValidationJson => 'validation-json',
            self::DocumentAnalysisJson => 'document-analysis-json',
            self::DocumentAnalysisFactsJson => 'document-analysis-facts-json',
            self::SvgPlanJson => 'svg-plan-json',
            self::EdgeGeometryJson => 'edge-geometry-json',
            self::ResolveTheme => 'resolve-theme',
            self::ExportThemePreset => 'export-theme-preset',
            self::DrawListJson => 'draw-list-json',
        };
    }

    public static function fromId(string $id): self
    {
        foreach (self::cases() as $case) {
            if ($case->id() === $id) {
                return $case;
            }
        }

        throw new ValueError(sprintf('"%s" is not a valid Merman operation id', $id));
    }

    /**
     * Picks the output operation matching a file extension (`svg`, `png`, `jpg`/`jpeg`, `pdf`, `txt`).
     */
    public static function fromExtension(string $extension): self
    {
        return match (strtolower(ltrim($extension, '.'))) {
            'svg' => self::Svg,
            'png' => self::Png,
            'jpg', 'jpeg' => self::Jpeg,
            'pdf' => self::Pdf,
            'txt', 'ascii' => self::Ascii,
            default => throw new ValueError(sprintf('No Merman output format matches the extension "%s"', $extension)),
        };
    }

    public function mediaType(): string
    {
        return match ($this) {
            self::Svg => 'image/svg+xml',
            self::Png => 'image/png',
            self::Jpeg => 'image/jpeg',
            self::Pdf => 'application/pdf',
            self::Ascii => 'text/plain; charset=utf-8',
            default => 'application/json',
        };
    }

    /**
     * Whether the operation needs a document URI (Markdown/MDX analysis).
     */
    public function requiresUri(): bool
    {
        return $this === self::DocumentAnalysisJson || $this === self::DocumentAnalysisFactsJson;
    }

    /**
     * Whether the operation paints glyphs and therefore needs an engine with font sources.
     */
    public function requiresFonts(): bool
    {
        return $this === self::Png || $this === self::Jpeg || $this === self::Pdf;
    }

    public function isJson(): bool
    {
        return $this->mediaType() === 'application/json';
    }
}
