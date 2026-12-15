# merman-php

Render [Mermaid](https://mermaid.js.org/) diagrams from PHP to **SVG, PNG, JPEG, PDF and
Unicode/ASCII text**, and parse, lint and validate them. No Node.js, no headless browser: the
package calls [Merman](https://github.com/Latias94/merman), a Rust implementation of Mermaid,
through PHP's [FFI](https://www.php.net/manual/en/book.ffi.php) extension and its native C ABI.

```php
use Lukasss93\MermanPhp\Merman;

$merman = new Merman();

$svg = $merman->renderSvg(<<<'MMD'
    flowchart LR
      Source --> Merman --> SVG
    MMD);
```

## Requirements

- PHP 8.2 or newer with the `ffi` extension
- One of the platforms with a prebuilt Merman SDK: Linux x86-64/ARM64 (glibc), macOS
  x86-64/ARM64, Windows x86-64. Other platforms can use a source build of `crates/merman-ffi`.
- `tar` with xz support (or `ext-zip` on Windows) for the installer

This version targets Merman **0.12.4** (native ABI 4, Mermaid 12.4.1 syntax).

## Installation

```bash
composer require lukasss93/merman-php
vendor/bin/merman-install
```

`merman-install` downloads the native SDK for the current platform from the
[Merman releases](https://github.com/Latias94/merman/releases), verifies its SHA-256 checksum
and installs the shared library, with its license notices, into the package's `lib/<target>/`
directory. Because Composer recreates the package directory on updates, run it from your
project's Composer scripts:

```json
{
    "scripts": {
        "post-install-cmd": ["merman-install --quiet"],
        "post-update-cmd": ["merman-install --quiet"]
    }
}
```

Installer options:

| Option | Description |
| --- | --- |
| `--release=0.12.4` | Merman SDK release |
| `--flavor=full` | `full` (math + ELK layout), `math` (no ELK) or `standard` (neither) |
| `--target=TRIPLE` | Install the library of another platform (e.g. for a Docker image) |
| `--dir=PATH` | Install into `PATH/<target>/` instead of the package directory |
| `--force` | Reinstall even if the release is already installed |

The library is looked up in this order: the path passed to the constructor, the
`MERMAN_FFI_LIBRARY` environment variable, the copy installed by `merman-install`, and finally
the system loader paths (`libmerman_ffi.so`, `libmerman_ffi.dylib` or `merman_ffi.dll`).

## Usage

### Rendering

```php
use Lukasss93\MermanPhp\Merman;
use Lukasss93\MermanPhp\Options;

$merman = new Merman();
$source = "flowchart LR\n  A[Hello] --> B[World]";

$svg   = $merman->renderSvg($source);
$png   = $merman->renderPng($source, Options::make()->scale(2));
$jpeg  = $merman->renderJpeg($source, Options::make()->jpegQuality(85));
$pdf   = $merman->renderPdf($source);
$text  = $merman->renderAscii($source);

// The format is inferred from the extension: svg, png, jpg/jpeg, pdf, txt
$merman->renderToFile($source, __DIR__ . '/diagram.png');
```

```text
┌───────┐     ┌───────┐
│ Hello ├────►│ World │
└───────┘     └───────┘
```

`execute()` returns a `Result` with the output and its metadata (theme outcome, raster plan,
viewport, runtime policy...):

```php
use Lukasss93\MermanPhp\Operation;

$result = $merman->execute(Operation::Png, $source, Options::make()->scale(2));

$result->data;                      // raw bytes
$result->mediaType;                 // "image/png"
$result->metadata['output_plan'];   // ['width_px' => 720, 'height_px' => 122, 'effective_scale' => 2, ...]
$result->toDataUri();               // "data:image/png;base64,..."
$result->save('diagram.png');
```

### Options

Options can be given to the constructor (a baseline for every operation) and to each call
(deep-merged over the baseline). They can be an `Options` builder, an array, or a JSON string
following Merman's [Options JSON schema 4](https://github.com/Latias94/merman/blob/main/docs/bindings/OPTIONS_JSON.md).

```php
$merman = new Merman(
    Options::make()
        ->theme('studio', 'dark')       // native Merman theme preset + appearance
        ->background('transparent')
);

$svg = $merman->renderSvg($source, Options::make()->diagramId('diagram-1'));

// Classic Mermaid themes and themeVariables go through the site configuration
$svg = $merman->renderSvg($source, Options::make()->mermaidTheme('base', ['primaryColor' => '#ffcc00']));

// Any field of the schema is reachable with a dot path, or as a plain array
$svg = $merman->renderSvg($source, Options::make()->with('svg.pipeline', 'resvg-safe'));
$txt = $merman->renderAscii($source, ['ascii' => ['charset' => 'ascii', 'max_width' => 80]]);
```

Unknown or invalid fields are rejected by Merman with an `InvalidOptionsException`. Note that an
empty PHP array encodes as a JSON list: use `new stdClass()` when the schema expects an empty
object.

| Builder method | Options JSON field |
| --- | --- |
| `theme($presetOrDocument, $appearance)` | `theme` |
| `background($color)`, `exportMatte($color)` | `background`, `export_matte` |
| `mermaidTheme($theme, $vars)`, `themeVariables($vars)`, `siteConfig($config)` | `site_config` |
| `diagramId()`, `svgPipeline()`, `svgProfile()`, `viewBoxPadding()`, `textOutlines()` | `svg.*` |
| `scale()`, `fitTo()` (shrink into a pixel box), `matte()` | `raster.*` |
| `jpegQuality()` | `jpeg.quality` |
| `pdfPageSize()`, `pdfFitWidth()`, `pdfPagePaint()` | `pdf.*` |
| `layoutBackend()`, `containerSize()` | `layout.*` |
| `suppressErrors()` | `parse.suppress_errors` |
| `fixedToday()`, `fixedTime()` | `fixed_today`, `fixed_unix_millis`, `fixed_local_offset_minutes` |
| `resourceProfile()`, `resourceLimit()` | `resources.*` |
| `ascii([...])`, `lint([...])` | `ascii.*`, `lint.*` |

### Fonts (PNG, JPEG, PDF)

SVG output uses Merman's deterministic text measurement and lets the viewer render the text.
PNG, JPEG and PDF need real fonts to paint glyphs:

- by default (`bundledFonts: null`) raster/PDF operations use Merman's bundled Latin fonts
  (Cousine), while SVG keeps deterministic measurement;
- pass your own fonts for other scripts (CJK, emoji...) or a specific typeface; they are then
  used to measure and paint every operation;
- `bundledFonts: true` uses the bundled fonts for every operation, `false` never.

```php
use Lukasss93\MermanPhp\Font;

$merman = new Merman(fonts: [
    '/usr/share/fonts/truetype/noto/NotoSans-Regular.ttf',
    Font::fromBytes($cjkFontBytes),
], bundledFonts: true); // bundled fonts as fallback

$merman->renderToFile("flowchart LR\n  A[日本語] --> B", 'cjk.png');
```

A label the selected fonts cannot shape fails with a `RenderException` instead of silently
switching font. SVG never embeds the fonts.

### Text measurement and SVG viewers

Mermaid sizes every node from the measured width of its label. Without fonts, Merman uses
**deterministic metrics** that approximate Mermaid's default fonts; the SVG keeps real text, and
the viewer then draws it with whatever font it resolves from the SVG font stack
(`"trebuchet ms", verdana, arial, sans-serif`). When that font is wider than the estimate, a
label can wrap onto one more line than the layout reserved and overflow its box. Browser-based
renderers such as the Merman playground avoid this by measuring with the browser's own fonts.

Let the library pick the installed fonts a viewer on this machine would use:

```php
$merman = new Merman(systemFonts: true);
$merman->fonts(); // e.g. LiberationSans-Regular.ttf, LiberationSans-Bold.ttf, NotoSans-Regular.ttf
```

It renders a probe diagram to read the label `font-family` stack of the configured theme
(`"Recursive Variable", arial, sans-serif` for the default one, `"Inter", "Segoe UI", "Arial", ...`
for `studio`) and resolves it like a viewer: through fontconfig (`fc-match`) when available,
so `arial` becomes Liberation Sans on most Linux systems, otherwise by searching the standard
font directories of macOS and Windows. It uses the first installed family (regular and bold)
plus the generic `sans-serif` font as fallback. Fonts passed with `fonts:` are appended as
further fallbacks, for example for scripts the primary font does not cover:

```php
use Lukasss93\MermanPhp\SystemFonts;

$merman = new Merman(fonts: [SystemFonts::forLanguage('ja')], systemFonts: true);
```

The detection reflects the machine running PHP: if the SVG is viewed elsewhere, its fonts may
differ. `SystemFonts::resolve()`, `find()` and `forLanguage()` can also be used directly.

You can also choose the fonts yourself, e.g. Liberation Sans, which is what `arial` resolves to
on most Linux systems:

```php
$merman = new Merman(fonts: [
    '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
    '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
]);
```

To make the SVG independent of the viewer's fonts, convert the text to outlines (paths) with an
engine that has fonts, like the one above. The output is larger and its text is no longer
selectable:

```php
$svg = $merman->renderSvg($source, Options::make()->textOutlines());
```

PNG, JPEG and PDF don't have this problem: they are measured and painted with the same fonts.

### Icon packs

Diagrams such as `architecture-beta` can reference [Iconify](https://iconify.design/) icons.
Register IconifyJSON packs on the engine:

```php
use Lukasss93\MermanPhp\IconPack;

$merman = new Merman(iconPacks: [
    IconPack::fromFile(__DIR__ . '/icons/logos.json'),          // prefix from the JSON
    IconPack::fromFile(__DIR__ . '/icons/mdi.json', 'material'), // custom prefix
]);

$svg = $merman->renderSvg(<<<'MMD'
    architecture-beta
      service db(logos:postgresql)[Database]
    MMD);
```

The native ABI does not allow combining caller fonts and icon packs on the same engine; PNG,
JPEG and PDF output of a Merman instance with icon packs uses a separate bundled-fonts engine
without the packs.

### Validation, analysis and models

```php
$merman->isValid($source);                  // bool
$merman->validate($source);                 // ['valid' => false, 'message' => '...', 'code_name' => 'MERMAN_PARSE_ERROR', ...]
$merman->analyze($source);                  // lint summary + diagnostics (severity, span, fixes)
$merman->analyzeDocument($markdown, 'file:///docs/readme.md'); // every ```mermaid block of a Markdown/MDX file
$merman->parse($source);                    // typed semantic model (nodes, edges, ...)
$merman->layout($source);                   // headless layout (positions, routes, bounds)
$merman->svgPlan($source);
$merman->edgeGeometry($source);
$merman->drawList($source, $options);       // DrawList v1 paint commands (compact-admitted configurations only)
```

### Themes

Two kinds of themes are available.

**Classic Mermaid themes** — `default`, `base`, `dark`, `forest`, `neutral`, `neo`, `neo-dark`,
`redux`, `redux-dark`, `redux-color`, `redux-dark-color` — are selected through the Mermaid
configuration:

```php
$svg = $merman->renderSvg($source, Options::make()->mermaidTheme('redux-dark'));

// For every diagram
$merman = new Merman(Options::make()->mermaidTheme('redux'));

// Custom colors: start from `base` and set themeVariables
$svg = $merman->renderSvg($source, Options::make()->mermaidTheme('base', [
    'primaryColor' => '#ffcc00',
    'lineColor' => '#333333',
]));

$merman->metadata('supported-themes'); // ["default", "base", "dark", ..., "redux-dark-color"]
```

As on mermaid.live, the theme can also be chosen inside the diagram with frontmatter:

```text
---
config:
  theme: redux-dark
---
flowchart LR
  A --> B
```

**Native Merman themes** — `studio`, `prism`, `paper`, `swiss`, `gruvbox`, `tokyo`, `blueprint`,
`cyberpunk`, `aurora`, `sketch`, ... — come with light and/or dark appearances and can be
exported, edited and recompiled as Theme v2 documents:

```php
$svg = $merman->renderSvg($source, Options::make()->theme('tokyo', 'dark'));

$merman->themeCatalog();                          // presets, appearances, swatches
$document = $merman->exportThemePreset('studio'); // editable Theme v2 document
$document['appearances']['dark']['seed']['accent'] = '#ff5500';
$merman->resolveTheme($document, 'dark');         // ['ok' => true, 'resolved' => ..., 'notices' => ...]
$merman->renderSvg($source, Options::make()->theme($document, 'dark'));
```

When both are set, the native theme wins by default. Themes also change the label fonts (the
`redux` themes use a monospace font): with `systemFonts: true`, pass the theme to the
constructor so that the detected fonts match it.

### Introspection

```php
$merman->version();             // "0.12.4"
$merman->supportedDiagrams();   // ["architecture", "block", "c4", "class", ...]
$merman->supports(Operation::Pdf);
$merman->runtimeCatalog();      // capabilities, operations, resource profiles and limits
$merman->metadata('lint-rule-catalog');
```

### Errors and timeouts

Every error extends `Lukasss93\MermanPhp\Exception\MermanException`:

| Exception | Cause |
| --- | --- |
| `ParseException` | no diagram detected or syntax error (`getDiagnosticCode()`, `getSpan()`) |
| `InvalidOptionsException` | malformed or unsupported options, invalid UTF-8 |
| `RenderException` | layout/render/export failure, fonts that cannot shape a label |
| `UnsupportedOperationException` | operation not compiled into the loaded SDK (`getCapabilityId()`) |
| `ResourceLimitException` | a resource budget was exceeded |
| `CancelledException` | the timeout elapsed (`getReason()`, `getPhase()`) |
| `LibraryException` | FFI unavailable, library not found, ABI mismatch, closed engine |

`getPayload()` returns the complete failure document reported by Merman.

```php
use Lukasss93\MermanPhp\Exception\CancelledException;
use Lukasss93\MermanPhp\Exception\ParseException;

$merman = new Merman(timeout: 2000); // milliseconds, for every operation

try {
    $svg = $merman->renderSvg($userInput, Options::make()->resourceProfile('constrained'));
} catch (ParseException $e) {
    echo $e->getMessage(); // Diagram parse error (flowchart-v2): unexpected end of input; ...
} catch (CancelledException) {
    // too slow
}

$merman->execute(Operation::Svg, $source, timeout: 500); // per-call timeout
```

For untrusted input, select the `constrained` resource profile and keep a timeout.

## Web servers and `ffi.enable=preload`

PHP's default `ffi.enable=preload` allows FFI in the CLI only and, for web SAPIs (FPM, Apache),
only for definitions loaded during `opcache.preload`. Either set `ffi.enable=true`, or register
the definitions from your preload script:

```php
// preload.php — referenced by opcache.preload=/path/to/preload.php
require __DIR__ . '/vendor/autoload.php';

Lukasss93\MermanPhp\Ffi\NativeLibrary::preload(); // optionally pass the library path
```

`new Merman()` then picks up the preloaded `MERMAN` scope automatically.

## Lower-level API

`Merman` is a convenience facade over two classes you can use directly:

- `Ffi\NativeLibrary` loads the shared library, negotiates ABI 4 through
  `merman_get_native_api()` and wraps the function table (`engineNew`, `engineNewWithFonts`,
  `engineNewWithServices`, `execute`, `runtimeCatalog`, `metadata`...).
- `Engine` owns one native engine token and closes it when destroyed.

```php
use Lukasss93\MermanPhp\Engine;
use Lukasss93\MermanPhp\Ffi\NativeLibrary;

$library = NativeLibrary::load('/opt/merman/libmerman_ffi.so');
$engine = Engine::create($library, ['theme' => 'studio'], bundledFonts: true);
$result = $engine->execute(Operation::Pdf, $source);
$engine->close();
```

The C declarations used by FFI are in `resources/merman_ffi.h` and mirror the `merman.h` header
of the targeted SDK release.

## Testing

```bash
composer install
composer merman-install
composer test
```

Tests that need the native library are skipped when it is not installed.

## License

This package is released under the MIT license. Merman is dual-licensed MIT/Apache-2.0; the
prebuilt SDK bundles third-party components with their own licenses (including EPL-2.0 ELK in
the `full` flavor, MPL-2.0 dependencies and OFL-1.1 fonts). `merman-install` copies
`THIRD_PARTY_NOTICES.md` and `THIRD_PARTY_LICENSES/` next to the library: ship them with your
application. Choose `--flavor=standard` or `--flavor=math` if you need to avoid the EPL-2.0
ELK closure.

Merman is independent of, and not affiliated with, the Mermaid project.
