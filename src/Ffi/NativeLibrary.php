<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp\Ffi;

use FFI;
use FFI\CData;
use FFI\Exception as FFIException;
use InvalidArgumentException;
use JsonException;
use Lukasss93\MermanPhp\Exception\LibraryException;
use Lukasss93\MermanPhp\Exception\MermanException;
use Lukasss93\MermanPhp\Font;
use Lukasss93\MermanPhp\IconPack;
use Lukasss93\MermanPhp\Operation;
use Lukasss93\MermanPhp\Result;
use Lukasss93\MermanPhp\Status;

/**
 * Low-level bridge to the Merman native C ABI 4 through PHP FFI.
 *
 * One instance exists per loaded library. It negotiates the ABI with `merman_get_native_api()`
 * and exposes the returned function table as typed PHP methods, taking care of record sizes,
 * borrowed input buffers and the release of Merman-owned results.
 *
 * Most applications should use {@see \Lukasss93\MermanPhp\Merman} instead.
 */
final class NativeLibrary
{
    public const ABI_VERSION = 4;

    public const MINIMUM_PREFIX_LAYOUT_DIGEST = 'sha256:625a760f4d5514b346e13e514c3095e202eb718497c410634d7c5bfd3e1fdce2';

    /**
     * Merman SDK release whose header this package mirrors and the installer downloads by default.
     */
    public const SDK_VERSION = '0.12.4';

    /**
     * FFI scope name used by {@see preload()}.
     */
    public const DEFAULT_SCOPE = 'MERMAN';

    /**
     * Number of function slots declared in MermanNativeApi (slot 0 to slot 11).
     */
    private const FUNCTION_SLOTS = 12;

    private const SLOT_EXECUTE_COLLECT_CONTROLLED = 10;

    private const SLOT_ENGINE_NEW_WITH_FONTS = 11;

    /**
     * Functions this package requires: the complete table through `execute_collect_controlled`.
     */
    private const REQUIRED_FUNCTIONS = [
        'runtime_catalog',
        'engine_new',
        'engine_try_close',
        'execute_collect',
        'result_free',
        'metadata_collect',
        'engine_new_with_services',
        'operation_control_new',
        'operation_control_cancel',
        'operation_control_release',
        'execute_collect_controlled',
    ];

    private const JSON_DEPTH = 4096;

    /** @var array<string, self> */
    private static array $instances = [];

    /** @var array<string, CData> */
    private array $functions = [];

    private string $packageVersion = '';

    private string $fullDescriptorDigest = '';

    private string $capabilityCatalogDigest = '';

    private int $abiVersion = 0;

    private readonly int $sliceSize;

    private readonly int $resultSize;

    private function __construct(private readonly FFI $ffi, public readonly string $origin)
    {
        $this->sliceSize = FFI::sizeof($ffi->type('MermanNativeSlice'));
        $this->resultSize = FFI::sizeof($ffi->type('MermanNativeResult'));
        $this->discover();
    }

    /**
     * Loads (once per process) the Merman shared library.
     *
     * Without an explicit path a scope registered by {@see preload()} is used first, then the
     * lookup described in {@see LibraryLocator}.
     */
    public static function load(?string $library = null): self
    {
        self::assertFfiAvailable();

        if ($library === null || $library === '') {
            $scoped = self::tryScope(self::DEFAULT_SCOPE);
            if ($scoped !== null) {
                return $scoped;
            }
        }

        $path = LibraryLocator::locate($library);

        return self::$instances['lib:' . $path] ??= new self(self::define($path), $path);
    }

    /**
     * Uses FFI definitions preloaded with {@see preload()} under the given scope.
     */
    public static function fromScope(string $scope = self::DEFAULT_SCOPE): self
    {
        self::assertFfiAvailable();

        return self::tryScope($scope) ?? throw new LibraryException(sprintf(
            'The FFI scope "%s" is not available. Call %s::preload() from your opcache.preload script.',
            $scope,
            self::class,
        ));
    }

