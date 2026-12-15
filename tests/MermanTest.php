<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp\Tests;

use InvalidArgumentException;
use LogicException;
use Lukasss93\MermanPhp\Exception\CancelledException;
use Lukasss93\MermanPhp\Exception\InvalidOptionsException;
use Lukasss93\MermanPhp\Exception\ParseException;
use Lukasss93\MermanPhp\Exception\RenderException;
use Lukasss93\MermanPhp\Merman;
use Lukasss93\MermanPhp\Operation;
use Lukasss93\MermanPhp\Options;

final class MermanTest extends NativeTestCase
{
    private Merman $merman;

    protected function setUp(): void
    {
        $this->merman = new Merman(library: self::library());
    }

    protected function tearDown(): void
    {
        $this->merman->close();
    }

    public function testRendersSvg(): void
    {
        $svg = $this->merman->renderSvg(self::FLOWCHART);

        self::assertStringStartsWith('<svg', $svg);
        self::assertStringContainsString('Hello', $svg);
        self::assertStringContainsString('World', $svg);
    }

    public function testExecuteReturnsMetadata(): void
    {
        $result = $this->merman->execute(Operation::Svg, self::FLOWCHART, ['svg' => ['diagram_id' => 'my-diagram']]);

        self::assertSame(Operation::Svg, $result->operation);
        self::assertSame('image/svg+xml', $result->mediaType);
        self::assertStringStartsWith('<svg id="my-diagram"', $result->data);
        self::assertSame('svg', $result->metadata['operation_id']);
        self::assertSame('deterministic', $result->metadata['runtime_policy']);
        self::assertSame(strlen($result->data), $result->metadata['byte_length']);
        self::assertStringStartsWith('data:image/svg+xml;base64,', $result->toDataUri());
        self::assertSame($result->data, (string) $result);
    }

    public function testBaselineAndRequestOptionsAreMerged(): void
    {
        $merman = new Merman(Options::make()->theme('studio', 'dark'), library: self::library());

        $result = $merman->execute(Operation::Svg, self::FLOWCHART, Options::make()->diagramId('merged'));

        self::assertStringStartsWith('<svg id="merged"', $result->data);
        self::assertSame('studio', $result->metadata['theme_outcome']['preset_id']);
        self::assertSame('dark', $result->metadata['theme_outcome']['appearance']);
        $merman->close();
    }

    public function testRendersBinaryFormatsWithBundledFonts(): void
    {
        $png = $this->merman->execute(Operation::Png, self::FLOWCHART, Options::make()->scale(2));
        self::assertStringStartsWith("\x89PNG\r\n\x1a\n", $png->data);
        self::assertSame(2.0, (float) $png->metadata['output_plan']['effective_scale']);

        self::assertStringStartsWith("\xFF\xD8\xFF", $this->merman->renderJpeg(self::FLOWCHART));
        self::assertStringStartsWith('%PDF-', $this->merman->renderPdf(self::FLOWCHART));
    }

    public function testBinaryFormatsNeedFontsWhenBundledFontsAreDisabled(): void
    {
        $merman = new Merman(bundledFonts: false, library: self::library());

        $this->expectException(RenderException::class);

        try {
            $merman->renderPng(self::FLOWCHART);
        } finally {
            $merman->close();
        }
    }

    public function testRendersToFile(): void
    {
        $path = sys_get_temp_dir() . '/mermaid-php-test-' . bin2hex(random_bytes(4)) . '.png';

        try {
            $result = $this->merman->renderToFile(self::FLOWCHART, $path);

            self::assertSame(Operation::Png, $result->operation);
            self::assertFileExists($path);
            self::assertSame($result->data, file_get_contents($path));
        } finally {
            @unlink($path);
        }
    }

    public function testRendersAscii(): void
    {
        $text = $this->merman->renderAscii(self::FLOWCHART);
        self::assertStringContainsString('│ Hello ├', $text);

        $ascii = $this->merman->renderAscii(self::FLOWCHART, Options::make()->ascii(['charset' => 'ascii']));
        self::assertStringContainsString('| Hello |', $ascii);
    }

    public function testParseErrorsAreTyped(): void
    {
        try {
            $this->merman->renderSvg("flowchart LR\n  A -->");
            self::fail('A parse error was expected');
        } catch (ParseException $e) {
            self::assertStringContainsString('unexpected end of input', $e->getMessage());
            self::assertSame('merman.parse.diagram_parse', $e->getDiagnosticCode());
            self::assertSame('flowchart-v2', $e->getDiagnostic()['diagram_type'] ?? null);
            self::assertIsArray($e->getSpan());
        }
    }

    public function testUnknownDiagramIsAParseError(): void
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('No Mermaid diagram type detected');

