<?php

declare(strict_types=1);

namespace Tests\Kernel;

use PHPUnit\Framework\TestCase;

/**
 * Command-line scripts refuse to run under a web SAPI: if a web server is misconfigured and
 * executes one, it answers 404 with an empty body before loading anything. The routers for
 * PHP's built-in web server refuse to run anywhere else.
 */
final class SapiGuardTest extends TestCase
{
    private ?string $cacheDir = null;

    /** Removes the cache directory a script run created. */
    protected function tearDown(): void
    {
        if ($this->cacheDir !== null && is_dir($this->cacheDir)) {
            exec('rm -rf ' . escapeshellarg($this->cacheDir));
        }
        $this->cacheDir = null;
    }

    /** The path of the `php-cgi` binary, or null when it is not installed. */
    private static function phpCgi(): ?string
    {
        $candidates = [dirname(PHP_BINARY) . '/php-cgi', trim((string) shell_exec('command -v php-cgi 2>/dev/null'))];
        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Runs a script under the given binary with a fresh, not-yet-created cache directory.
     *
     * @return array{0: string, 1: bool} the output (headers and body) and whether the cache directory was created
     */
    private function runScript(string $binary, string $script, bool $asAWebRequest = false): array
    {
        $this->cacheDir = sys_get_temp_dir() . '/idno-test-sapi-' . bin2hex(random_bytes(6));
        // A web server runs php-cgi with these set; a shell does not
        $request = $asAWebRequest
            ? 'REQUEST_METHOD=GET GATEWAY_INTERFACE=CGI/1.1 REDIRECT_STATUS=200 SCRIPT_FILENAME=' . escapeshellarg(dirname(__DIR__, 2) . '/' . $script) . ' '
            : '';
        $command = $request . 'IDNO_CACHE_DIR=' . escapeshellarg($this->cacheDir) . ' '
            // (display_startup_errors off: a warning about the binary's own configuration, such as JIT with a debugger loaded, is not the script's output)
            . escapeshellarg($binary) . ' -d error_reporting=22527 -d display_errors=1 -d display_startup_errors=0 '
            . escapeshellarg(dirname(__DIR__, 2) . '/' . $script) . ' 2>&1';
        $output = (string) shell_exec($command);

        return [$output, is_dir($this->cacheDir)];
    }

    /** The directories whose PHP scripts (files that declare no class) are found by scripts(). */
    private const SCRIPT_DIRECTORIES = ['Tests/Kernel', 'Tests/rig', 'Tests/Storage', 'Tests/Support', 'Tests/Unit/Upgrade/Mongo', 'IdnoPlugins/LegacyPages/Tests'];

    /**
     * The PHP scripts (files that declare no class, interface or trait) in SCRIPT_DIRECTORIES, from
     * the filesystem, so a new helper cannot be missed: those guarded for PHP's built-in web server
     * (`PHP_SAPI !== 'cli-server'`) are routers, every other one is a command-line script (and
     * fails testCommandLineScriptExitsBeforeBootingUnderCgi if it has no guard).
     *
     * @return array{cli: list<string>, server: list<string>} paths relative to the project root
     */
    private static function scripts(): array
    {
        $root = dirname(__DIR__, 2);
        $found = ['cli' => [], 'server' => []];
        foreach (self::SCRIPT_DIRECTORIES as $directory) {
            foreach (glob($root . '/' . $directory . '/*.php') ?: [] as $file) {
                $source = (string) file_get_contents($file);
                if (preg_match('/^\s*(final\s+|abstract\s+|readonly\s+)*(class|interface|trait|enum)\s/m', $source)) {
                    continue;
                }
                $found[str_contains($source, "PHP_SAPI !== 'cli-server'") ? 'server' : 'cli'][] = $directory . '/' . basename($file);
            }
        }

        return $found;
    }

    /**
     * The command-line scripts that must refuse to run under a web SAPI, each by its path.
     *
     * @return array<string, array{0: string}> each case by the script or variable, with it as the test's argument
     */
    public static function commandLineScripts(): array
    {
        $scripts = [
            'bin/console' => ['bin/console'],
            'idno.php' => ['idno.php'],
            'known.php' => ['known.php'],
            '_bootstrap.php' => ['Tests/_bootstrap.php'],
        ];
        foreach (self::scripts()['cli'] as $script) {
            $scripts[$script] = [$script];
        }

        return $scripts;
    }

    /**
     * The derived lists hold the helpers known today (a guard against a broken scan that finds
     * nothing), and every boot_*.php helper is in one of them.
     */
    public function testTheScriptListsAreDerivedFromTheFilesystem(): void
    {
        $scripts = self::scripts();
        foreach (['Tests/Kernel/boot_routes.php', 'Tests/Kernel/boot_cache_dir.php', 'Tests/Kernel/boot_db_backend.php', 'Tests/Storage/sqlite_writer.php'] as $script) {
            $this->assertContains($script, $scripts['cli']);
        }
        foreach (['Tests/rig/router.php', 'Tests/Kernel/boot_db_unreachable.php', 'Tests/Support/fake-object-store-router.php'] as $script) {
            $this->assertContains($script, $scripts['server']);
        }
        $this->assertNotContains('Tests/Kernel/SapiGuardTest.php', [...$scripts['cli'], ...$scripts['server']], 'test classes are not scripts');
        foreach (glob(dirname(__DIR__, 2) . '/Tests/Kernel/boot_*.php') ?: [] as $file) {
            $this->assertContains('Tests/Kernel/' . basename($file), [...$scripts['cli'], ...$scripts['server']]);
        }
    }

    /**
     * Under the CGI SAPI a command-line script answers 404 with an empty body and creates no cache directory.
     *
     * @dataProvider commandLineScripts
     */
    public function testCommandLineScriptExitsBeforeBootingUnderCgi(string $script): void
    {
        $cgi = self::phpCgi();
        if ($cgi === null) {
            $this->markTestSkipped('php-cgi is not installed, so a web SAPI cannot be simulated.');
        }

        [$output, $cacheCreated] = $this->runScript($cgi, $script, true);

        [$headers, $body] = array_pad(explode("\r\n\r\n", $output, 2), 2, '');
        $this->assertStringContainsString('Status: 404', $headers, $output);
        $this->assertSame('', $body, 'the body must be empty');
        $this->assertFalse($cacheCreated, 'the kernel must not have booted');
    }

    /**
     * Catches: on a host whose `php` is the CGI binary, `idno.php service-event-queue` (or any command run from a
     * shell or cron) exiting at once with nothing done, so the queue worker never delivers anything.
     *
     * @dataProvider consoleEntryPoints
     */
    public function testTheConsoleRunsUnderTheCgiBinaryFromAShell(string $script): void
    {
        $cgi = self::phpCgi();
        if ($cgi === null) {
            $this->markTestSkipped('php-cgi is not installed, so the CGI binary cannot be run from a shell.');
        }
        $output = (string) shell_exec(
            'cd ' . escapeshellarg(dirname(__DIR__, 2)) . ' && env -u REQUEST_METHOD -u GATEWAY_INTERFACE '
            . escapeshellarg($cgi) . ' -q -d error_reporting=22527 -d display_errors=0 ' . escapeshellarg($script) . ' list 2>/dev/null'
        );

        // The console started (php-cgi before PHP 8.5 passes no arguments, and the console then lists its commands too)
        $this->assertStringContainsString('Idno Console', $output);
    }

    /**
     * Catches: a FastCGI server that forwards neither REQUEST_METHOD nor GATEWAY_INTERFACE (a hand-written nginx location without `include fastcgi_params`)
     * running the console for a web request: any other sign of a web server refuses it.
     *
     * @dataProvider webServerVariables
     */
    public function testTheConsoleIsRefusedUnderTheCgiBinaryWhenAnyOtherSignOfAWebServerIsSet(string $variable): void
    {
        $cgi = self::phpCgi();
        if ($cgi === null) {
            $this->markTestSkipped('php-cgi is not installed, so the CGI binary cannot be run.');
        }
        foreach (['bin/console', 'idno.php', 'known.php'] as $script) {
            $output = (string) shell_exec(
                'cd ' . escapeshellarg(dirname(__DIR__, 2)) . ' && env -u REQUEST_METHOD -u GATEWAY_INTERFACE ' . $variable . '=x '
                . escapeshellarg($cgi) . ' -q -d error_reporting=22527 -d display_errors=0 ' . escapeshellarg($script) . ' list 2>/dev/null'
            );

            $this->assertStringNotContainsString('Idno Console', $output, $script . ' with only ' . $variable . ' set');
        }
    }

    /**
     * Variables a web server sets, each by name.
     *
     * @return array<string, array{0: string}> each case by the script or variable, with it as the test's argument
     */
    public static function webServerVariables(): array
    {
        $names = ['FCGI_ROLE', 'HTTP_HOST', 'SERVER_SOFTWARE', 'SERVER_NAME', 'REQUEST_URI', 'REMOTE_ADDR', 'SERVER_PROTOCOL', 'QUERY_STRING'];

        return array_combine($names, array_map(static fn (string $name): array => [$name], $names));
    }

    /**
     * The console entry points, each by its path.
     *
     * @return array<string, array{0: string}> each case by the script or variable, with it as the test's argument
     */
    public static function consoleEntryPoints(): array
    {
        return ['bin/console' => ['bin/console'], 'idno.php' => ['idno.php'], 'known.php' => ['known.php']];
    }

    /**
     * The scripts for PHP's built-in web server (routers), each by its path.
     *
     * @return array<string, array{0: string}> each case by the script or variable, with it as the test's argument
     */
    public static function builtInServerScripts(): array
    {
        $scripts = ['Tests/build/router.php' => ['Tests/build/router.php']];
        foreach (self::scripts()['server'] as $script) {
            $scripts[$script] = [$script];
        }

        return $scripts;
    }

    /**
     * A router for the built-in server prints nothing under the command line and answers 404 under the CGI SAPI.
     *
     * @dataProvider builtInServerScripts
     */
    public function testBuiltInServerScriptRunsOnlyUnderTheBuiltInServer(string $script): void
    {
        [$output, $cacheCreated] = $this->runScript(PHP_BINARY, $script);
        $this->assertSame('', $output, 'under the CLI it must print nothing');
        $this->assertFalse($cacheCreated);

        $cgi = self::phpCgi();
        if ($cgi === null) {
            $this->markTestSkipped('php-cgi is not installed, so a web SAPI cannot be simulated.');
        }
        [$output, $cacheCreated] = $this->runScript($cgi, $script, true);
        [$headers, $body] = array_pad(explode("\r\n\r\n", $output, 2), 2, '');
        $this->assertStringContainsString('Status: 404', $headers, $output);
        $this->assertSame('', $body);
        $this->assertFalse($cacheCreated);
    }
}