    /**
     * Registers the Merman FFI definitions under a named scope.
     *
     * Call it from an `opcache.preload` script when `ffi.enable=preload` (the PHP default) so that
     * web requests can use the library without enabling FFI globally.
     */
    public static function preload(?string $library = null, string $scope = self::DEFAULT_SCOPE): void
    {
        self::assertFfiAvailable();

        if (preg_match('/^[A-Za-z0-9_]+$/', $scope) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid FFI scope name "%s"', $scope));
        }

        $path = LibraryLocator::locate($library);
        $header = tempnam(sys_get_temp_dir(), 'merman-ffi-');
        if ($header === false) {
            throw new LibraryException('Unable to create a temporary FFI header for preloading');
        }

        try {
            $contents = sprintf("#define FFI_SCOPE \"%s\"\n#define FFI_LIB \"%s\"\n", $scope, $path) . self::header();
            if (file_put_contents($header, $contents) === false) {
                throw new LibraryException(sprintf('Unable to write the temporary FFI header "%s"', $header));
            }

            try {
                FFI::load($header);
            } catch (FFIException $e) {
                throw self::loadFailure($path, $e);
            }
        } finally {
            @unlink($header);
        }
    }

    /**
     * Whether the library can be loaded in the current process.
     */
    public static function isAvailable(?string $library = null): bool
    {
        try {
            self::load($library);

            return true;
        } catch (MermanException) {
            return false;
        }
    }

    /**
     * Path of the C declarations used by this package.
     */
    public static function headerPath(): string
    {
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'resources' . DIRECTORY_SEPARATOR . 'merman_ffi.h';
    }

    // ---------------------------------------------------------------------------------------------
    // Library identity
    // ---------------------------------------------------------------------------------------------

    /**
     * Version of the loaded Merman package, e.g. `0.12.4`.
     */
    public function packageVersion(): string
    {
        return $this->packageVersion;
    }

    public function abiVersion(): int
    {
        return $this->abiVersion;
    }

    public function fullDescriptorDigest(): string
    {
        return $this->fullDescriptorDigest;
    }

    /**
     * Digest identifying the capabilities compiled into the loaded artifact.
     */
    public function capabilityCatalogDigest(): string
    {
        return $this->capabilityCatalogDigest;
    }

    /**
     * Whether the artifact exposes the memory-font engine constructor (ABI slot 11).
     */
    public function supportsFontEngine(): bool
    {
        return isset($this->functions['engine_new_with_fonts']);
    }

    // ---------------------------------------------------------------------------------------------
    // Catalogs
    // ---------------------------------------------------------------------------------------------

    /**
     * Runtime catalog (schema 1): capabilities, operations, outputs, options schemas, resources...
     *
     * @return array<string, mixed>
     */
    public function runtimeCatalog(): array
    {
        $outcome = $this->collect(fn (CData $result): int => ($this->functions['runtime_catalog'])($result));
        $this->check($outcome, 'Unable to read the Merman runtime catalog');

        $catalog = $this->decode($outcome['payload'], 'runtime catalog');

        return is_array($catalog) ? $catalog : [];
    }

    /**
     * Named metadata document, e.g. `supported-diagrams`, `theme-catalog`, `lint-rule-catalog`,
     * `diagram-family-capabilities`, `ascii-capabilities` or `supported-themes`.
     */
    public function metadata(string $id): mixed
    {
        $keep = [];
        $slice = $this->slice($id, $keep);
        $outcome = $this->collect(fn (CData $result): int => ($this->functions['metadata_collect'])($slice, $result));
        $this->check($outcome, sprintf('Unable to read the Merman metadata "%s"', $id));

        return $this->decode($outcome['payload'], sprintf('metadata "%s"', $id));
    }

    // ---------------------------------------------------------------------------------------------
    // Engines
    // ---------------------------------------------------------------------------------------------

    /**
     * Creates an engine using deterministic text measurement.
     *
     * @return int Opaque engine token
     */
    public function engineNew(string $optionsJson = ''): int
    {
        $keep = [];
        $config = $this->engineConfig($optionsJson, $keep);
        $token = $this->ffi->new('MermanNativeEngineToken');

        $outcome = $this->collect(
            fn (CData $result): int => ($this->functions['engine_new'])(FFI::addr($config), FFI::addr($token), $result),
        );
        $this->check($outcome, 'Unable to create the Merman engine');

        return $this->token($token);
    }

