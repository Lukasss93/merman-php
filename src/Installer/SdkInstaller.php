<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp\Installer;

use Closure;
use FilesystemIterator;
use InvalidArgumentException;
use JsonException;
use Lukasss93\MermanPhp\Exception\LibraryException;
use Lukasss93\MermanPhp\Ffi\LibraryLocator;
use Lukasss93\MermanPhp\Ffi\NativeLibrary;
use Lukasss93\MermanPhp\Ffi\Platform;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use ZipArchive;

/**
 * Downloads a prebuilt Merman native C SDK from the GitHub releases, verifies its SHA-256
 * checksum and installs the shared library together with its license notices.
 */
final class SdkInstaller
{
    public const DOWNLOAD_URL = 'https://github.com/Latias94/merman/releases/download/v%s/%s';

    /**
     * SDK flavors: `full` (math + ELK layout), `math` (math, no ELK) and `standard` (neither).
     */
    public const FLAVORS = ['full', 'math', 'standard'];

    public const MARKER_FILE = 'install.json';

    /**
     * Files and directories copied from the SDK root next to the library.
     */
    private const LEGAL_FILES = [
        'LICENSE-APACHE',
        'LICENSE-MIT',
        'THIRD_PARTY_NOTICES.md',
        'THIRD_PARTY_LICENSES',
        'SOURCE_AVAILABILITY.md',
        'manifest.json',
        'runtime-catalog.json',
    ];

    private readonly Closure $logger;

    /**
     * @param (callable(string): void)|null $logger Receives progress messages
     */
    public function __construct(?callable $logger = null)
    {
        $this->logger = $logger !== null ? $logger(...) : static function (string $message): void {
        };
    }

    public static function assetName(string $flavor, Platform $platform): string
    {
        return sprintf('merman-sdk-native-%s-%s.%s', $flavor, $platform->value, $platform->archiveExtension());
    }

    public static function downloadUrl(string $version, string $flavor, Platform $platform): string
    {
        return sprintf(self::DOWNLOAD_URL, $version, self::assetName($flavor, $platform));
    }

