<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp;

use JsonException;
use JsonSerializable;
use Lukasss93\MermanPhp\Exception\InvalidOptionsException;
use Lukasss93\MermanPhp\Exception\MermanException;
use Lukasss93\MermanPhp\Ffi\NativeLibrary;

/**
 * Renders and analyzes Mermaid diagrams with the native Merman library.
 *
 * ```php
 * $merman = new Merman();
 * $svg = $merman->renderSvg("flowchart LR\n  A --> B");
 * $merman->renderToFile("flowchart LR\n  A --> B", 'diagram.png', Options::make()->scale(2));
 * ```
 *
 * Every method accepts per-call options (an {@see Options} builder, an array or a JSON string)
 * that are deep-merged over the baseline options given to the constructor.
 */
final class Merman
{
    private readonly NativeLibrary $library;

    private readonly Engine $engine;

    private ?Engine $exportEngine = null;

    private readonly string $optionsJson;

    /** @var array<string, mixed>|null */
    private ?array $catalog = null;

    /** @var list<Font> */
    private readonly array $fonts;

    /**
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options Baseline options for every operation
     * @param list<Font|string> $fonts Fonts (or font file paths) used to measure and paint text
     * @param bool|null $bundledFonts `true` measures and paints every operation with Merman's bundled
     *        Latin fonts; `null` (default) uses them only for PNG/JPEG/PDF when no `$fonts` are given,
     *        keeping deterministic measurement for SVG; `false` never uses them
     * @param list<IconPack> $iconPacks IconifyJSON packs for diagrams that reference icons
     * @param int|null $timeout Default timeout of each operation, in milliseconds
     * @param NativeLibrary|string|null $library Loaded library, path to the shared library, or null to locate it
     * @param bool $systemFonts Measures and paints text with the installed fonts that an SVG viewer on this
     *        machine would use for the labels (see {@see SystemFonts}); `$fonts` are then appended as fallbacks
     */
    public function __construct(
        Options|array|string|JsonSerializable|null $options = null,
        array $fonts = [],
        private readonly ?bool $bundledFonts = null,
        array $iconPacks = [],
        private ?int $timeout = null,
        NativeLibrary|string|null $library = null,
        bool $systemFonts = false,
    ) {
        $this->library = $library instanceof NativeLibrary ? $library : NativeLibrary::load($library);
        $this->optionsJson = Options::encode($options);

        $fonts = array_map(static fn (Font|string $font): Font => Font::from($font), array_values($fonts));
        if ($systemFonts) {
            $fonts = [...$this->detectSystemFonts(), ...$fonts];
        }
        $this->fonts = $fonts;

        $this->engine = Engine::create(
            $this->library,
            $this->optionsJson,
            $fonts,
            $bundledFonts === true,
            $iconPacks,
        );
    }

    // ---------------------------------------------------------------------------------------------
    // Generic execution
    // ---------------------------------------------------------------------------------------------

    /**
     * Runs any operation and returns the complete result, including its metadata.
     *
     * PNG, JPEG and PDF operations run on an engine with fonts (see the `$bundledFonts` option).
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     * @param int|null $timeout Timeout in milliseconds, overriding the default one
     */
    public function execute(
        Operation $operation,
        string $source,
        Options|array|string|JsonSerializable|null $options = null,
        ?string $uri = null,
        ?int $timeout = null,
    ): Result {
        $engine = $operation->requiresFonts() ? $this->exportEngine() : $this->engine;

        return $engine->execute($operation, $source, $options, $uri, $timeout ?? $this->timeout);
    }

    // ---------------------------------------------------------------------------------------------
    // Rendering
    // ---------------------------------------------------------------------------------------------

    /**
     * Renders SVG markup.
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     */
    public function renderSvg(string $source, Options|array|string|JsonSerializable|null $options = null): string
    {
        return $this->execute(Operation::Svg, $source, $options)->data;
    }

    /**
     * Renders PNG bytes.
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     */
    public function renderPng(string $source, Options|array|string|JsonSerializable|null $options = null): string
    {
        return $this->execute(Operation::Png, $source, $options)->data;
    }

    /**
     * Renders JPEG bytes.
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     */
    public function renderJpeg(string $source, Options|array|string|JsonSerializable|null $options = null): string
    {
        return $this->execute(Operation::Jpeg, $source, $options)->data;
    }

    /**
     * Renders a PDF document.
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     */
    public function renderPdf(string $source, Options|array|string|JsonSerializable|null $options = null): string
    {
        return $this->execute(Operation::Pdf, $source, $options)->data;
    }

    /**
     * Renders the diagram as Unicode (or ASCII) terminal text.
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     */
    public function renderAscii(string $source, Options|array|string|JsonSerializable|null $options = null): string
    {
        return $this->execute(Operation::Ascii, $source, $options)->data;
    }

