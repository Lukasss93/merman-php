<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp\Tests;

use DateTimeImmutable;
use Lukasss93\MermanPhp\Exception\InvalidOptionsException;
use Lukasss93\MermanPhp\Options;
use PHPUnit\Framework\TestCase;

final class OptionsTest extends TestCase
{
    public function testEmptyOptionsEncodeToDefaults(): void
    {
        self::assertSame('', Options::encode(null));
        self::assertSame('', Options::encode([]));
        self::assertSame('', Options::encode('  '));
        self::assertSame('', Options::encode(Options::make()));
        self::assertSame('{}', Options::make()->toJson());
    }

    public function testStringsArePassedThrough(): void
    {
        self::assertSame('{"theme":"studio"}', Options::encode(' {"theme":"studio"} '));
    }

    public function testBuilderIsImmutable(): void
    {
        $base = Options::make();
        $themed = $base->theme('studio');

        self::assertSame([], $base->toArray());
        self::assertSame(['theme' => 'studio'], $themed->toArray());
    }

    public function testTypedHelpers(): void
    {
        $options = Options::make()
            ->theme('studio', 'dark')
            ->background('transparent')
            ->diagramId('diagram-1')
            ->svgPipeline('resvg-safe')
            ->scale(2)
            ->fitTo(width: 1200)
            ->jpegQuality(80)
            ->pdfFitWidth(800)
            ->resourceProfile('constrained')
            ->resourceLimit('max_source_bytes', 1024)
            ->mermaidTheme('dark', ['primaryColor' => '#ff0000'])
            ->suppressErrors();

        self::assertSame([
            'theme' => ['preset' => 'studio', 'appearance' => 'dark'],
            'background' => 'transparent',
            'svg' => ['diagram_id' => 'diagram-1', 'pipeline' => 'resvg-safe'],
            'raster' => ['scale' => 2.0, 'fit_to' => ['width' => 1200]],
            'jpeg' => ['quality' => 80],
            'pdf' => ['page_policy' => ['kind' => 'fit-css-width', 'max_width_px' => 800.0]],
            'resources' => ['profile' => 'constrained', 'limits' => ['max_source_bytes' => 1024]],
            'site_config' => ['theme' => 'dark', 'themeVariables' => ['primaryColor' => '#ff0000']],
            'parse' => ['suppress_errors' => true],
        ], $options->toArray());

        self::assertSame(
            '{"theme":{"preset":"studio","appearance":"dark"},"background":"transparent","svg":{"diagram_id":"diagram-1","pipeline":"resvg-safe"},"raster":{"scale":2.0,"fit_to":{"width":1200}},"jpeg":{"quality":80},"pdf":{"page_policy":{"kind":"fit-css-width","max_width_px":800.0}},"resources":{"profile":"constrained","limits":{"max_source_bytes":1024}},"site_config":{"theme":"dark","themeVariables":{"primaryColor":"#ff0000"}},"parse":{"suppress_errors":true}}',
            $options->toJson(),
        );
    }

    public function testThemeDocumentSelection(): void
    {
        $document = ['schema_version' => 2, 'extends' => 'studio'];

        self::assertSame(['theme' => $document], Options::make()->theme($document)->toArray());
        self::assertSame(
            ['theme' => ['document' => $document, 'appearance' => 'dark']],
            Options::make()->theme($document, 'dark')->toArray(),
        );
        self::assertSame(['theme' => null], Options::make()->theme(null)->toArray());
    }

    public function testDotPathsAndMerge(): void
    {
        $options = Options::make(['ascii' => ['charset' => 'ascii', 'max_width' => 80]])
            ->with('ascii.color_mode', 'truecolor')
            ->merge(['ascii' => ['max_width' => 120], 'lint' => ['enable_rules' => ['a', 'b']]])
            ->merge(['lint' => ['enable_rules' => ['c']]]);

        self::assertSame('truecolor', $options->get('ascii.color_mode'));
        self::assertSame(120, $options->get('ascii.max_width'));
        self::assertSame('ascii', $options->get('ascii.charset'));
        self::assertSame(['c'], $options->get('lint.enable_rules'));
        self::assertNull($options->get('missing.path'));
        self::assertSame('fallback', $options->get('ascii.missing', 'fallback'));

        $without = $options->without('ascii.max_width')->without('does.not.exist');
        self::assertNull($without->get('ascii.max_width'));
        self::assertSame('ascii', $without->get('ascii.charset'));
    }

    public function testFixedTime(): void
    {
        $instant = new DateTimeImmutable('2026-02-15T10:30:00.250+02:00');
        $options = Options::make()->fixedToday('2026-01-01')->fixedTime($instant);

        self::assertNull($options->get('fixed_today'));
        self::assertSame($instant->getTimestamp() * 1000 + 250, $options->get('fixed_unix_millis'));
        self::assertSame(120, $options->get('fixed_local_offset_minutes'));

        $today = $options->fixedToday($instant);
        self::assertSame('2026-02-15', $today->get('fixed_today'));
        self::assertNull($today->get('fixed_unix_millis'));
    }

    public function testUnencodableValuesThrow(): void
    {
        $this->expectException(InvalidOptionsException::class);

        Options::encode(['background' => "\xB1\x31"]);
    }
}