    /**
     * Installs the SDK library into `<directory>/<target>/` and returns the library path.
     *
     * @param string|null $directory Base directory, defaults to this package's `lib/` directory
     */
    public function install(
        string $version = NativeLibrary::SDK_VERSION,
        string $flavor = 'full',
        ?Platform $platform = null,
        ?string $directory = null,
        bool $force = false,
    ): string {
        if (!in_array($flavor, self::FLAVORS, true)) {
            throw new InvalidArgumentException(sprintf('Unknown SDK flavor "%s"; use one of: %s', $flavor, implode(', ', self::FLAVORS)));
        }

        if (preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?$/', $version) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid Merman version "%s"', $version));
        }

        $platform ??= Platform::current();
        $destination = dirname(LibraryLocator::installedPath($platform, $directory));
        $libraryPath = $destination . DIRECTORY_SEPARATOR . $platform->libraryFileName();

        if (!$force && $this->isInstalled($destination, $libraryPath, $version, $flavor)) {
            $this->log(sprintf('Merman %s (%s) is already installed in %s', $version, $flavor, $destination));

            return $libraryPath;
        }

        $asset = self::assetName($flavor, $platform);
        $url = self::downloadUrl($version, $flavor, $platform);
        $work = $this->temporaryDirectory();

        try {
            $archive = $work . DIRECTORY_SEPARATOR . $asset;

            $this->log(sprintf('Downloading %s', $url));
            $this->download($url . '.sha256', $archive . '.sha256');
            $expected = $this->parseChecksum($archive . '.sha256');
            $this->download($url, $archive);

            $actual = hash_file('sha256', $archive);
            if ($actual === false || !hash_equals($expected, $actual)) {
                throw new LibraryException(sprintf('Checksum mismatch for %s: expected %s, got %s', $asset, $expected, $actual ?: 'n/a'));
            }
            $this->log(sprintf('Verified SHA-256 %s', $expected));

            $extracted = $work . DIRECTORY_SEPARATOR . 'sdk';
            $this->log('Extracting the SDK');
            $this->extract($archive, $extracted);

            $library = $this->find($extracted, $platform->libraryFileName());
            $root = $this->sdkRoot($extracted, $library);

            $this->ensureDirectory($destination);
            $this->replaceFile($library, $libraryPath);

            foreach (self::LEGAL_FILES as $name) {
                $source = $root . DIRECTORY_SEPARATOR . $name;
                if (file_exists($source)) {
                    $this->copy($source, $destination . DIRECTORY_SEPARATOR . $name);
                }
            }

            $this->writeMarker($destination, [
                'version' => $version,
                'flavor' => $flavor,
                'target' => $platform->value,
                'asset' => $asset,
                'sha256' => $expected,
                'installed_at' => gmdate('c'),
            ]);
        } finally {
            $this->remove($work);
        }

        $this->log(sprintf('Installed %s', $libraryPath));

        return $libraryPath;
    }

    private function isInstalled(string $destination, string $libraryPath, string $version, string $flavor): bool
    {
        $marker = $destination . DIRECTORY_SEPARATOR . self::MARKER_FILE;
        if (!is_file($libraryPath) || !is_file($marker)) {
            return false;
        }

        try {
            $data = json_decode((string) file_get_contents($marker), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        return is_array($data) && ($data['version'] ?? null) === $version && ($data['flavor'] ?? null) === $flavor;
    }

    private function download(string $url, string $path): void
    {
        $file = fopen($path, 'wb');
        if ($file === false) {
            throw new LibraryException(sprintf('Unable to create "%s"', $path));
        }

        try {
            if (extension_loaded('curl')) {
                $this->downloadWithCurl($url, $file);
            } else {
                $this->downloadWithStreams($url, $file);
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * @param resource $file
     */
    private function downloadWithCurl(string $url, $file): void
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new LibraryException('Unable to initialize cURL');
        }

        curl_setopt_array($handle, [
            CURLOPT_FILE => $file,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_FAILONERROR => true,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_USERAGENT => 'mermaid-php-installer',
        ]);

        $ok = curl_exec($handle);
        $error = curl_error($handle);

        if ($ok !== true) {
            throw new LibraryException(sprintf('Download of %s failed: %s', $url, $error));
        }
    }

    /**
     * @param resource $file
     */
    private function downloadWithStreams(string $url, $file): void
    {
        $context = stream_context_create([
            'http' => [
                'follow_location' => 1,
                'max_redirects' => 10,
                'user_agent' => 'mermaid-php-installer',
                'timeout' => 60,
            ],
        ]);

        $remote = @fopen($url, 'rb', false, $context);
        if ($remote === false) {
            $error = error_get_last()['message'] ?? 'unknown error';

            throw new LibraryException(sprintf('Download of %s failed: %s', $url, $error));
        }

        try {
            if (stream_copy_to_stream($remote, $file) === false) {
                throw new LibraryException(sprintf('Download of %s was interrupted', $url));
            }
        } finally {
            fclose($remote);
        }
    }

    private function parseChecksum(string $path): string
    {
        $contents = trim((string) file_get_contents($path));
        $hash = strtolower(strtok($contents, " \t*") ?: '');

        if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
            throw new LibraryException(sprintf('Unexpected checksum file contents: "%s"', $contents));
        }

        return $hash;
    }

    private function extract(string $archive, string $directory): void
    {
        $this->ensureDirectory($directory);

        if (str_ends_with($archive, '.zip') && class_exists(ZipArchive::class)) {
            $zip = new ZipArchive();
            if ($zip->open($archive) !== true || !$zip->extractTo($directory)) {
                throw new LibraryException(sprintf('Unable to extract "%s"', $archive));
            }
            $zip->close();

            return;
        }

        $pipes = [];
        $process = proc_open(['tar', '-xf', $archive, '-C', $directory], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);

        if (!is_resource($process)) {
            throw new LibraryException('Unable to run "tar"; install it (with xz support) or extract the SDK manually.');
        }

        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0) {
            throw new LibraryException(sprintf('Extraction of "%s" with tar failed: %s', $archive, trim($errors)));
        }
    }

    private function find(string $directory, string $fileName): string
    {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getFilename() === $fileName) {
                return $file->getPathname();
            }
        }

        throw new LibraryException(sprintf('The SDK archive does not contain %s', $fileName));
    }

    /**
     * The SDK root is the closest ancestor of the library that contains `manifest.json`.
     */
    private function sdkRoot(string $extracted, string $library): string
    {
        $directory = dirname($library);

        while (strlen($directory) >= strlen($extracted)) {
            if (is_file($directory . DIRECTORY_SEPARATOR . 'manifest.json')) {
                return $directory;
            }

            $parent = dirname($directory);
            if ($parent === $directory) {
                break;
            }
            $directory = $parent;
        }

        return dirname($library, 2);
    }

    /**
     * Replaces the library through a rename so that processes that have it mapped keep working.
     */
    private function replaceFile(string $source, string $target): void
    {
        $temporary = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (!copy($source, $temporary)) {
            throw new LibraryException(sprintf('Unable to copy the library to "%s"', $temporary));
        }

        @chmod($temporary, 0755);

        if (!@rename($temporary, $target)) {
            @unlink($temporary);

            throw new LibraryException(sprintf('Unable to install the library at "%s"', $target));
        }
    }

    private function copy(string $source, string $target): void
    {
        if (is_dir($source)) {
            $this->ensureDirectory($target);

            foreach (new FilesystemIterator($source, FilesystemIterator::SKIP_DOTS) as $entry) {
                /** @var SplFileInfo $entry */
                $this->copy($entry->getPathname(), $target . DIRECTORY_SEPARATOR . $entry->getFilename());
            }

            return;
        }

        if (!copy($source, $target)) {
            throw new LibraryException(sprintf('Unable to copy "%s" to "%s"', $source, $target));
        }
    }

    /**
     * @param array<string, string> $data
     */
    private function writeMarker(string $destination, array $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        file_put_contents($destination . DIRECTORY_SEPARATOR . self::MARKER_FILE, $json . "\n");
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new LibraryException(sprintf('Unable to create the directory "%s"', $directory));
        }
    }

    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'merman-php-' . bin2hex(random_bytes(6));
        $this->ensureDirectory($directory);

        return $directory;
    }

    private function remove(string $path): void
    {
        if (!file_exists($path) && !is_link($path)) {
            return;
        }

        if (is_dir($path) && !is_link($path)) {
            foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $entry) {
                /** @var SplFileInfo $entry */
                $this->remove($entry->getPathname());
            }
            @rmdir($path);

            return;
        }

        @unlink($path);
    }

    private function log(string $message): void
    {
        ($this->logger)($message);
    }
}
