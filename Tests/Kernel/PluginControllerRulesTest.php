<?php

declare(strict_types=1);

namespace Tests\Kernel;

use PHPUnit\Framework\TestCase;

/**
 * A bundled plugin's controllers (`Http/`) and services (`Service/`) hand the kernel a `Response` and leave the rest to the page lifecycle:
 * they send no header and end no request themselves, read no superglobal and no `php://input`, and look nothing up through `Idno::site()`.
 * Catches a plugin controller that calls `header()` or `exit` and so skips the lifecycle's events, form token and headers (and cuts off the
 * response of a kernel test or the queue worker), or one that reads the session or the raw request instead of the `Request` it was given.
 */
final class PluginControllerRulesTest extends TestCase
{
    private const DIRECTORIES = ['Http', 'Service'];

    /** Variables that may not be read */
    private const VARIABLES = ['$_SERVER', '$_GET', '$_POST', '$_SESSION', '$_REQUEST', '$_COOKIE', '$_FILES'];

    /**
     * @return array<string, array{0: string}>
     */
    public static function files(): array
    {
        $files = [];
        $root = dirname(__DIR__, 2) . '/IdnoPlugins';
        foreach (self::DIRECTORIES as $directory) {
            foreach (glob($root . '/*/' . $directory) ?: [] as $path) {
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
                foreach ($iterator as $file) {
                    if ($file->isFile() && $file->getExtension() === 'php') {
                        $files[substr($file->getPathname(), strlen($root) + 1)] = [$file->getPathname()];
                    }
                }
            }
        }
        ksort($files);

        return $files;
    }

    public function testTheBundledPluginsHaveControllersAndServicesToCheck(): void
    {
        $this->assertNotEmpty(self::files(), 'a scan that finds no file passes for nothing');
    }

    /**
     * @dataProvider files
     */
    public function testNoControllerOrServiceEndsTheRequestSendsHeadersOrReadsTheGlobals(string $file): void
    {
        $this->assertSame([], self::violations((string) file_get_contents($file)));
    }

    /**
     * @return list<string> each as `line: what`
     */
    private static function violations(string $source): array
    {
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn ($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        $text = static fn (int $i): string => is_array($tokens[$i] ?? null) ? $tokens[$i][1] : (string) ($tokens[$i] ?? '');
        $found = [];
        foreach ($tokens as $i => $token) {
            if (!is_array($token)) {
                continue;
            }
            $line = $token[2];
            $previous = $text($i - 1);
            $isCall = $text($i + 1) === '(' && !in_array($previous, ['->', '?->', '::', 'function', 'new'], true);
            if ($token[0] === T_EXIT) {
                $found[] = $line . ': ' . $token[1];
            } elseif ($token[0] === T_STRING && strtolower($token[1]) === 'header' && $isCall) {
                $found[] = $line . ': header()';
            } elseif ($token[0] === T_VARIABLE && in_array($token[1], self::VARIABLES, true)) {
                $found[] = $line . ': ' . $token[1];
            } elseif ($token[0] === T_CONSTANT_ENCAPSED_STRING && stripos($token[1], 'php://input') !== false) {
                $found[] = $line . ': php://input';
            } elseif ($token[0] === T_STRING && in_array(strtolower($token[1]), ['site', 'container'], true) && $previous === '::' && $text($i + 1) === '(' && preg_match('/(^|\\\\)Idno$/', $text($i - 2)) === 1) {
                $found[] = $line . ': Idno::' . $token[1] . '()';
            }
        }

        return $found;
    }
}
