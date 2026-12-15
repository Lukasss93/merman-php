<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp\Tests;

use InvalidArgumentException;
use LogicException;
use Lukasss93\MermanPhp\Engine;
use Lukasss93\MermanPhp\Exception\InvalidOptionsException;
use Lukasss93\MermanPhp\Exception\LibraryException;
use Lukasss93\MermanPhp\Exception\RenderException;
use Lukasss93\MermanPhp\Ffi\NativeLibrary;
use Lukasss93\MermanPhp\Font;
use Lukasss93\MermanPhp\IconPack;
use Lukasss93\MermanPhp\Merman;
use Lukasss93\MermanPhp\Operation;
use Lukasss93\MermanPhp\Status;

final class EngineTest extends NativeTestCase
{
    private const ARCHITECTURE = "architecture-beta\n  service db(test:marker)[Database]";

    public function testLibraryNegotiatesAbi4(): void
    {
        $library = self::library();

        self::assertSame(NativeLibrary::ABI_VERSION, $library->abiVersion());
        self::assertNotSame('', $library->packageVersion());
        self::assertStringStartsWith('sha256:', $library->fullDescriptorDigest());
        self::assertNotSame('', $library->capabilityCatalogDigest());
        self::assertSame($library, NativeLibrary::load());
        self::assertTrue(NativeLibrary::isAvailable());
    }

    public function testMissingLibraryPathIsReported(): void
    {
        $this->expectException(LibraryException::class);
        $this->expectExceptionMessage('does not exist');

        NativeLibrary::load('/nonexistent/libmerman_ffi.so');
    }

    public function testEngineLifecycle(): void
    {
        $engine = Engine::create(self::library());

        self::assertFalse($engine->hasFonts());
        self::assertStringStartsWith('<svg', $engine->execute(Operation::Svg, self::FLOWCHART)->data);

        $engine->close();
        self::assertTrue($engine->isClosed());

        $this->expectException(LogicException::class);
        $engine->execute(Operation::Svg, self::FLOWCHART);
    }

    public function testClosedTokensAreRejectedByTheLibrary(): void
    {
        $library = self::library();
        $token = $library->engineNew();

        self::assertSame(Status::Ok, $library->engineTryClose($token));
        self::assertSame(Status::InvalidEngine, $library->engineTryClose($token));

        $this->expectException(LibraryException::class);
        $library->execute($token, Operation::Svg, self::FLOWCHART);
    }

    public function testEnginesCannotBeCloned(): void
    {
        $engine = Engine::create(self::library());

        $this->expectException(LogicException::class);

        try {
            $copy = clone $engine;
            unset($copy);
        } finally {
            $engine->close();
        }
    }

    public function testBundledFontsEngine(): void
    {
        $engine = Engine::create(self::library(), bundledFonts: true);

        self::assertTrue($engine->hasFonts());
        self::assertStringStartsWith("\x89PNG", $engine->execute(Operation::Png, self::FLOWCHART)->data);

        // The bundled Latin fonts cannot shape CJK text: such labels need caller-supplied fonts.
        $this->expectException(RenderException::class);
        $engine->execute(Operation::Svg, "flowchart LR\n  A[日本語] --> B");
    }

    public function testCallerSuppliedFonts(): void
    {
        $candidates = array_merge(
            glob('/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf') ?: [],
            glob('/usr/share/fonts/**/*.ttf') ?: [],
            glob('/System/Library/Fonts/Supplemental/Arial.ttf') ?: [],
            glob('C:/Windows/Fonts/arial.ttf') ?: [],
        );

        if ($candidates === []) {
            self::markTestSkipped('No system TrueType font found');
        }

        $merman = new Merman(fonts: [$candidates[0]], library: self::library());

        self::assertTrue($merman->engine()->hasFonts());
        self::assertStringStartsWith("\x89PNG", $merman->renderPng(self::FLOWCHART));
        $merman->close();
    }

    public function testInvalidFontsAreRejected(): void
    {
        $this->expectException(InvalidOptionsException::class);

        Engine::create(self::library(), fonts: [Font::fromBytes('not a font')]);
    }

    public function testFontsAndIconPacksCannotBeCombined(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Engine::create(self::library(), bundledFonts: true, iconPacks: [self::iconPack()]);
    }

    public function testIconPacksAreResolved(): void
    {
        $plain = new Merman(library: self::library());
        $withIcons = new Merman(iconPacks: [self::iconPack()], library: self::library());

        self::assertStringNotContainsString('icon-test-marker', $plain->renderSvg(self::ARCHITECTURE));
        self::assertStringContainsString('icon-test-marker', $withIcons->renderSvg(self::ARCHITECTURE));

        $plain->close();
        $withIcons->close();
    }

    public function testRenamedIconPack(): void
    {
        $pack = IconPack::fromArray(self::iconPackData(), 'renamed');
        $merman = new Merman(iconPacks: [$pack], library: self::library());

        $svg = $merman->renderSvg("architecture-beta\n  service db(renamed:marker)[Database]");

        self::assertStringContainsString('icon-test-marker', $svg);
        $merman->close();
    }

    private static function iconPack(): IconPack
    {
        return IconPack::fromArray(self::iconPackData());
    }

    /**
     * @return array<string, mixed>
     */
    private static function iconPackData(): array
    {
        return [
            'prefix' => 'test',
            'width' => 24,
            'height' => 24,
            'icons' => [
                'marker' => ['body' => '<rect class="icon-test-marker" width="24" height="24" fill="#f00"/>'],
            ],
        ];
    }
}
