<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp\Tests;

use Lukasss93\MermanPhp\Merman;
use Lukasss93\MermanPhp\SystemFonts;

final class SystemFontsTest extends NativeTestCase
{
    private const WRAPPING = "flowchart TD\na[Telegram aggiunge nuove cose]\nb[Utenti si lamentano]\n\na-->b-->a";

    public function testParsesCssFontStacks(): void
    {
        self::assertSame(
            ['trebuchet ms', 'Segoe UI', 'arial', 'sans-serif'],
            SystemFonts::parseStack('"trebuchet ms", \'Segoe UI\',arial , sans-serif'),
        );
        self::assertSame([], SystemFonts::parseStack(''));
    }

    public function testExtractsTheLabelStackFromSvg(): void
    {
        $svg = '<svg><style>#d{font-family:"trebuchet ms",verdana;}#d .label{color:red;font-family:"Inter", arial, sans-serif;}</style></svg>';

        self::assertSame('"Inter", arial, sans-serif', SystemFonts::stackFromSvg($svg));
        self::assertSame('"trebuchet ms",verdana', SystemFonts::stackFromSvg('<style>#d{font-family:"trebuchet ms",verdana}</style>'));
        self::assertNull(SystemFonts::stackFromSvg('<svg/>'));
    }

    public function testMissingFamiliesAreNotResolved(): void
    {
        self::assertNull(SystemFonts::find('Merman Php Font That Does Not Exist'));
        self::assertNull(SystemFonts::find(''));
        self::assertNull(SystemFonts::forLanguage('not a language!'));
    }

    public function testResolvesTheFirstInstalledFamily(): void
    {
        $fonts = SystemFonts::resolve(['Merman Php Font That Does Not Exist', 'sans-serif']);
        if ($fonts === []) {
            self::markTestSkipped('No system sans-serif font found');
        }

        self::assertSame(SystemFonts::find('sans-serif'), $fonts[0]->path);
    }

    public function testSystemFontsMeasureLabelsLikeTheViewer(): void
    {
        if (SystemFonts::resolve() === []) {
            self::markTestSkipped('No system font matches the default label stack');
        }

        $deterministic = new Merman(library: self::library());
        $system = new Merman(library: self::library(), systemFonts: true);

        self::assertNotSame([], $system->fonts());
        self::assertSame([], $deterministic->fonts());
        self::assertTrue($system->engine()->hasFonts());

        // Real fonts are wider than the deterministic metrics: the first label needs more lines.
        self::assertGreaterThanOrEqual(
            self::labelHeight($deterministic->renderSvg(self::WRAPPING)),
            self::labelHeight($system->renderSvg(self::WRAPPING)),
        );
        self::assertStringStartsWith("\x89PNG", $system->renderPng(self::WRAPPING));

        $deterministic->close();
        $system->close();
    }

    public function testExplicitFontsBecomeFallbacks(): void
    {
        $cjk = SystemFonts::forLanguage('ja');
        if (SystemFonts::resolve() === [] || $cjk === null) {
            self::markTestSkipped('System fonts for the default stack or Japanese are not installed');
        }

        $merman = new Merman(fonts: [$cjk], library: self::library(), systemFonts: true);

        self::assertSame($cjk, $merman->fonts()[count($merman->fonts()) - 1]);
        self::assertStringStartsWith('<svg', $merman->renderSvg("flowchart LR\n  A[日本語] --> B[World]"));
        $merman->close();
    }

    private static function labelHeight(string $svg): float
    {
        self::assertMatchesRegularExpression('/<foreignObject width="[\d.]+" height="([\d.]+)"/', $svg);
        preg_match('/<foreignObject width="[\d.]+" height="([\d.]+)"/', $svg, $match);

        return (float) $match[1];
    }
}
