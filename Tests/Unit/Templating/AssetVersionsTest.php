<?php

declare(strict_types=1);

namespace Tests\Unit\Templating;

use Idno\Templating\AssetVersions;
use PHPUnit\Framework\TestCase;

/**
 * The version `static_url()` adds to a shipped file's address, which is what lets a CDN keep a stylesheet forever and still serve an edited one at once.
 */
final class AssetVersionsTest extends TestCase
{
    private string $dir;

    /** Makes an empty site folder with a plugin's stylesheet folder in it. */
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/idno-asset-versions-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/IdnoPlugins/Example/css', 0777, true);
    }

    /** Removes the site folder and the stylesheet a test wrote. */
    protected function tearDown(): void
    {
        @unlink($this->dir . '/IdnoPlugins/Example/css/example.css');
        @rmdir($this->dir . '/IdnoPlugins/Example/css');
        @rmdir($this->dir . '/IdnoPlugins/Example');
        @rmdir($this->dir . '/IdnoPlugins');
        @rmdir($this->dir);
    }

    // An edited plugin stylesheet gets a new address, so a cache that kept the old one is not asked for it again.
    public function testAnEditedPluginStylesheetHasANewAddress(): void
    {
        $file = $this->dir . '/IdnoPlugins/Example/css/example.css';
        $versions = new AssetVersions($this->dir);

        file_put_contents($file, 'a { color: red; }');
        $before = $versions->versioned('https://example.test/IdnoPlugins/Example/css/example.css', 'IdnoPlugins/Example/css/example.css');
        $this->assertMatchesRegularExpression('#^https://example\.test/IdnoPlugins/Example/css/example\.css\?v=[0-9a-f]{10}$#', $before);
        $this->assertSame($before, $versions->versioned('https://example.test/IdnoPlugins/Example/css/example.css', 'IdnoPlugins/Example/css/example.css'), 'the same file, the same address');

        file_put_contents($file, 'a { color: blue; text-decoration: none; }');
        $this->assertNotSame($before, $versions->versioned('https://example.test/IdnoPlugins/Example/css/example.css', 'IdnoPlugins/Example/css/example.css'));
    }

    // An address that is not a file under the site's folder (missing, climbing out, already carrying a query) is printed as it was given.
    public function testAnAddressThatIsNotAShippedFileIsLeftAsItIs(): void
    {
        $versions = new AssetVersions($this->dir);

        foreach (['', 'css/missing.css', '../etc/passwd', 'IdnoPlugins/../../x.css', '/etc/hosts', 'x.css?v=1', 'https://elsewhere.test/a.css', 'IdnoPlugins'] as $path) {
            $this->assertSame('https://example.test/' . $path, $versions->versioned('https://example.test/' . $path, $path), $path);
        }
    }
}