        $this->merman->renderSvg('this is not a diagram');
    }

    public function testInvalidOptionsAreRejected(): void
    {
        $this->expectException(InvalidOptionsException::class);
        $this->expectExceptionMessage('unknown options_json field `bogus`');

        $this->merman->renderSvg(self::FLOWCHART, ['bogus' => true]);
    }

    public function testInvalidBaselineOptionsFailAtConstruction(): void
    {
        $this->expectException(InvalidOptionsException::class);

        new Merman('{not json', library: self::library());
    }

    public function testTimeoutCancelsTheOperation(): void
    {
        $source = "flowchart TD\n";
        for ($i = 0; $i < 400; $i++) {
            $source .= sprintf("  N%d --> N%d\n", $i, ($i * 7) % 400);
        }

        $this->merman->setTimeout(1);
        self::assertSame(1, $this->merman->timeout());

        try {
            $this->merman->renderSvg($source);
            self::fail('The operation was expected to time out');
        } catch (CancelledException $e) {
            self::assertSame('deadline_exceeded', $e->getReason());
        }

        $this->merman->setTimeout(null);
        self::assertStringStartsWith('<svg', $this->merman->execute(Operation::Svg, self::FLOWCHART, timeout: 60_000)->data);
    }

    public function testValidation(): void
    {
        self::assertTrue($this->merman->isValid(self::FLOWCHART));
        self::assertFalse($this->merman->isValid("flowchart LR\n  A -->"));

        $report = $this->merman->validate("flowchart LR\n  A -->");
        self::assertFalse($report['valid']);
        self::assertSame('MERMAN_PARSE_ERROR', $report['code_name']);
    }

    public function testAnalysis(): void
    {
        $analysis = $this->merman->analyze(self::FLOWCHART);
        self::assertTrue($analysis['valid']);
        self::assertSame(0, $analysis['summary']['errors']);

        $markdown = "# Title\n\n```mermaid\nflowchart LR\n  A -->\n```\n";
        $document = $this->merman->analyzeDocument($markdown, 'file:///docs/readme.md');
        self::assertFalse($document['valid']);
        self::assertSame('markdown', $document['source']['kind']);
        self::assertSame(5, $document['diagnostics'][0]['span']['line']);

        self::assertIsArray($this->merman->analysisFacts(self::FLOWCHART));
        self::assertIsArray($this->merman->documentFacts($markdown, 'file:///docs/readme.md'));
    }

    public function testDocumentAnalysisRequiresUri(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->merman->execute(Operation::DocumentAnalysisJson, '# Title');
    }

    public function testSemanticModelAndLayout(): void
    {
        $model = $this->merman->parse(self::FLOWCHART);
        self::assertSame('LR', $model['direction']);
        self::assertSame(['A', 'B'], array_column($model['nodes'], 'id'));

        $layout = $this->merman->layout(self::FLOWCHART);
        self::assertArrayHasKey('layout', $layout);
        self::assertArrayHasKey('semantic', $layout);

        self::assertIsArray($this->merman->svgPlan(self::FLOWCHART));
        self::assertIsArray($this->merman->edgeGeometry(self::FLOWCHART));
    }

    public function testDrawList(): void
    {
        $drawList = $this->merman->drawList(self::FLOWCHART, Options::make()
            ->layoutBackend('dagre')
            ->siteConfig(['look' => 'classic', 'htmlLabels' => false, 'flowchart' => ['curve' => 'linear']]));

        self::assertSame(1, $drawList['schemaVersion'] ?? null);
    }

    public function testThemes(): void
    {
        $catalog = $this->merman->themeCatalog();
        self::assertContains('studio', array_column($catalog['presets'], 'id'));

        $document = $this->merman->exportThemePreset('studio');
        self::assertSame('studio', $document['id']);

        $resolved = $this->merman->resolveTheme($document, 'dark');
        self::assertTrue($resolved['ok']);

        $invalid = $this->merman->resolveTheme('{"extends": "studio"}');
        self::assertFalse($invalid['ok']);
        self::assertArrayHasKey('line', $invalid);
    }

    public function testIntrospection(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+/', $this->merman->version());
        self::assertContains('flowchart', $this->merman->supportedDiagrams());
        self::assertTrue($this->merman->supports(Operation::Svg));

        $catalog = $this->merman->runtimeCatalog();
        self::assertSame($this->merman->version(), $catalog['package_version']);
        self::assertContains(4, $catalog['options_schema_versions']);
        self::assertIsArray($this->merman->metadata('lint-rule-catalog'));
    }

    public function testClosedInstanceCannotBeUsed(): void
    {
        $this->merman->close();
        $this->merman->close();
        self::assertTrue($this->merman->engine()->isClosed());

        $this->expectException(LogicException::class);
        $this->merman->renderSvg(self::FLOWCHART);
    }
}