    /**
     * Renders to a file, choosing the format from its extension unless `$format` is given.
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     */
    public function renderToFile(
        string $source,
        string $path,
        Options|array|string|JsonSerializable|null $options = null,
        ?Operation $format = null,
    ): Result {
        $result = $this->execute($format ?? Operation::fromExtension(pathinfo($path, PATHINFO_EXTENSION)), $source, $options);
        $result->save($path);

        return $result;
    }

    // ---------------------------------------------------------------------------------------------
    // Models, layout and geometry
    // ---------------------------------------------------------------------------------------------

    /**
     * Parses the diagram into its typed semantic model.
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     *
     * @return array<mixed>
     */
    public function parse(string $source, Options|array|string|JsonSerializable|null $options = null): array
    {
        return $this->execute(Operation::SemanticJson, $source, $options)->json();
    }

    /**
     * Computes the headless layout (node positions, edge routes, bounds).
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     *
     * @return array<mixed>
     */
    public function layout(string $source, Options|array|string|JsonSerializable|null $options = null): array
    {
        return $this->execute(Operation::LayoutJson, $source, $options)->json();
    }

    /**
     * Describes the SVG the renderer would produce (family, layout backend, adaptations, ...).
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     *
     * @return array<mixed>
     */
    public function svgPlan(string $source, Options|array|string|JsonSerializable|null $options = null): array
    {
        return $this->execute(Operation::SvgPlanJson, $source, $options)->json();
    }

    /**
     * Returns the rendered edge geometry (clipped points and label positions).
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     *
     * @return array<mixed>
     */
    public function edgeGeometry(string $source, Options|array|string|JsonSerializable|null $options = null): array
    {
        return $this->execute(Operation::EdgeGeometryJson, $source, $options)->json();
    }

    /**
     * Returns the DrawList v1 scene, a renderer-neutral list of paint commands.
     *
     * DrawList uses Merman's native compact renderer, which admits only part of the Mermaid
     * configuration space. A flowchart, for example, needs the Dagre layout, the classic look,
     * SVG labels and linear curves: `Options::make()->layoutBackend('dagre')->siteConfig(['look' =>
     * 'classic', 'htmlLabels' => false, 'flowchart' => ['curve' => 'linear']])`.
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     *
     * @return array<mixed>
     */
    public function drawList(string $source, Options|array|string|JsonSerializable|null $options = null): array
    {
        return $this->execute(Operation::DrawListJson, $source, $options)->json();
    }

    // ---------------------------------------------------------------------------------------------
    // Validation and analysis
    // ---------------------------------------------------------------------------------------------

    /**
     * Validates the diagram syntax: `['valid' => bool, 'error' => ?string, 'message' => ?string, 'code' => int, 'code_name' => string]`.
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     *
     * @return array<mixed>
     */
    public function validate(string $source, Options|array|string|JsonSerializable|null $options = null): array
    {
        return $this->execute(Operation::ValidationJson, $source, $options)->json();
    }

    /**
     * Whether the diagram parses without errors.
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     */
    public function isValid(string $source, Options|array|string|JsonSerializable|null $options = null): bool
    {
        return ($this->validate($source, $options)['valid'] ?? false) === true;
    }

    /**
     * Lints a diagram: summary plus diagnostics with severities, spans and fixes.
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     *
     * @return array<mixed>
     */
    public function analyze(string $source, Options|array|string|JsonSerializable|null $options = null): array
    {
        return $this->execute(Operation::AnalysisJson, $source, $options)->json();
    }

    /**
     * Returns the editor facts of a diagram (symbols, references, folding ranges, ...).
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     *
     * @return array<mixed>
     */
    public function analysisFacts(string $source, Options|array|string|JsonSerializable|null $options = null): array
    {
        return $this->execute(Operation::AnalysisFactsJson, $source, $options)->json();
    }

    /**
     * Lints every Mermaid block of a Markdown/MDX document (or a `.mmd` file) identified by `$uri`.
     * Diagnostics are mapped to document coordinates.
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     *
     * @return array<mixed>
     */
    public function analyzeDocument(string $source, string $uri, Options|array|string|JsonSerializable|null $options = null): array
    {
        return $this->execute(Operation::DocumentAnalysisJson, $source, $options, $uri)->json();
    }

    /**
     * Returns the editor facts of every Mermaid block in a document.
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options
     *
     * @return array<mixed>
     */
    public function documentFacts(string $source, string $uri, Options|array|string|JsonSerializable|null $options = null): array
    {
        return $this->execute(Operation::DocumentAnalysisFactsJson, $source, $options, $uri)->json();
    }

    // ---------------------------------------------------------------------------------------------
    // Themes
    // ---------------------------------------------------------------------------------------------

    /**
     * Exports a native theme preset (e.g. `studio`) as an editable Theme v2 document.
     *
     * @return array<mixed>
     */
    public function exportThemePreset(string $preset): array
    {
        return $this->execute(Operation::ExportThemePreset, $preset)->json();
    }

