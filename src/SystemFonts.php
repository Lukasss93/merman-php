<?php

declare(strict_types=1);

namespace Lukasss93\MermanPhp;

/**
 * Resolves a CSS font-family stack to font files installed on this machine, the same way an
 * SVG viewer on this machine would pick the font that paints the text.
 *
 * - With fontconfig (`fc-match`, standard on Linux and available on macOS through Homebrew) the
 *   families are resolved with the system substitution rules, so `arial` becomes Liberation Sans
 *   on most Linux distributions. A family that fontconfig only satisfies with its default
 *   fallback is treated as missing, like a browser does.
 * - Without fontconfig, the usual font directories of macOS and Windows are searched by file name.
 */
final class SystemFonts
{
    /**
     * Label font stack of Mermaid's default theme, as emitted by Merman.
     */
    public const DEFAULT_STACK = ['Recursive Variable', 'arial', 'sans-serif'];

    private const GENERIC_FAMILIES = ['sans-serif', 'serif', 'monospace', 'system-ui', 'cursive', 'fantasy'];

    /**
     * Well-known file names (without extension) of common families on macOS and Windows.
     */
    private const KNOWN_FILES = [
        'arial' => ['regular' => ['Arial', 'arial'], 'bold' => ['Arial Bold', 'arialbd']],
        'helvetica' => ['regular' => ['Helvetica'], 'bold' => []],
        'verdana' => ['regular' => ['Verdana', 'verdana'], 'bold' => ['Verdana Bold', 'verdanab']],
        'trebuchet ms' => ['regular' => ['Trebuchet MS', 'trebuc'], 'bold' => ['Trebuchet MS Bold', 'trebucbd']],
        'segoe ui' => ['regular' => ['segoeui'], 'bold' => ['segoeuib']],
        'tahoma' => ['regular' => ['Tahoma', 'tahoma'], 'bold' => ['Tahoma Bold', 'tahomabd']],
        'georgia' => ['regular' => ['Georgia', 'georgia'], 'bold' => ['Georgia Bold', 'georgiab']],
        'times new roman' => ['regular' => ['Times New Roman', 'times'], 'bold' => ['Times New Roman Bold', 'timesbd']],
        'courier new' => ['regular' => ['Courier New', 'cour'], 'bold' => ['Courier New Bold', 'courbd']],
        'sans-serif' => ['regular' => ['Helvetica', 'Arial', 'arial'], 'bold' => ['Arial Bold', 'arialbd']],
        'serif' => ['regular' => ['Times', 'Times New Roman', 'times'], 'bold' => ['Times New Roman Bold', 'timesbd']],
        'monospace' => ['regular' => ['Menlo', 'Courier New', 'cour'], 'bold' => ['Courier New Bold', 'courbd']],
        'system-ui' => ['regular' => ['SFNS', 'segoeui'], 'bold' => ['segoeuib']],
    ];

    /**
     * Fonts covering a language on macOS and Windows, by file name.
     */
    private const LANGUAGE_FILES = [
        'zh' => ['PingFang.ttc', 'Hiragino Sans GB.ttc', 'msyh.ttc', 'simsun.ttc'],
        'ja' => ['ヒラギノ角ゴシック W3.ttc', 'Hiragino Sans GB.ttc', 'YuGothR.ttc', 'meiryo.ttc', 'msgothic.ttc'],
        'ko' => ['AppleSDGothicNeo.ttc', 'malgun.ttf', 'gulim.ttc'],
        'ar' => ['GeezaPro.ttc', 'arial.ttf'],
        'he' => ['ArialHB.ttc', 'arial.ttf'],
        'hi' => ['Kohinoor.ttc', 'nirmala.ttf', 'mangal.ttf'],
        'th' => ['Thonburi.ttc', 'leelawad.ttf', 'tahoma.ttf'],
        'ru' => ['Arial.ttf', 'arial.ttf'],
        'el' => ['Arial.ttf', 'arial.ttf'],
    ];

    /** @var array<string, string|null> */
    private static array $fontconfigCache = [];

    /**
     * Fonts of the first family of the stack installed on this machine: its regular face, its
     * bold face when available, then the regular face of the generic `sans-serif` family as a
     * fallback for glyphs the first family lacks.
     *
     * @param list<string>|string $stack Family names or a CSS `font-family` value
     *
     * @return list<Font> Empty when nothing could be resolved
     */
    public static function resolve(array|string $stack = self::DEFAULT_STACK): array
    {
        $families = is_string($stack) ? self::parseStack($stack) : array_values($stack);
        $paths = [];

        foreach ($families as $family) {
            $regular = self::find($family, false);
            if ($regular === null) {
                continue;
            }

            $paths[] = $regular;
            $bold = self::find($family, true);
            if ($bold !== null) {
                $paths[] = $bold;
            }
            break;
        }

        $fallback = self::find('sans-serif', false);
        if ($fallback !== null) {
            $paths[] = $fallback;
        }

        $fonts = [];
        foreach (array_unique($paths) as $path) {
            if (is_file($path) && is_readable($path)) {
                $fonts[] = Font::fromFile($path);
            }
        }

        return $fonts;
    }