    /**
     * Creates an engine owning an immutable registry of IconifyJSON packs.
     *
     * @param list<IconPack> $iconPacks
     *
     * @return int Opaque engine token
     */
    public function engineNewWithServices(string $optionsJson, array $iconPacks): int
    {
        $keep = [];
        $config = $this->ffi->new('MermanNativeEngineServicesConfig');
        $config->struct_size = FFI::sizeof($config);
        $config->engine_config = $this->engineConfig($optionsJson, $keep);

        $count = count($iconPacks);
        if ($count > 0) {
            $packs = $this->ffi->new(sprintf('MermanNativeIconPack[%d]', $count));
            $packSize = FFI::sizeof($this->ffi->type('MermanNativeIconPack'));

            foreach (array_values($iconPacks) as $index => $pack) {
                $record = $this->ffi->new('MermanNativeIconPack');
                $record->struct_size = $packSize;
                $record->json = $this->slice($pack->json, $keep);
                $record->registration_name = $this->slice($pack->name ?? '', $keep);
                $packs[$index] = $record;
            }

            $keep[] = $packs;
            $config->icon_packs = $this->ffi->cast('const MermanNativeIconPack *', FFI::addr($packs));
        }
        $config->icon_pack_count = $count;

        $token = $this->ffi->new('MermanNativeEngineToken');
        $outcome = $this->collect(
            fn (CData $result): int => ($this->functions['engine_new_with_services'])(FFI::addr($config), FFI::addr($token), $result),
        );
        $this->check($outcome, 'Unable to create the Merman engine with icon packs');

        return $this->token($token);
    }

    /**
     * Creates an engine whose text measurement and painting use caller-supplied fonts and,
     * optionally, Merman's bundled fallback fonts.
     *
     * @param list<Font> $fonts
     *
     * @return int Opaque engine token
     */
    public function engineNewWithFonts(string $optionsJson, array $fonts, bool $useBundledFonts): int
    {
        if (!$this->supportsFontEngine()) {
            throw new LibraryException(sprintf(
                'The loaded Merman library (%s) does not expose the memory-font engine constructor.',
                $this->packageVersion,
            ));
        }

        $keep = [];
        $config = $this->ffi->new('MermanNativeFontEngineConfig');
        $config->struct_size = FFI::sizeof($config);
        $config->options_json = $this->slice($optionsJson, $keep);

        $count = count($fonts);
        if ($count > 0) {
            $slices = $this->ffi->new(sprintf('MermanNativeSlice[%d]', $count));
            foreach (array_values($fonts) as $index => $font) {
                $slices[$index] = $this->slice($font->bytes, $keep);
            }

            $keep[] = $slices;
            $config->fonts = $this->ffi->cast('const MermanNativeSlice *', FFI::addr($slices));
        }
        $config->font_count = $count;
        $config->use_bundled_fonts = $useBundledFonts ? 1 : 0;

        $token = $this->ffi->new('MermanNativeEngineToken');
        $outcome = $this->collect(
            fn (CData $result): int => ($this->functions['engine_new_with_fonts'])(FFI::addr($config), FFI::addr($token), $result),
        );
        $this->check($outcome, 'Unable to create the Merman engine with fonts');

        return $this->token($token);
    }

    /**
     * Closes an engine. Never blocks: returns {@see Status::Busy} if an operation is running.
     */
    public function engineTryClose(int $engine): Status
    {
        $status = ($this->functions['engine_try_close'])($engine);

        return Status::tryFrom($status) ?? Status::InternalError;
    }

    /**
     * Runs one operation on an engine.
     *
     * @param string   $optionsJson Request options, deep-merged over the engine baseline
     * @param string   $uri         Document URI, required by document-analysis operations
     * @param int|null $timeoutMs   Deadline after which the operation is cancelled
     */
    public function execute(
        int $engine,
        Operation $operation,
        string $source,
        string $optionsJson = '',
        string $uri = '',
        ?int $timeoutMs = null,
    ): Result {
        $keep = [];
        $request = $this->ffi->new('MermanNativeOperationRequest');
        $request->struct_size = FFI::sizeof($request);
        $request->operation = $operation->value;
        $request->source = $this->slice($source, $keep);
        $request->uri = $this->slice($uri, $keep);
        $request->options_json = $this->slice($optionsJson, $keep);

        if ($timeoutMs === null) {
            $outcome = $this->collect(
                fn (CData $result): int => ($this->functions['execute_collect'])($engine, FFI::addr($request), $result),
            );
        } else {
            $control = $this->operationControl($timeoutMs);

            try {
                $outcome = $this->collect(
                    fn (CData $result): int => ($this->functions['execute_collect_controlled'])($engine, $control, FFI::addr($request), $result),
                );
            } finally {
                ($this->functions['operation_control_release'])($control);
            }
        }

        $this->check($outcome);
        $metadata = $this->decode($outcome['payload'], $operation->id() . ' metadata');

        return new Result(
            Operation::tryFrom($outcome['operation']) ?? $operation,
            $outcome['mediaType'] !== '' ? $outcome['mediaType'] : $operation->mediaType(),
            $outcome['data'],
            is_array($metadata) ? $metadata : [],
        );
    }