    /**
     * Compiles a Theme v2 document: `['ok' => true, 'resolved' => ..., 'notices' => [...]]` or
     * `['ok' => false, 'line' => ..., 'column' => ..., 'path' => ..., 'message' => ...]`.
     *
     * @param array<string, mixed>|string $document Theme document, or its JSON text to keep line/column positions
     *
     * @return array<mixed>
     */
    public function resolveTheme(
        array|string $document,
        ?string $appearance = null,
        bool $autoFixContrast = false,
        bool $expand = false,
    ): array {
        $request = ['document' => $document];

        if ($appearance !== null) {
            $request['appearance'] = $appearance;
        }

        if ($autoFixContrast) {
            $request['auto_fix_contrast'] = true;
        }

        if ($expand) {
            $request['expand'] = true;
        }

        try {
            $source = json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $e) {
            throw new InvalidOptionsException('Unable to encode the theme document: ' . $e->getMessage(), previous: $e);
        }

        return $this->execute(Operation::ResolveTheme, $source)->json();
    }

    /**
     * Theme catalog: native presets, appearances, swatches and per-family capabilities.
     *
     * @return array<mixed>
     */
    public function themeCatalog(): array
    {
        return (array) $this->library->metadata('theme-catalog');
    }

    // ---------------------------------------------------------------------------------------------
    // Introspection
    // ---------------------------------------------------------------------------------------------

    /**
     * Version of the loaded Merman library, e.g. `0.12.4`.
     */
    public function version(): string
    {
        return $this->library->packageVersion();
    }

    /**
     * Runtime catalog of the loaded artifact (capabilities, operations, options schemas, limits).
     *
     * @return array<string, mixed>
     */
    public function runtimeCatalog(): array
    {
        return $this->catalog ??= $this->library->runtimeCatalog();
    }

    /**
     * Whether the loaded artifact can execute the operation.
     */
    public function supports(Operation $operation): bool
    {
        $operations = $this->runtimeCatalog()['capabilities']['operation_ids'] ?? [];

        return is_array($operations) && in_array($operation->id(), $operations, true);
    }

    /**
     * Diagram types recognized by the loaded artifact.
     *
     * @return list<string>
     */
    public function supportedDiagrams(): array
    {
        $diagrams = $this->library->metadata('supported-diagrams');

        return is_array($diagrams) ? array_values(array_filter($diagrams, 'is_string')) : [];
    }

    /**
     * Named metadata document (`supported-diagrams`, `theme-catalog`, `lint-rule-catalog`,
     * `diagram-family-capabilities`, `ascii-capabilities`, `supported-themes`).
     */
    public function metadata(string $id): mixed
    {
        return $this->library->metadata($id);
    }

    // ---------------------------------------------------------------------------------------------
    // Configuration and lifecycle
    // ---------------------------------------------------------------------------------------------

    /**
     * Sets the default timeout of each operation, in milliseconds (null disables it).
     */
    public function setTimeout(?int $timeout): self
    {
        $this->timeout = $timeout;

        return $this;
    }

    public function timeout(): ?int
    {
        return $this->timeout;
    }

    /**
     * Fonts the engine measures and paints with (empty for deterministic measurement).
     *
     * @return list<Font>
     */
    public function fonts(): array
    {
        return $this->fonts;
    }

    public function engine(): Engine
    {
        return $this->engine;
    }

    public function library(): NativeLibrary
    {
        return $this->library;
    }

    /**
     * Releases the native engines. The instance cannot be used afterwards.
     */
    public function close(): void
    {
        $this->engine->close();
        $this->exportEngine?->close();
    }

    /**
     * Resolves the label font stack of the configured theme to installed fonts.
     *
     * A probe diagram is rendered with deterministic measurement to read the `font-family` stack
     * that the SVG output declares for labels, which depends on the selected theme.
     *
     * @return list<Font>
     */
    private function detectSystemFonts(): array
    {
        $probe = Engine::create($this->library, $this->optionsJson);

        try {
            $svg = $probe->execute(Operation::Svg, "flowchart LR\n  A[A]")->data;
        } finally {
            $probe->close();
        }

        $stack = SystemFonts::stackFromSvg($svg) ?? SystemFonts::DEFAULT_STACK;
        $fonts = SystemFonts::resolve($stack);

        if ($fonts === []) {
            throw new MermanException(sprintf(
                'No installed font matches the label font stack %s. Install one of these fonts or pass them with the "fonts" argument.',
                is_string($stack) ? $stack : implode(', ', $stack),
            ));
        }

        return $fonts;
    }

    /**
     * Engine used for PNG, JPEG and PDF, which need fonts to paint text.
     */
    private function exportEngine(): Engine
    {
        if ($this->engine->hasFonts() || $this->bundledFonts === false || !$this->library->supportsFontEngine()) {
            return $this->engine;
        }

        return $this->exportEngine ??= Engine::create($this->library, $this->optionsJson, bundledFonts: true);
    }
}
