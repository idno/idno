<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Kernel;
use PHPUnit\Framework\TestCase;

/** What booting the kernel without the legacy application does: its services, the error and exception handlers it leaves alone, and the cache directory it names and compiles into (the build number, a fingerprint of the code, a fallback without a version file). */
final class KernelBootTest extends TestCase
{
    private ?Kernel $kernel = null;

    /** @var array<string, int> */
    private array $mtimesToRestore = [];

    /** Puts back the modified times the test changed, and shuts the kernel down. */
    protected function tearDown(): void
    {
        foreach ($this->mtimesToRestore as $file => $mtime) {
            touch($file, $mtime);
        }
        $this->mtimesToRestore = [];
        $this->kernel?->shutdown();
        $this->kernel = null;
    }

    /** Boots a test kernel without the legacy application and returns it. */
    private function boot(): Kernel
    {
        $this->kernel = new Kernel('test', true, bootLegacy: false);
        $this->kernel->boot();
        return $this->kernel;
    }

    public function testKernelBootsWithoutLegacy(): void
    {
        $this->assertTrue($this->boot()->getContainer()->has('router'));
    }

    public function testSymfonySessionIsDisabled(): void
    {
        $this->assertFalse($this->boot()->getContainer()->has('session.factory'));
    }

    public function testProjectDirIsRepositoryRoot(): void
    {
        $this->assertFileExists($this->boot()->getProjectDir() . '/version.idno');
    }

    /**
     * Boots the kernel in a clean PHP process, with or without handlers set beforehand, and reads back whether the handlers were left alone.
     *
     * @param string $scenario `none` to set no handlers first, `custom` to set an error and an exception handler first.
     *
     * @return array{error_unchanged: bool, exception_unchanged: bool} Whether the error handler and the exception handler are what they were before the boot.
     */
    private function bootInCleanProcess(string $scenario): array
    {
        $cacheDir = sys_get_temp_dir() . '/idno-test-handlers-' . bin2hex(random_bytes(6));
        $command = escapeshellarg(PHP_BINARY) . ' -d error_reporting=22527 '
            . escapeshellarg(__DIR__ . '/boot_handlers.php') . ' ' . escapeshellarg($scenario) . ' 2>&1';
        $output = [];
        $code = 0;
        exec('IDNO_CACHE_DIR=' . escapeshellarg($cacheDir) . ' ' . $command, $output, $code);
        $this->removeDir($cacheDir);

        $decoded = json_decode(implode("\n", $output), true);
        $this->assertIsArray($decoded, 'Subprocess output was not JSON: ' . implode("\n", $output));
        $this->assertSame(0, $code);

        return $decoded;
    }