    /**
     * Path of the font file that renders a family on this machine, or null when it is missing.
     */
    public static function find(string $family, bool $bold = false): ?string
    {
        $family = trim($family, " \t\n\r\"'");
        if ($family === '') {
            return null;
        }

        return self::hasFontconfig()
            ? self::findWithFontconfig($family, $bold)
            : self::findInDirectories($family, $bold);
    }

    /**
     * Installed sans-serif font covering a language (ISO 639-1 code such as `ja`, `zh`, `ko`),
     * useful as a fallback for labels the primary font cannot shape.
     */
    public static function forLanguage(string $language): ?Font
    {
        $language = strtolower(trim($language));
        if (preg_match('/^[a-z]{2,3}(-[a-z0-9]+)?$/', $language) !== 1) {
            return null;
        }

        $path = null;
        if (self::hasFontconfig()) {
            // Fontconfig only knows regional Chinese variants.
            $fcLanguage = $language === 'zh' ? 'zh-cn' : $language;
            $path = self::fontconfig('sans-serif:lang=' . $fcLanguage, false, raw: true);
        } else {
            foreach (self::directories() as $directory) {
                foreach (self::LANGUAGE_FILES[explode('-', $language)[0]] ?? [] as $file) {
                    if (is_file($directory . DIRECTORY_SEPARATOR . $file)) {
                        $path = $directory . DIRECTORY_SEPARATOR . $file;
                        break 2;
                    }
                }
            }
        }

        return $path !== null && is_readable($path) ? Font::fromFile($path) : null;
    }

    /**
     * Splits a CSS `font-family` value into family names.
     *
     * @return list<string>
     */
    public static function parseStack(string $css): array
    {
        $families = [];

        foreach (explode(',', $css) as $family) {
            $name = trim(trim($family), '"\'');
            if ($name !== '') {
                $families[] = $name;
            }
        }

        return $families;
    }

    /**
     * Extracts the label font stack from Merman SVG output.
     */
    public static function stackFromSvg(string $svg): ?string
    {
        foreach (['\.label', 'svg', '#[\w-]+'] as $selector) {
            if (preg_match('/' . $selector . '\s*\{[^}]*?font-family:\s*([^;}]+)/', $svg, $match) === 1) {
                return trim(html_entity_decode($match[1], ENT_QUOTES | ENT_XML1));
            }
        }

        return null;
    }

    private static function hasFontconfig(): bool
    {
        return self::fontconfig('sans-serif', false) !== null;
    }

    private static function findWithFontconfig(string $family, bool $bold): ?string
    {
        $file = self::fontconfig($family, $bold);
        if ($file === null) {
            return null;
        }

        if (in_array(strtolower($family), self::GENERIC_FAMILIES, true)) {
            return $file;
        }

        // fc-match always answers; a family resolved to the default fallback is not installed.
        return $file !== self::fontconfig('merman-php-missing-family', $bold) ? $file : null;
    }

    private static function fontconfig(string $family, bool $bold, bool $raw = false): ?string
    {
        // Fontconfig pattern syntax: "-" introduces a size, ":" and "," separate elements.
        $pattern = $raw
            ? $family
            : str_replace(['\\', '-', ':', ','], ['\\\\', '\\-', '\\:', '\\,'], $family) . ($bold ? ':weight=bold' : ':weight=regular');

        if (array_key_exists($pattern, self::$fontconfigCache)) {
            return self::$fontconfigCache[$pattern];
        }

        $file = null;
        if (function_exists('proc_open')) {
            $pipes = [];
            $process = @proc_open(['fc-match', '-f', '%{file}', $pattern], [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ], $pipes);

            if (is_resource($process)) {
                $output = trim((string) stream_get_contents($pipes[1]));
                fclose($pipes[1]);
                fclose($pipes[2]);

                if (proc_close($process) === 0 && $output !== '' && is_file($output)) {
                    $file = $output;
                }
            }
        }

        return self::$fontconfigCache[$pattern] = $file;
    }

    private static function findInDirectories(string $family, bool $bold): ?string
    {
        $key = strtolower($family);
        $known = self::KNOWN_FILES[$key] ?? null;
        $candidates = $known !== null
            ? $known[$bold ? 'bold' : 'regular']
            : ($bold ? [$family . ' Bold'] : [$family, str_replace(' ', '', $key)]);

        foreach (self::directories() as $directory) {
            foreach ($candidates as $name) {
                foreach (['ttf', 'ttc', 'otf', 'TTF'] as $extension) {
                    $path = $directory . DIRECTORY_SEPARATOR . $name . '.' . $extension;
                    if (is_file($path)) {
                        return $path;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function directories(): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $windows = getenv('WINDIR') ?: 'C:\\Windows';
            $local = getenv('LOCALAPPDATA');

            return array_values(array_filter([
                $windows . '\\Fonts',
                $local ? $local . '\\Microsoft\\Windows\\Fonts' : null,
            ], 'is_dir'));
        }

        $home = getenv('HOME') ?: '';

        return array_values(array_filter([
            '/System/Library/Fonts/Supplemental',
            '/System/Library/Fonts',
            '/Library/Fonts',
            $home !== '' ? $home . '/Library/Fonts' : null,
            '/usr/share/fonts/truetype/msttcorefonts',
            '/usr/share/fonts/TTF',
            $home !== '' ? $home . '/.fonts' : null,
        ], static fn (?string $dir): bool => $dir !== null && is_dir($dir)));
    }
}
