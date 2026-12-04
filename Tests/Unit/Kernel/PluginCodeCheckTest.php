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

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/idno-codecheck-' . bin2hex(random_bytes(6));
        mkdir($this->root);
    }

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
     * @param array<string, string> $files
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
            'templates/default/x.html.twig' => 'not PHP, not looked at',
        ]);

        $this->assertNull(PluginCodeCheck::check($plugin));
    }
}