    /** Deletes the directory with everything in it, if it exists. */
    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $file) {
            $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($dir);
    }

    public function testBootInstallsNoHandlersWhenNoneWereSet(): void
    {
        $this->assertSame(
            ['error_unchanged' => true, 'exception_unchanged' => true],
            $this->bootInCleanProcess('none')
        );
    }

    public function testBootLeavesExistingHandlersInPlace(): void
    {
        $this->assertSame(
            ['error_unchanged' => true, 'exception_unchanged' => true],
            $this->bootInCleanProcess('custom')
        );
    }

    public function testLegacyBootLeavesTheLegacyErrorHandlerInPlace(): void
    {
        $cacheDir = sys_get_temp_dir() . '/idno-test-legacy-handlers-' . bin2hex(random_bytes(6));
        $command = escapeshellarg(PHP_BINARY) . ' -d error_reporting=22527 -d display_errors=stderr '
            . escapeshellarg(__DIR__ . '/boot_legacy_handlers.php');
        $env = ['IDNO_CACHE_DIR' => $cacheDir, 'PATH' => (string) getenv('PATH')];
        foreach (['IDNO_DOMAIN', 'IDNO_PORT'] as $name) {
            if (getenv($name) !== false) {
                $env[$name] = (string) getenv($name);
            }
        }
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), $env);
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        $this->removeDir($cacheDir);

        $this->assertSame(0, $code, "Subprocess failed:\n$stdout\n$stderr");
        $this->assertSame(['legacy_owns_error_handler' => true], json_decode($stdout, true), "Subprocess output:\n$stdout\n$stderr");
    }

    public function testCacheDirIncludesTheBuildNumber(): void
    {
        $this->kernel = new Kernel('test', true, bootLegacy: false);
        $build = parse_ini_file($this->kernel->getProjectDir() . '/version.idno')['build'];

        $this->assertStringContainsString('/test/' . $build . '-', $this->kernel->getCacheDir());
    }

    public function testCacheDirEndsWithBuildAndFingerprint(): void
    {
        $kernel = new Kernel('test', true, bootLegacy: false);
        $build = parse_ini_file($kernel->getProjectDir() . '/version.idno')['build'];

        $this->assertSame(1, preg_match('/^' . preg_quote((string) $build, '/') . '-[0-9a-f]{12}$/', basename($kernel->getCacheDir())));
    }

    public function testCacheDirIsMemoisedPerInstance(): void
    {
        $projectDir = sys_get_temp_dir() . '/idno-test-memo-' . bin2hex(random_bytes(6));
        mkdir($projectDir . '/config', 0777, true);
        $input = $projectDir . '/config/services.php';
        file_put_contents($input, '<?php return 1;');
        touch($input, 1_700_000_000);
        $previous = $_SERVER['IDNO_CACHE_DIR'] ?? null;
        $_SERVER['IDNO_CACHE_DIR'] = $projectDir . '/cache';
        try {
            $make = static fn (): Kernel => new class ('test', true, false, $projectDir) extends Kernel {
                /** Takes the same arguments as the kernel and a project directory to report. */
                public function __construct(string $environment, bool $debug, bool $bootLegacy, private readonly string $dir)
                {
                    parent::__construct($environment, $debug, $bootLegacy);
                }

                /** The project directory this kernel was given, in place of the repository's. */
                public function getProjectDir(): string
                {
                    return $this->dir;
                }
            };

            $kernel = $make();
            $first = $kernel->getCacheDir();

            // CodeFingerprint stats files directly; clearstatcache() here makes sure the
            // difference below comes from the kernel's memoisation, not from stale stat data.
            touch($input, 1_700_000_999);
            clearstatcache();

            $this->assertSame($first, $kernel->getCacheDir());
            $this->assertNotSame($first, $make()->getCacheDir());
        } finally {
            if ($previous === null) {
                unset($_SERVER['IDNO_CACHE_DIR']);
            } else {
                $_SERVER['IDNO_CACHE_DIR'] = $previous;
            }
            $this->removeDir($projectDir);
        }
    }

    public function testEditingAScannedFileChangesTheCompiledContainerDirectory(): void
    {
        $file = dirname(__DIR__, 2) . '/Idno/Kernel/CacheDirResolver.php';
        $original = filemtime($file);
        $this->assertNotFalse($original);
        $this->mtimesToRestore[$file] = $original;

        $first = $this->cacheDirInCleanProcess();
        touch($file, $original + 100);
        clearstatcache();
        $second = $this->cacheDirInCleanProcess();

        $this->assertNotSame($first, $second);
        $this->assertSame(1, preg_match('/-[0-9a-f]{12}$/', $first));
        $this->assertSame(1, preg_match('/-[0-9a-f]{12}$/', $second));
    }

    /** Boots the kernel in a clean PHP process and returns the cache directory it names. */
    private function cacheDirInCleanProcess(): string
    {
        $base = sys_get_temp_dir() . '/idno-test-fp-' . bin2hex(random_bytes(6));
        $command = 'IDNO_CACHE_DIR=' . escapeshellarg($base) . ' ' . escapeshellarg(PHP_BINARY) . ' -d error_reporting=22527 '
            . escapeshellarg(__DIR__ . '/boot_cache_dir.php') . ' 2>&1';
        $output = [];
        $code = 0;
        exec($command, $output, $code);
        $this->removeDir($base);

        $this->assertSame(0, $code, 'Subprocess failed: ' . implode("\n", $output));
        $decoded = json_decode(implode("\n", $output), true);
        $this->assertIsArray($decoded, 'Subprocess output was not JSON: ' . implode("\n", $output));
        $this->assertTrue($decoded['booted']);

        return $decoded['cache_dir'];
    }

    public function testCacheDirFallsBackToDevWithoutAVersionFile(): void
    {
        $projectDir = sys_get_temp_dir() . '/idno-test-noversion-' . bin2hex(random_bytes(6));
        mkdir($projectDir);
        $previous = $_SERVER['IDNO_CACHE_DIR'] ?? null;
        $_SERVER['IDNO_CACHE_DIR'] = $projectDir . '/cache';
        try {
            $kernel = new class ('test', true, false, $projectDir) extends Kernel {
                /** Takes the same arguments as the kernel and a project directory to report. */
                public function __construct(string $environment, bool $debug, bool $bootLegacy, private readonly string $dir)
                {
                    parent::__construct($environment, $debug, $bootLegacy);
                }

                /** The project directory this kernel was given, in place of the repository's. */
                public function getProjectDir(): string
                {
                    return $this->dir;
                }
            };

            $this->assertSame($projectDir . '/cache/test', dirname($kernel->getCacheDir()));
            $this->assertSame(1, preg_match('/^dev-[0-9a-f]{12}$/', basename($kernel->getCacheDir())));
        } finally {
            if ($previous === null) {
                unset($_SERVER['IDNO_CACHE_DIR']);
            } else {
                $_SERVER['IDNO_CACHE_DIR'] = $previous;
            }
            $this->removeDir($projectDir);
        }
    }

    public function testCompiledContainerContainsNoSecrets(): void
    {
        $kernel = $this->boot();
        $dump = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($kernel->getCacheDir(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $dump .= file_get_contents($file->getPathname());
            }
        }
        $this->assertStringNotContainsString('site_secret', $dump);
        $this->assertStringNotContainsString('dbpass', $dump);
    }
}
