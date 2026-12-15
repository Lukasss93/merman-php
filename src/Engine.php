<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp;

use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use Lukasss93\MermanPhp\Exception\LibraryException;
use Lukasss93\MermanPhp\Ffi\NativeLibrary;

/**
 * A reusable native Merman engine.
 *
 * The engine keeps its construction options as an immutable baseline; each operation can pass
 * request options that are deep-merged over it. The native engine is closed on {@see close()} or
 * when the object is destroyed.
 */
final class Engine
{
    private ?int $token;

    private function __construct(
        private readonly NativeLibrary $library,
        int $token,
        private readonly bool $hasFonts,
    ) {
        $this->token = $token;
    }

    /**
     * Creates an engine.
     *
     * - with `$fonts` or `$bundledFonts`, text is measured and painted with those fonts (required
     *   for PNG, JPEG and PDF output);
     * - with `$iconPacks`, the engine resolves Iconify icons from the given packs;
     * - otherwise the engine uses Merman's deterministic text measurement.
     *
     * Fonts and icon packs cannot be combined on the same engine (native ABI limitation).
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options Baseline options
     * @param list<Font|string> $fonts Fonts or font file paths
     * @param list<IconPack> $iconPacks
     */
    public static function create(
        ?NativeLibrary $library = null,
        Options|array|string|JsonSerializable|null $options = null,
        array $fonts = [],
        bool $bundledFonts = false,
        array $iconPacks = [],
    ): self {
        $library ??= NativeLibrary::load();
        $optionsJson = Options::encode($options);
        $fonts = array_map(static fn (Font|string $font): Font => Font::from($font), array_values($fonts));

        foreach ($iconPacks as $pack) {
            if (!$pack instanceof IconPack) {
                throw new InvalidArgumentException(sprintf('Icon packs must be %s instances', IconPack::class));
            }
        }

        if ($fonts !== [] || $bundledFonts) {
            if ($iconPacks !== []) {
                throw new InvalidArgumentException('An engine cannot combine fonts and icon packs; create separate engines.');
            }

            return new self($library, $library->engineNewWithFonts($optionsJson, $fonts, $bundledFonts), true);
        }

        if ($iconPacks !== []) {
            return new self($library, $library->engineNewWithServices($optionsJson, array_values($iconPacks)), false);
        }

        return new self($library, $library->engineNew($optionsJson), false);
    }

    /**
     * Runs one operation.
     *
     * @param Options|array<string, mixed>|string|JsonSerializable|null $options Request options
     * @param string|null $uri Document URI (required by document-analysis operations)
     * @param int|null $timeout Timeout in milliseconds
     */
    public function execute(
        Operation $operation,
        string $source,
        Options|array|string|JsonSerializable|null $options = null,
        ?string $uri = null,
        ?int $timeout = null,
    ): Result {
        if ($operation->requiresUri() && ($uri === null || $uri === '')) {
            throw new InvalidArgumentException(sprintf('The %s operation requires a document URI', $operation->id()));
        }

        return $this->library->execute(
            $this->token(),
            $operation,
            $source,
            Options::encode($options),
            $uri ?? '',
            $timeout,
        );
    }

    /**
     * Whether text is measured and painted with explicit fonts (PNG, JPEG and PDF capable).
     */
    public function hasFonts(): bool
    {
        return $this->hasFonts;
    }

    public function library(): NativeLibrary
    {
        return $this->library;
    }

    public function isClosed(): bool
    {
        return $this->token === null;
    }

    /**
     * Releases the native engine. Safe to call more than once.
     */
    public function close(): void
    {
        if ($this->token === null) {
            return;
        }

        $status = $this->library->engineTryClose($this->token);
        if ($status !== Status::Ok && $status !== Status::InvalidEngine) {
            throw new LibraryException(sprintf('Unable to close the Merman engine (%s)', $status->label()), $status);
        }

        $this->token = null;
    }

    public function __destruct()
    {
        if ($this->token !== null) {
            $this->library->engineTryClose($this->token);
            $this->token = null;
        }
    }

    public function __clone()
    {
        throw new LogicException('Merman engines cannot be cloned');
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new LogicException('Merman engines cannot be serialized');
    }

    private function token(): int
    {
        return $this->token ?? throw new LogicException('The Merman engine has been closed');
    }
}
