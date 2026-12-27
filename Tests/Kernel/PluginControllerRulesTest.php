<?php

declare(strict_types=1);

namespace Tests\Kernel;

use PHPUnit\Framework\TestCase;

/**
 * A bundled plugin's controllers (`Http/`), services (`Service/`) and commands (`Console/`, and the bundled console plugins' `Console/`) hand the
 * kernel a `Response` (or an exit code) and leave the rest to the page lifecycle and the console.
 * This refuses, in that code: `header()` and `error_log()` (also written `\header()`), `exit` and `die`, the variables `$_SERVER`, `$_GET`,
 * `$_POST`, `$_SESSION`, `$_REQUEST`, `$_COOKIE`, `$_FILES`, `$_ENV` and `$GLOBALS`, the text `php://input` in any string (a heredoc too), and
 * `Idno::site()` and `Idno::container()`. Catches a plugin controller that calls `header()` or `exit` and so skips the lifecycle's events,
 * form token and headers (and cuts off the response of a kernel test or the queue worker), or one that reads the session or the raw request
 * instead of the `Request` it was given. Only the plugins the repository ships are scanned, not one a developer dropped into the folder.
 */
final class PluginControllerRulesTest extends TestCase
{
    private const DIRECTORIES = ['Http', 'Service', 'Console'];

    /** Variables that may not be read */
    private const VARIABLES = ['$_SERVER', '$_GET', '$_POST', '$_SESSION', '$_REQUEST', '$_COOKIE', '$_FILES', '$_ENV', '$GLOBALS'];

    /** Functions that may not be called */
    private const FUNCTIONS = ['header', 'error_log'];

    /**
     * The plugins the repository ships in a folder (`IdnoPlugins`, `ConsolePlugins`): its `!<folder>/<Name>` lines of .gitignore.
     *
     * @return list<string> The plugin folder names, in the order of the .gitignore.
     */
    private static function bundled(string $folder): array
    {
        preg_match_all('#^!' . $folder . '/(\w+)\s*$#m', (string) file_get_contents(dirname(__DIR__, 2) . '/.gitignore'), $found);

        return $found[1];
    }

    /**
     * @return array<string, array{0: string}> Each PHP file of a bundled plugin's checked folders, by its path in the repository.
     */
    public static function files(): array
    {
        $files = [];
        $project = dirname(__DIR__, 2);
        foreach (['IdnoPlugins' => self::DIRECTORIES, 'ConsolePlugins' => ['Console']] as $folder => $directories) {
            foreach (self::bundled($folder) as $plugin) {
                foreach ($directories as $directory) {
                    $path = $project . '/' . $folder . '/' . $plugin . '/' . $directory;
                    if (!is_dir($path)) {
                        continue;
                    }
                    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
                    foreach ($iterator as $file) {
                        if ($file->isFile() && $file->getExtension() === 'php') {
                            $files[substr($file->getPathname(), strlen($project) + 1)] = [$file->getPathname()];
                        }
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
     * A bundled plugin's controller or service file does not end the request, send headers or read the globals.
     *
     * @dataProvider files
     */
    public function testNoControllerOrServiceEndsTheRequestSendsHeadersOrReadsTheGlobals(string $file): void
    {
        $this->assertSame([], self::violations((string) file_get_contents($file)));
    }

    /** A fully qualified `\header()`, an `error_log()`, a heredoc reading `php://input` and `$GLOBALS` in a plugin controller are reported, not missed. */
    public function testTheScanReportsTheSpellingsAControllerCouldUse(): void
    {
        $source = "<?php\nfinal class C { public function a() {\n\\header('X: y');\nerror_log('x');\n\$g = \$GLOBALS['a'];\n\$b = <<<TXT\nphp://input\nTXT;\n\\Idno\\Core\\Idno::site();\ndie;\n} }\n";

        $this->assertSame(['3: header()', '4: error_log()', '5: $GLOBALS', '7: php://input', '9: Idno::site()', '10: die'], self::violations($source));
    }

    /**
     * Finds the calls and variables a controller must not use.
     *
     * @return list<string> What was found, each as `line: what`; empty when the source is clean.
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
            $name = strtolower(ltrim($token[1], '\\'));
            $isName = in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true);
            $isCall = $text($i + 1) === '(' && !in_array($previous, ['->', '?->', '::', 'function', 'new'], true);
            if ($token[0] === T_EXIT) {
                $found[] = $line . ': ' . $token[1];
            } elseif ($isName && $isCall && in_array($name, self::FUNCTIONS, true)) {
                $found[] = $line . ': ' . $name . '()';
            } elseif ($token[0] === T_VARIABLE && in_array($token[1], self::VARIABLES, true)) {
                $found[] = $line . ': ' . $token[1];
            } elseif (in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) && stripos($token[1], 'php://input') !== false) {
                $found[] = $line . ': php://input';
            } elseif ($token[0] === T_STRING && in_array(strtolower($token[1]), ['site', 'container'], true) && $previous === '::' && $text($i + 1) === '(' && preg_match('/(^|\\\\)Idno$/', $text($i - 2)) === 1) {
                $found[] = $line . ': Idno::' . $token[1] . '()';
            }
        }

        return $found;
    }
}