    // ---------------------------------------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------------------------------------

    private function discover(): void
    {
        $keep = [];
        $request = $this->ffi->new('MermanNativeApiRequest');
        $request->struct_size = FFI::sizeof($request);
        $request->expected_abi_version = self::ABI_VERSION;
        $request->expected_minimum_prefix_layout_digest = $this->slice(self::MINIMUM_PREFIX_LAYOUT_DIGEST, $keep);

        $api = $this->ffi->new('MermanNativeApi');
        $api->struct_size = FFI::sizeof($api);

        $status = $this->ffi->merman_get_native_api(FFI::addr($request), FFI::addr($api));
        if ($status !== Status::Ok->value) {
            throw new LibraryException(sprintf(
                'Merman ABI negotiation failed for "%s" with status %d (%s). This package requires native ABI %d (Merman SDK %s).',
                $this->origin,
                $status,
                Status::tryFrom($status)?->label() ?? 'unknown',
                self::ABI_VERSION,
                self::SDK_VERSION,
            ), Status::tryFrom($status));
        }

        $this->abiVersion = $api->abi_version;
        $this->packageVersion = self::read($api->package_version);
        $this->fullDescriptorDigest = self::read($api->full_descriptor_digest);
        $this->capabilityCatalogDigest = self::read($api->capability_catalog_digest);

        if ($this->abiVersion !== self::ABI_VERSION) {
            throw new LibraryException(sprintf(
                'The Merman library "%s" implements ABI %d but this package requires ABI %d.',
                $this->origin,
                $this->abiVersion,
                self::ABI_VERSION,
            ), Status::AbiMismatch);
        }

        if ($api->struct_size < $this->prefixSize(self::SLOT_EXECUTE_COLLECT_CONTROLLED)) {
            throw new LibraryException(sprintf(
                'The Merman library "%s" (%s) exposes an incomplete function table (%d bytes).',
                $this->origin,
                $this->packageVersion,
                $api->struct_size,
            ), Status::AbiLayoutMismatch);
        }

        foreach (self::REQUIRED_FUNCTIONS as $name) {
            $function = $api->{$name};
            if ($function === null) {
                throw new LibraryException(sprintf('The Merman library "%s" does not provide %s().', $this->origin, $name));
            }
            $this->functions[$name] = $function;
        }

        if ($api->struct_size >= $this->prefixSize(self::SLOT_ENGINE_NEW_WITH_FONTS) && $api->engine_new_with_fonts !== null) {
            $this->functions['engine_new_with_fonts'] = $api->engine_new_with_fonts;
        }
    }

    /**
     * Size of the MermanNativeApi prefix ending with the given function slot.
     */
    private function prefixSize(int $slot): int
    {
        $pointer = FFI::sizeof($this->ffi->type('void *'));

        return FFI::sizeof($this->ffi->type('MermanNativeApi')) - (self::FUNCTION_SLOTS - 1 - $slot) * $pointer;
    }

    /**
     * @param list<CData> $keep Receives the buffers that must stay alive during the native call
     */
    private function engineConfig(string $optionsJson, array &$keep): CData
    {
        $config = $this->ffi->new('MermanNativeEngineConfig');
        $config->struct_size = FFI::sizeof($config);
        $config->options_json = $this->slice($optionsJson, $keep);
        $config->text_measure = null;
        $config->text_measure_user_data = null;

        return $config;
    }

    private function operationControl(int $timeoutMs): int
    {
        if ($timeoutMs < 1) {
            throw new InvalidArgumentException('The operation timeout must be at least 1 millisecond');
        }

        $control = $this->ffi->new('MermanNativeOperationControlToken');
        $outcome = $this->collect(
            fn (CData $result): int => ($this->functions['operation_control_new'])($timeoutMs, 1, FFI::addr($control), $result),
        );
        $this->check($outcome, 'Unable to create the Merman operation control');

        return $this->token($control);
    }

