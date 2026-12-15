<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp\Tests;

use Lukasss93\MermanPhp\Exception\CancelledException;
use Lukasss93\MermanPhp\Exception\InvalidOptionsException;
use Lukasss93\MermanPhp\Exception\LibraryException;
use Lukasss93\MermanPhp\Exception\MermanException;
use Lukasss93\MermanPhp\Exception\ParseException;
use Lukasss93\MermanPhp\Exception\RenderException;
use Lukasss93\MermanPhp\Exception\ResourceLimitException;
use Lukasss93\MermanPhp\Exception\UnsupportedOperationException;
use Lukasss93\MermanPhp\Operation;
use Lukasss93\MermanPhp\Status;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ValueError;

final class EnumsAndExceptionsTest extends TestCase
{
    public function testOperationIdsRoundTrip(): void
    {
        foreach (Operation::cases() as $operation) {
            self::assertSame($operation, Operation::fromId($operation->id()));
        }

        $this->expectException(ValueError::class);
        Operation::fromId('nope');
    }

    public function testOperationFromExtension(): void
    {
        self::assertSame(Operation::Svg, Operation::fromExtension('svg'));
        self::assertSame(Operation::Png, Operation::fromExtension('.PNG'));
        self::assertSame(Operation::Jpeg, Operation::fromExtension('jpg'));
        self::assertSame(Operation::Jpeg, Operation::fromExtension('jpeg'));
        self::assertSame(Operation::Pdf, Operation::fromExtension('pdf'));
        self::assertSame(Operation::Ascii, Operation::fromExtension('txt'));

        $this->expectException(ValueError::class);
        Operation::fromExtension('gif');
    }

    public function testOperationTraits(): void
    {
        self::assertTrue(Operation::Png->requiresFonts());
        self::assertFalse(Operation::Svg->requiresFonts());
        self::assertTrue(Operation::DocumentAnalysisJson->requiresUri());
        self::assertTrue(Operation::SemanticJson->isJson());
        self::assertSame('image/svg+xml', Operation::Svg->mediaType());
    }

    public function testStatusLabels(): void
    {
        self::assertSame('parse-error', Status::ParseError->label());
        self::assertSame('utf8-error', Status::Utf8Error->label());
        self::assertSame('resource-limit-exceeded', Status::ResourceLimitExceeded->label());
    }

    /**
     * @param class-string<MermanException> $expected
     */
    #[DataProvider('statusProvider')]
    public function testExceptionMapping(Status $status, string $expected): void
    {
        $exception = MermanException::fromNative($status->value, '{"message":"boom","kind":"generic"}');

        self::assertInstanceOf($expected, $exception);
        self::assertSame('boom', $exception->getMessage());
        self::assertSame($status, $exception->getStatus());
        self::assertSame($status->value, $exception->getCode());
        self::assertSame('generic', $exception->getKind());
    }

    /**
     * @return iterable<string, array{Status, class-string<MermanException>}>
     */
    public static function statusProvider(): iterable
    {
        yield 'invalid argument' => [Status::InvalidArgument, InvalidOptionsException::class];
        yield 'options json' => [Status::OptionsJsonError, InvalidOptionsException::class];
        yield 'parse' => [Status::ParseError, ParseException::class];
        yield 'no diagram' => [Status::NoDiagram, ParseException::class];
        yield 'render' => [Status::RenderError, RenderException::class];
        yield 'unsupported' => [Status::UnsupportedOperation, UnsupportedOperationException::class];
        yield 'resource' => [Status::ResourceLimitExceeded, ResourceLimitException::class];
        yield 'cancelled' => [Status::Cancelled, CancelledException::class];
        yield 'invalid engine' => [Status::InvalidEngine, LibraryException::class];
        yield 'panic' => [Status::Panic, MermanException::class];
    }

    public function testExceptionDetails(): void
    {
        $exception = MermanException::fromNative(
            Status::ParseError->value,
            '{"message":"bad","details":{"diagnostic":{"code":"merman.parse.diagram_parse","span":{"start":1,"end":2}}}}',
            'Rendering failed',
        );

        self::assertInstanceOf(ParseException::class, $exception);
        self::assertSame('Rendering failed: bad', $exception->getMessage());
        self::assertSame('merman.parse.diagram_parse', $exception->getDiagnosticCode());
        self::assertSame(['start' => 1, 'end' => 2], $exception->getSpan());

        $missing = MermanException::fromNative(
            Status::UnsupportedOperation->value,
            '{"message":"no","kind":"missing-capability","capability_id":"pdf"}',
        );
        self::assertSame('pdf', $missing->getCapabilityId());

        $cancelled = MermanException::fromNative(
            Status::Cancelled->value,
            '{"details":{"cancellation":{"phase":"layout","reason":"deadline_exceeded"}}}',
        );
        self::assertInstanceOf(CancelledException::class, $cancelled);
        self::assertSame('deadline_exceeded', $cancelled->getReason());
        self::assertSame('layout', $cancelled->getPhase());
        self::assertSame('Merman returned status 17 (cancelled)', $cancelled->getMessage());
    }

    public function testInvalidPayloadIsKeptAsMessage(): void
    {
        $exception = MermanException::fromNative(99, 'not json');

        self::assertSame('not json', $exception->getMessage());
        self::assertNull($exception->getStatus());
    }
}
