<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp;

use DateTimeInterface;
use JsonException;
use JsonSerializable;
use Lukasss93\MermanPhp\Exception\InvalidOptionsException;
use stdClass;

/**
 * Immutable builder for Merman's binding Options JSON (schema 4).
 *
 * Every method returns a new instance. The typed helpers cover the most common fields; any
 * other field of the schema can be set with {@see with()} using a dot path, e.g.
 * `->with('ascii.color_mode', 'truecolor')`. Merman validates the final document and rejects
 * unknown fields, so typos surface as {@see InvalidOptionsException}.
 *
 * Wherever this package accepts options it also accepts a plain array or a raw JSON string.
 *
 * @see https://github.com/Latias94/merman/blob/main/docs/bindings/OPTIONS_JSON.md
 */
final readonly class Options implements JsonSerializable
{
    public const SCHEMA_VERSION = 4;

    /**
     * @param array<string, mixed> $values
     */
    private function __construct(private array $values = [])
    {
    }

    /**
     * @param array<string, mixed> $values Initial options document
     */
    public static function make(array $values = []): self
    {
        return new self($values);
    }

    /**
     * Serializes options for the native layer. Null and empty values select Merman's defaults.
     *
     * @param self|array<string, mixed>|string|JsonSerializable|null $options
     */
    public static function encode(self|array|string|JsonSerializable|null $options): string
    {
        if ($options === null) {
            return '';
        }

        if (is_string($options)) {
            return trim($options);
        }

        if ($options instanceof self) {
            $options = $options->toArray();
        }

        if ($options === []) {
            return '';
        }

        try {
            return json_encode(
                $options,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (JsonException $e) {
            throw new InvalidOptionsException('Unable to encode Merman options as JSON: ' . $e->getMessage(), previous: $e);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Generic access
    // ---------------------------------------------------------------------------------------------

    /**
     * Sets a value at a dot-separated path, e.g. `svg.diagram_id` or `resources.limits.max_svg_bytes`.
     */
    public function with(string $path, mixed $value): self
    {
        $values = $this->values;
        $cursor = &$values;

        foreach (explode('.', $path) as $segment) {
            if (!isset($cursor[$segment]) || !is_array($cursor[$segment])) {
                $cursor[$segment] = [];
            }
            $cursor = &$cursor[$segment];
        }

        $cursor = $value;
        unset($cursor);

        return new self($values);
    }

    /**
     * Removes the value at a dot-separated path.
     */
    public function without(string $path): self
    {
        $values = $this->values;
        $segments = explode('.', $path);
        $last = array_pop($segments);
        $cursor = &$values;

        foreach ($segments as $segment) {
            if (!isset($cursor[$segment]) || !is_array($cursor[$segment])) {
                return $this;
            }
            $cursor = &$cursor[$segment];
        }

        unset($cursor[$last], $cursor);

        return new self($values);
    }

    public function get(string $path, mixed $default = null): mixed
    {
        $cursor = $this->values;

        foreach (explode('.', $path) as $segment) {
            if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
                return $default;
            }
            $cursor = $cursor[$segment];
        }

        return $cursor;
    }

    /**
     * Deep-merges another document: objects merge recursively, lists and scalars are replaced.
     *
     * @param self|array<string, mixed> $options
     */
    public function merge(self|array $options): self
    {
        $overlay = $options instanceof self ? $options->values : $options;

        return new self(self::deepMerge($this->values, $overlay));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->values;
    }

    public function toJson(): string
    {
        return self::encode($this) ?: '{}';
    }

    public function jsonSerialize(): array|stdClass
    {
        return $this->values === [] ? new stdClass() : $this->values;
    }

    // ---------------------------------------------------------------------------------------------
    // Theme and colors
    // ---------------------------------------------------------------------------------------------

    /**
     * Selects a native Merman theme preset (e.g. `studio`) or a Theme v2 document.
     *
     * Pass null to clear an inherited selection. Use {@see mermaidTheme()} for classic Mermaid
     * themes (`default`, `dark`, `forest`, `neutral`, `base`).
     *
     * @param string|array<string, mixed>|null $theme Preset id or Theme v2 document
     */
    public function theme(string|array|null $theme, ?string $appearance = null): self
    {
        if ($theme === null || $appearance === null) {
            return $this->with('theme', $theme);
        }

        return $this->with('theme', is_string($theme)
            ? ['preset' => $theme, 'appearance' => $appearance]
            : ['document' => $theme, 'appearance' => $appearance]);
    }

    /**
     * Solid CSS color for the canvas base (`transparent` is allowed).
     */
    public function background(?string $color): self
    {
        return $this->with('background', $color);
    }

    /**
     * Opaque matte for PNG, JPEG and PDF output.
     */
    public function exportMatte(?string $color): self
    {
        return $this->with('export_matte', $color);
    }

    /**
     * Selects a classic Mermaid theme through the site configuration.
     *
     * @param array<string, string|int|float|bool> $themeVariables
     */
    public function mermaidTheme(string $theme, array $themeVariables = []): self
    {
        $options = $this->with('site_config.theme', $theme);

        return $themeVariables === [] ? $options : $options->themeVariables($themeVariables);
    }

    /**
     * Merges Mermaid `themeVariables` into the site configuration.
     *
     * @param array<string, string|int|float|bool> $variables
     */
    public function themeVariables(array $variables): self
    {
        return $this->merge(['site_config' => ['themeVariables' => $variables]]);
    }

    /**
     * Merges a Mermaid site configuration (the object normally passed to `mermaid.initialize()`).
     *
     * @param array<string, mixed> $config
     */
    public function siteConfig(array $config): self
    {
        return $this->merge(['site_config' => $config]);
    }

    // ---------------------------------------------------------------------------------------------
    // SVG
    // ---------------------------------------------------------------------------------------------

    /**
     * Root `id` of the generated SVG; use distinct ids when embedding several diagrams in a page.
     */
    public function diagramId(string $id): self
    {
        return $this->with('svg.diagram_id', $id);
    }

    /**
     * SVG post-processing pipeline.
     *
     * @param 'parity'|'static'|'readable'|'resvg-safe' $pipeline
     */
    public function svgPipeline(string $pipeline): self
    {
        return $this->with('svg.pipeline', $pipeline);
    }

    /**
     * SVG producer: Mermaid parity, lean compact output, or automatic selection.
     *
     * @param 'parity'|'compact'|'auto' $profile
     */
    public function svgProfile(string $profile): self
    {
        return $this->with('svg.profile', $profile);
    }

    public function viewBoxPadding(float $padding): self
    {
        return $this->with('svg.viewbox_padding', $padding);
    }

    /**
     * Converts SVG text into font-independent outlines (requires an engine with fonts).
     */
    public function textOutlines(bool $enabled = true): self
    {
        return $this->with('svg.outlines', $enabled);
    }

    // ---------------------------------------------------------------------------------------------
    // PNG / JPEG / PDF
    // ---------------------------------------------------------------------------------------------

    /**
     * Device-pixel scale applied to PNG and JPEG output.
     */
    public function scale(float $scale): self
    {
        return $this->with('raster.scale', $scale);
    }

    /**
     * Constrains PNG and JPEG output to a CSS-pixel box, preserving the aspect ratio. The box
     * shrinks larger diagrams but does not enlarge smaller ones; use {@see scale()} for that.
     * At least one dimension is required.
     */
    public function fitTo(?int $width = null, ?int $height = null): self
    {
        return $this->with('raster.fit_to', array_filter(
            ['width' => $width, 'height' => $height],
            static fn (?int $value): bool => $value !== null,
        ));
    }

    /**
     * Raster matte: `transparent`, `white`, `black` or a hex color.
     */
    public function matte(string $color): self
    {
        return $this->with('raster.matte', $color);
    }

    /**
     * JPEG quality from 1 to 100.
     */
    public function jpegQuality(int $quality): self
    {
        return $this->with('jpeg.quality', $quality);
    }

    /**
     * Fixed PDF page size in points.
     */
    public function pdfPageSize(float $widthPt, float $heightPt): self
    {
        return $this->with('pdf.page_policy', ['kind' => 'fixed', 'width_pt' => $widthPt, 'height_pt' => $heightPt]);
    }

    /**
     * Responsive PDF page that fits the diagram into a maximum CSS width.
     */
    public function pdfFitWidth(float $maxWidthPx): self
    {
        return $this->with('pdf.page_policy', ['kind' => 'fit-css-width', 'max_width_px' => $maxWidthPx]);
    }

    /**
     * PDF page background color.
     */
    public function pdfPagePaint(string $color): self
    {
        return $this->with('pdf.page_paint', $color);
    }

    // ---------------------------------------------------------------------------------------------
    // Layout, parsing, time and resources
    // ---------------------------------------------------------------------------------------------

    /**
     * Default layout backend for families that support several.
     *
     * @param 'dagre'|'elk'|'cytoscape'|'cose-bilkent'|'shoal'|'grid'|'layered' $backend
     */
    public function layoutBackend(string $backend): self
    {
        return $this->with('layout.backend', $backend);
    }

    /**
     * Size of the host container that owns the diagram, in CSS pixels.
     */
    public function containerSize(?float $width, ?float $height = null): self
    {
        $options = $this;

        if ($width !== null) {
            $options = $options->with('layout.container_width', $width);
        }

        if ($height !== null) {
            $options = $options->with('layout.container_height', $height);
        }

        return $options;
    }

    /**
     * Enables Mermaid's lenient parse mode for render and ASCII operations.
     */
    public function suppressErrors(bool $suppress = true): self
    {
        return $this->with('parse.suppress_errors', $suppress);
    }

    /**
     * Freezes the local "today" date used by time-dependent diagrams such as Gantt.
     */
    public function fixedToday(DateTimeInterface|string $date): self
    {
        return $this
            ->with('fixed_unix_millis', null)
            ->with('fixed_today', $date instanceof DateTimeInterface ? $date->format('Y-m-d') : $date);
    }

    /**
     * Freezes the clock at an exact instant; a DateTimeInterface also fixes its UTC offset.
     */
    public function fixedTime(DateTimeInterface|int $instant): self
    {
        $options = $this->with('fixed_today', null);

        if (is_int($instant)) {
            return $options->with('fixed_unix_millis', $instant);
        }

        $millis = $instant->getTimestamp() * 1000 + (int) $instant->format('v');

        return $options
            ->with('fixed_unix_millis', $millis)
            ->with('fixed_local_offset_minutes', intdiv($instant->getOffset(), 60));
    }

    /**
     * Resource profile bounding the work of each operation.
     *
     * @param 'interactive'|'constrained'|'trusted-native'|'unbounded-for-trusted-input' $profile
     */
    public function resourceProfile(string $profile): self
    {
        return $this->with('resources.profile', $profile);
    }

    /**
     * Overrides a single resource limit, e.g. `max_source_bytes`.
     */
    public function resourceLimit(string $id, int $value): self
    {
        return $this->with('resources.limits.' . $id, $value);
    }

    /**
     * Merges ASCII/Unicode terminal rendering options (`charset`, `color_mode`, `max_width`, ...).
     *
     * @param array<string, mixed> $options
     */
    public function ascii(array $options): self
    {
        return $this->merge(['ascii' => $options]);
    }

    /**
     * Merges lint options (`profile`, `enable_rules`, `disable_rules`, `rule_severities`).
     *
     * @param array<string, mixed> $options
     */
    public function lint(array $options): self
    {
        return $this->merge(['lint' => $options]);
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $overlay
     *
     * @return array<string, mixed>
     */
    private static function deepMerge(array $base, array $overlay): array
    {
        foreach ($overlay as $key => $value) {
            if (
                is_array($value) && $value !== [] && !array_is_list($value)
                && isset($base[$key]) && is_array($base[$key]) && !array_is_list($base[$key])
            ) {
                $base[$key] = self::deepMerge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }
}