    /**
     * Builds a borrowed byte slice. The backing buffer is appended to $keep, which the caller
     * must hold until the native call returns.
     *
     * @param list<CData> $keep
     */
    private function slice(string $bytes, array &$keep): CData
    {
        $slice = $this->ffi->new('MermanNativeSlice');
        $slice->struct_size = $this->sliceSize;

        $length = strlen($bytes);
        if ($length === 0) {
            $slice->data = null;
            $slice->len = 0;

            return $slice;
        }

        $buffer = $this->ffi->new(sprintf('uint8_t[%d]', $length));
        FFI::memcpy($buffer, $bytes, $length);
        $keep[] = $buffer;

        $slice->data = $this->ffi->cast('const uint8_t *', FFI::addr($buffer));
        $slice->len = $length;

        return $slice;
    }

    /**
     * Invokes a producing call with a zero-initialized result record, copies the output and
     * always releases the Merman-owned allocation.
     *
     * @param callable(CData): int $call Receives the address of the result record
     *
     * @return array{status: int, operation: int, mediaType: string, data: string, payload: string}
     */
    private function collect(callable $call): array
    {
        $result = $this->ffi->new('MermanNativeResult');
        $result->struct_size = $this->resultSize;
        $address = FFI::addr($result);

        try {
            $status = $call($address);

            return [
                'status' => $status,
                'operation' => $result->operation,
                'mediaType' => self::read($result->media_type),
                'data' => self::read($result->data),
                'payload' => self::read($result->metadata_or_error_json),
            ];
        } finally {
            ($this->functions['result_free'])($address);
        }
    }

    /**
     * @param array{status: int, operation: int, mediaType: string, data: string, payload: string} $outcome
     */
    private function check(array $outcome, string $context = ''): void
    {
        if ($outcome['status'] !== Status::Ok->value) {
            throw MermanException::fromNative($outcome['status'], $outcome['payload'], $context);
        }
    }

    private function decode(string $json, string $what): mixed
    {
        if ($json === '') {
            return null;
        }

        try {
            return json_decode($json, true, self::JSON_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $e) {
            throw new MermanException(sprintf('Merman returned an invalid JSON %s: %s', $what, $e->getMessage()), previous: $e);
        }
    }

    private function token(CData $token): int
    {
        $value = $token->cdata;
        if (!is_int($value) || $value <= 0) {
            throw new LibraryException('Merman returned an invalid opaque token');
        }

        return $value;
    }

    private static function read(CData $slice): string
    {
        $length = $slice->len;
        $data = $slice->data;

        return $length > 0 && $data !== null ? FFI::string($data, $length) : '';
    }

    private static function header(): string
    {
        $header = @file_get_contents(self::headerPath());
        if ($header === false) {
            throw new LibraryException(sprintf('Unable to read the FFI header "%s"', self::headerPath()));
        }

        return $header;
    }

    private static function define(string $path): FFI
    {
        try {
            return FFI::cdef(self::header(), $path);
        } catch (FFIException $e) {
            throw self::loadFailure($path, $e);
        }
    }

    private static function tryScope(string $scope): ?self
    {
        $key = 'scope:' . $scope;
        if (isset(self::$instances[$key])) {
            return self::$instances[$key];
        }

        try {
            $ffi = FFI::scope($scope);
        } catch (FFIException) {
            return null;
        }

        return self::$instances[$key] = new self($ffi, $key);
    }

    private static function loadFailure(string $path, FFIException $e): LibraryException
    {
        $hint = str_contains($e->getMessage(), 'ffi.enable')
            ? 'FFI is restricted by the "ffi.enable" ini directive: set ffi.enable=true, or call '
                . self::class . '::preload() from an opcache.preload script.'
            : sprintf(
                'Install the native library with "vendor/bin/merman-install" or set the %s environment variable to its path.',
                LibraryLocator::ENV_VARIABLE,
            );

        return new LibraryException(
            sprintf('Unable to load the Merman native library "%s": %s. %s', $path, rtrim($e->getMessage(), '.'), $hint),
            previous: $e,
        );
    }

    private static function assertFfiAvailable(): void
    {
        if (!extension_loaded('ffi')) {
            throw new LibraryException('The PHP FFI extension (ext-ffi) is required to use Merman.');
        }
    }
}
