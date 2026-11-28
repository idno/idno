<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\PrivateSiteTestCase;

/**
 * What the plugins and themes pages ask the site (`Idno\Legacy\LegacyExtensions`), on a site of the test's own, each method against the legacy expression it
 * wraps. The adapter holds facts only: which name is acceptable and what the page lists are `ExtensionPages`' (a unit test).
 */
final class LegacyExtensionsTest extends PrivateSiteTestCase
{
    private const THEME = 'ZzKernelExtensionTheme';

    private const SEED = <<<'PHP'
    $site = \Idno\Core\Idno::site();
    $extensions = new \Idno\Legacy\LegacyExtensions();
    PHP;

    protected function setUp(): void
    {
        parent::setUp();
        self::removeTheme(); // a run that was killed may have left it
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            self::removeTheme();
        }
    }

    private static function removeTheme(): void
    {
        $theme = dirname(__DIR__, 2) . '/Themes/' . self::THEME;
        foreach (glob($theme . '/*') ?: [] as $file) {
            is_file($file) && unlink($file);
        }
        is_dir($theme) && rmdir($theme);
    }

    /** Catches: the plugins page listing plugins other than the ones the site finds, or hiding what the configuration does not hide. */
    public function testWhatThePluginsPageLists(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $stored = $site->plugins()->getStored();
        $first = (string) array_key_first($stored);
        $site->config()->hiddenplugins = [$first];

        return [
            'stored' => [$extensions->storedPlugins() === $stored, count($stored)],
            'loaded' => [array_keys($extensions->loadedPlugins()), array_keys($site->plugins()->getLoaded())],
            'hidden' => [$extensions->pluginIsHidden($first), !$site->plugins()->isVisible($first), $extensions->pluginIsHidden('Zzz')],
        ];
        PHP);

        $this->assertTrue($out['stored'][0]);
        $this->assertGreaterThan(0, $out['stored'][1]);
        $this->assertSame($out['loaded'][1], $out['loaded'][0]);
        $this->assertTrue($out['loaded'][0] !== [], 'the site loads plugins');
        $this->assertSame([true, true, false], $out['hidden']);
    }

    /**
     * A plugin exists when its directory is listed under exactly that name, in the plugins directory or the external one. Catches: a name in other letters
     * that a case-insensitive file system answers for, a name with a path in it and a file that is no directory being taken for a plugin.
     */
    public function testWhichNamesArePlugins(): void
    {
        $external = sys_get_temp_dir() . '/idno-external-plugins-' . bin2hex(random_bytes(6));
        mkdir($external . '/IdnoPlugins/ExternalOne', 0777, true);
        file_put_contents($external . '/IdnoPlugins/ExternalFile', 'a file');
        try {
            $out = $this->runInSite(self::SEED . '$site->config()->external_plugin_path = ' . $this->literal($external) . ';' . <<<'PHP'
        $answers = [];
        foreach (['Status', 'status', 'STATUS', 'Status/', '../IdnoPlugins/Status', 'Status/../Status', '.', '..', '', 'NoSuchPlugin', 'ExternalOne', 'externalone', 'ExternalFile'] as $name) {
            $answers[$name] = [$extensions->pluginExists($name), $site->plugins()->exists($name)];
        }

        return $answers;
        PHP);
        } finally {
            unlink($external . '/IdnoPlugins/ExternalFile');
            rmdir($external . '/IdnoPlugins/ExternalOne');
            rmdir($external . '/IdnoPlugins');
            rmdir($external);
        }

        $expected = ['Status' => true, 'NoSuchPlugin' => false, 'ExternalOne' => true, 'ExternalFile' => false, 'status' => false, 'STATUS' => false, 'externalone' => false, 'Status/' => false, '../IdnoPlugins/Status' => false, 'Status/../Status' => false, '.' => false, '..' => false, '' => false];
        // Where the legacy question is asked of the file system by a path, a file system that ignores case answers for another spelling: those names only may differ
        $caseFolded = ['status', 'STATUS', 'externalone'];
        foreach ($expected as $name => $is) {
            $this->assertSame($is, $out[$name][0], 'pluginExists(' . $name . ')');
            if (!in_array($name, $caseFolded, true) && $name !== 'ExternalFile') {
                $this->assertSame($out[$name][1], $out[$name][0], 'the legacy exists() agrees for ' . $name);
            }
        }
    }

    /**
     * What the server's configuration says about a plugin or the theme, and what is stored. Catches: a page that offers to switch off a plugin the server keeps
     * on, to switch on one it bars, or to choose a theme it pins, and that cannot see an entry it is meant to be able to remove.
     */
    public function testWhatTheServersConfigurationSaysAboutExtensions(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $config = $site->config();
        $config->ini_config = ['alwaysplugins' => ['Status'], 'prerequisiteplugins' => ['Text']];
        $config->antiplugins = ['Styles', 'Status'];
        $config->prerequisiteplugins = ['Text'];
        $config->alwaysplugins = ['Status'];
        $before = [$extensions->themeIsPinned(), $extensions->pluginIsStored('zz')];
        $alias = [];
        foreach (['Twenty26', 'Solo', ''] as $name) {
            $config->ini_config['theme'] = $name;
            $alias[] = $extensions->themeIsPinned();
        }
        $config->ini_config['theme'] = 'Pinned';
        $config->config['plugins'] = ['zz', 'Status'];

        return [
            'always' => [$extensions->pluginIsAlwaysOn('Status'), $extensions->pluginIsAlwaysOn('Text'), $extensions->pluginIsAlwaysOn('Styles')],
            'barred' => [$extensions->pluginIsBarred('Styles'), $extensions->pluginIsBarred('Status'), $extensions->pluginIsBarred('Photo')],
            'pinned' => [$before[0], $extensions->themeIsPinned(), $alias],
            'stored' => [$before[1], $extensions->pluginIsStored('zz'), $extensions->pluginIsStored('ZZ'), $extensions->pluginIsStored('Photo')],
        ];
        PHP);

        $this->assertSame([true, true, false], $out['always'], 'always-on plugins and prerequisites');
        $this->assertSame([true, false, false], $out['barred'], 'a barred plugin that is also always on is not barred');
        $this->assertSame([false, true, [false, false, false]], $out['pinned'], 'a theme is pinned; the built-in look\'s old name, a retired theme and no theme pin nothing');
        $this->assertSame([false, true, false, false], $out['stored'], 'an entry of the stored list, exactly');
    }

    /** Catches: a plugin that is enabled and not stored, or one that is disabled and still stored, or disabling a plugin that is not enabled saying it was. */
    public function testEnablingAndDisablingAPlugin(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $stored = static fn (): array => (array) ($store->findLatest('config')['plugins'] ?? []);
        $before = $stored();

        $notEnabled = $extensions->disablePlugin('Styles');
        $enabled = $extensions->enablePlugin('Styles');
        $afterEnable = $stored();
        $twice = $extensions->enablePlugin('Styles');
        $afterTwice = $stored();
        $missing = $extensions->enablePlugin('NoSuchPlugin');
        $disabled = $extensions->disablePlugin('Styles');
        $afterDisable = $stored();

        return compact('before', 'notEnabled', 'enabled', 'afterEnable', 'twice', 'afterTwice', 'missing', 'disabled', 'afterDisable');
        PHP);

        $this->assertFalse($out['notEnabled']);
        $this->assertTrue($out['enabled']);
        $this->assertContains('Styles', $out['afterEnable']);
        $this->assertTrue($out['twice']);
        $this->assertSame(1, count(array_keys($out['afterTwice'], 'Styles', true)), 'a plugin is stored once');
        $this->assertFalse($out['missing']);
        $this->assertTrue($out['disabled']);
        $this->assertNotContains('Styles', $out['afterDisable']);
        $this->assertSame(array_values(array_diff($out['afterEnable'], ['Styles'])), array_values($out['afterDisable']));
    }

    /** Catches: the themes page offering a theme the site does not find, the wrong theme as the current one, or a preview picture that is not there. */
    public function testWhatTheThemesPageShows(): void
    {
        $theme = dirname(__DIR__, 2) . '/Themes/' . self::THEME;
        mkdir($theme, 0777, true);
        file_put_contents($theme . '/theme.ini', "[Theme description]\nname = 'Kernel test theme'\nversion = '1.0'\nauthor = 'Test'\n");
        file_put_contents($theme . '/preview.png', 'not really a picture');
        $out = $this->runInSite(self::SEED . '$directory = ' . $this->literal($theme . '/') . ';' . <<<'PHP'
        $site->themes()->theme = 'Somebody';
        $stored = $extensions->storedThemes();

        return [
            'stored' => [$stored === $site->themes()->getStored(), array_keys($stored)],
            'current' => [$extensions->currentTheme(), $site->themes()->get()],
            'preview' => [$extensions->themeHasPreview($directory), $extensions->themeHasPreview($directory . 'nowhere/'), $extensions->themeHasPreview('/')],
        ];
        PHP);

        $this->assertTrue($out['stored'][0]);
        $this->assertContains(self::THEME, $out['stored'][1]);
        $this->assertContains('', $out['stored'][1], 'the built-in look is the theme named nothing');
        $this->assertSame(['Somebody', 'Somebody'], $out['current']);
        $this->assertSame([true, false, false], $out['preview']);
    }

    /**
     * A theme exists when it is a directory with a `theme.ini` listed under exactly that name. Catches: a name in other letters, a folder that is no theme
     * (nothing loads from it) and a file being taken for a theme, each of which would be stored as the site's theme.
     */
    public function testWhichNamesAreThemesAndStoringOne(): void
    {
        $theme = dirname(__DIR__, 2) . '/Themes/' . self::THEME;
        mkdir($theme, 0777, true);
        file_put_contents($theme . '/theme.ini', "[Theme description]\nname = 'Kernel test theme'\n");
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $exists = [];
        foreach (['ZzKernelExtensionTheme', 'zzkernelextensiontheme', 'index.html', 'NoSuchTheme', '..', ''] as $name) {
            $exists[$name] = $extensions->themeExists($name);
        }
        $extensions->setTheme('ZzKernelExtensionTheme');
        $chosen = [$store->findLatest('config')['theme'] ?? null, $site->config()->theme];
        $extensions->setTheme('');
        $left = [$store->findLatest('config')['theme'] ?? null, $site->config()->theme];
        $extensions->setTheme('default');
        $default = $store->findLatest('config')['theme'] ?? null;

        return compact('exists', 'chosen', 'left', 'default');
        PHP);

        $this->assertSame(['ZzKernelExtensionTheme' => true, 'zzkernelextensiontheme' => false, 'index.html' => false, 'NoSuchTheme' => false, '..' => false, '' => false], $out['exists']);
        $this->assertSame(['ZzKernelExtensionTheme', 'ZzKernelExtensionTheme'], $out['chosen'], 'the theme is stored and the running settings have it');
        $this->assertSame(['', ''], $out['left']);
        $this->assertSame('default', $out['default'], 'the built-in look as its card names it is stored as that name');
    }
}
