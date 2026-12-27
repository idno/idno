<?php

declare(strict_types=1);

namespace Tests\Unit\Kernel;

use Idno\Kernel\InstalledPlugin;
use Idno\Kernel\PluginAutoloader;
use Idno\Kernel\PluginCodeCheck;
use PHPUnit\Framework\TestCase;

/**
 * Whether a plugin's controllers, services and commands load before the container is built from them: a plugin whose code does not load is left
 * out with a reason, instead of failing the build of the whole site.
 */
final class PluginCodeCheckTest extends TestCase
{
    private string $root = '';

    /** Makes a scratch directory for the plugins. */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/idno-codecheck-' . bin2hex(random_bytes(6));
        mkdir($this->root);
    }

    /** Removes the scratch directory and everything in it. */
    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /**
     * A plugin outside the checkout, with a name of its own (classes stay declared for the rest of the process), whose files are given as
     * path => code (`NAME` in the code is replaced by the plugin's name).
     *
     * @param array<string, string> $files The plugin's files: path below the plugin folder => code.
     */
    private function plugin(array $files): InstalledPlugin
    {
        $name = 'CodeCheck' . bin2hex(random_bytes(5));
        $directory = $this->root . '/IdnoPlugins/' . $name;
        mkdir($directory, 0777, true);
        file_put_contents($directory . '/Main.php', "<?php\n");
        foreach ($files as $path => $code) {
            if (!is_dir(dirname($directory . '/' . $path))) {
                mkdir(dirname($directory . '/' . $path), 0777, true);
            }
            file_put_contents($directory . '/' . $path, str_replace('NAME', $name, $code));
        }
        $plugin = new InstalledPlugin($name, (string) realpath($directory), 'external');
        PluginAutoloader::register([$plugin]);

        return $plugin;
    }

    public function testAParseErrorIsAReason(): void
    {
        $plugin = $this->plugin(['Service/Broken.php' => "<?php\nnamespace IdnoPlugins\\NAME\\Service;\nfinal class Broken { public function x( }\n"]);

        $this->assertNotNull(PluginCodeCheck::check($plugin));
    }

    /** Catches: a plugin written for another version, extending a class this one does not have, failing the build. */
    public function testAMissingParentIsAReason(): void
    {
        $plugin = $this->plugin(['Http/OldController.php' => "<?php\nnamespace IdnoPlugins\\NAME\\Http;\nclass OldController extends \\Idno\\NoSuch\\BaseController {}\n"]);

        $this->assertNotNull(PluginCodeCheck::check($plugin));
    }

    /** Catches: a file whose class is not the one its path names, which the service loader refuses with an exception. */
    public function testAFileThatDeclaresAnotherClassIsAReason(): void
    {
        $plugin = $this->plugin(['Service/Expected.php' => "<?php\nnamespace IdnoPlugins\\NAME\\Service;\nfinal class SomethingElse {}\n"]);

        $this->assertNotNull(PluginCodeCheck::check($plugin));
    }

    /** Catches: a misspelled attribute argument, which otherwise fails the build before any plugin can be left out. */
    public function testAnAttributeWithAnUnknownArgumentIsAReason(): void
    {
        $plugin = $this->plugin(['Service/Listener.php' => "<?php\nnamespace IdnoPlugins\\NAME\\Service;\n"
            . "final class Listener {\n"
            . "    #[\\Symfony\\Component\\EventDispatcher\\Attribute\\AsEventListener(evnet: 'saved')]\n"
            . "    public function onSaved(object \$event): void {}\n"
        . "}\n"]);

        $this->assertNotNull(PluginCodeCheck::check($plugin));
    }

    /** Catches: a second container build in one process (a cache warmup, a test that boots two kernels) failing on a class declared twice. */
    public function testCheckingTheSamePluginTwiceInOneProcessDoesNotFail(): void
    {
        $good = $this->plugin(['Service/Greeter.php' => "<?php\nnamespace IdnoPlugins\\NAME\\Service;\nfinal class Greeter {}\n"]);
        $misnamed = $this->plugin(['Service/Expected.php' => "<?php\nnamespace IdnoPlugins\\NAME\\Service;\nfinal class SomethingElse {}\n"]);

        $this->assertNull(PluginCodeCheck::check($good));
        $this->assertNull(PluginCodeCheck::check($good));
        $this->assertNotNull(PluginCodeCheck::check($misnamed));
        $this->assertNotNull(PluginCodeCheck::check($misnamed));
    }

    /** Catches: a healthy plugin switched off because the builds that checked it ran out of memory (or time) in the site's own code. */
    public function testAFatalErrorOutsideThePluginDoesNotSetItAside(): void
    {
        $plugin = $this->plugin(['Service/Greeter.php' => "<?php\nnamespace IdnoPlugins\\NAME\\Service;\nfinal class Greeter {}\n"]);

        $this->assertTrue($this->checkInChild($plugin, 'memory'));
        $this->assertTrue($this->checkInChild($plugin, 'memory'));

        $this->assertNull(PluginCodeCheck::check($plugin, $this->root . '/records'));
    }

    /** Catches: a healthy plugin switched off because the process that checked it was killed (a worker stopped by a deploy, the OOM killer). */
    public function testAPluginIsNotSetAsideBecauseOneProcessWasKilledDuringItsCheck(): void
    {
        $plugin = $this->plugin(['Service/Greeter.php' => "<?php\nnamespace IdnoPlugins\\NAME\\Service;\nfinal class Greeter {}\n"]);

        $this->assertTrue($this->checkInChild($plugin, 'kill'));

        $this->assertNull(PluginCodeCheck::check($plugin, $this->root . '/records'));
    }

    /** Catches: a plugin whose class kills PHP without an error the site can see making every page fail, request after request. */
    public function testAPluginIsSetAsideWhenTwoProcessesInARowStoppedDuringItsCheck(): void
    {
        $plugin = $this->plugin(['Service/Greeter.php' => "<?php\nnamespace IdnoPlugins\\NAME\\Service;\nfinal class Greeter {}\n"]);

        $this->assertTrue($this->checkInChild($plugin, 'kill'));
        $this->assertTrue($this->checkInChild($plugin, 'kill'));

        $this->assertNotNull(PluginCodeCheck::check($plugin, $this->root . '/records'));
    }

    /** Catches: a plugin whose file ends the process with `exit` leaving every page blank, request after request. */
    public function testAPluginWhoseFileExitsIsSetAsideAfterTwoTries(): void
    {
        $plugin = $this->plugin(['Service/Greeter.php' => "<?php\nnamespace IdnoPlugins\\NAME\\Service;\nfinal class Greeter {}\n"]);

        $this->assertTrue($this->checkInChild($plugin, 'exit'));
        $this->assertTrue($this->checkInChild($plugin, 'exit'));

        $this->assertNotNull(PluginCodeCheck::check($plugin, $this->root . '/records'));
    }

    /**
     * Checks the plugin, with a record under the test's directory, in another PHP process that stops while the plugin's first class
     * loads: 'memory' runs out of memory in code outside the plugin, 'kill' is killed outright (no shutdown function runs), 'exit' calls
     * `exit` (as a plugin file's `defined('X') or die;` guard would). The fatal error page is registered first, as index.php does.
     *
     * @return bool whether the process stopped before the check completed
     */
    private function checkInChild(InstalledPlugin $plugin, string $how): bool
    {
        if ($how === 'kill' && !function_exists('posix_kill')) {
            $this->markTestSkipped('Needs the posix extension to kill a process.');
        }
        $script = $this->root . '/check.php';
        file_put_contents($script, <<<'PHP'
            <?php
            [, $autoload, $name, $directory, $records, $how] = $argv;
            // As index.php: the fatal error page's shutdown function is registered first.
            require dirname($autoload, 2) . '/Idno/Legacy/FatalErrorPage.php';
            Idno\Legacy\FatalErrorPage::register();
            require $autoload;
            $plugin = new Idno\Kernel\InstalledPlugin($name, $directory, 'external');
            Idno\Kernel\PluginAutoloader::register([$plugin]);
            spl_autoload_register(static function (string $class) use ($how): void {
                if (!str_starts_with($class, 'IdnoPlugins\\')) {
                    return;
                }
                if ($how === 'kill') {
                    posix_kill(getmypid(), 9);
                    sleep(5);
                }
                if ($how === 'exit') {
                    exit(3);
                }
                $hog = [];
                while (true) {
                    $hog[] = str_repeat('x', 1 << 20);
                }
            }, true, true);
            Idno\Kernel\PluginCodeCheck::check($plugin, $records);
            echo 'check completed';
            PHP);
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=64M', '-d', 'display_errors=0', $script, dirname(__DIR__, 3) . '/vendor/autoload.php', $plugin->name, $plugin->directory, $this->root . '/records', $how],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($process);

        return !str_contains($output, 'check completed');
    }

    /** Catches: a healthy plugin (an interface, a listener with its attribute, a class in a subdirectory) left out of the site. */
    public function testAGoodPluginHasNoReason(): void
    {
        $plugin = $this->plugin([
            'Service/Greets.php' => "<?php\nnamespace IdnoPlugins\\NAME\\Service;\ninterface Greets { public function greet(): string; }\n",
            'Service/Greeter.php' => "<?php\nnamespace IdnoPlugins\\NAME\\Service;\nfinal class Greeter implements Greets { public function greet(): string { return 'hello'; } }\n",
            'Service/Listen/OnSaved.php' => "<?php\nnamespace IdnoPlugins\\NAME\\Service\\Listen;\n"
                . "final class OnSaved {\n"
                . "    public function __construct(private readonly \\IdnoPlugins\\NAME\\Service\\Greets \$greeter) {}\n"
                . "    #[\\Symfony\\Component\\EventDispatcher\\Attribute\\AsEventListener(event: 'saved', priority: 5)]\n"
                . "    public function __invoke(object \$event): void {}\n"
                . "}\n",
            'Http/ItemController.php' => "<?php\nnamespace IdnoPlugins\\NAME\\Http;\n"
                . "#[\\Symfony\\Component\\Routing\\Attribute\\Route('/items/{item}', requirements: ['item' => '\\d+'])]\n"
                . "final class ItemController {\n"
                . "    #[\\Symfony\\Component\\Routing\\Attribute\\Route('/edit/{part}', name: 'edit')]\n"
                . "    public function edit(): void {}\n"
                . "}\n",
            'templates/default/x.html.twig' => 'not PHP, not looked at',
        ]);

        $this->assertNull(PluginCodeCheck::check($plugin));
    }

    /**
     * Catches: a plugin whose route only its class's prefix makes impossible (the prefix and the method use one placeholder) staying loaded
     * with no routes, so that the core addresses its Main reserves for them answer "not found", and nothing on the plugins page says why.
     */
    public function testARouteThatItsClassPrefixMakesImpossibleIsAReason(): void
    {
        $code = "<?php\nnamespace IdnoPlugins\\NAME\\Http;\n"
            . "#[\\Symfony\\Component\\Routing\\Attribute\\Route('/items/{item}')]\n"
            . "final class ClashController {\n"
            . "    #[\\Symfony\\Component\\Routing\\Attribute\\Route('/{item}', name: 'twice')]\n"
            . "    public function twice(): void {}\n"
            . "}\n";
        $plugin = $this->plugin(['Http/ClashController.php' => $code]);

        $this->assertNotNull(PluginCodeCheck::check($plugin));
    }
}
