<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * What the two pages that switch code on and off store and answer, over HTTP on a site of the test's own (each save changes the site): the plugins page
 * (`/admin/plugins/`, whose script reads the answer as JSON) and the themes page (`/admin/themes/`). The viewer is `admin` (Ada). What the pages list,
 * and which name is a plugin's or a theme's, is `Tests\Unit\Http\Controller\Admin\ExtensionsControllerTest`'s and `Tests\Kernel\LegacyExtensionsTest`'s.
 *
 * The plugin and the theme are made in the checkout's `IdnoPlugins/` and `Themes/` (the site's code root) for the length of each test and removed after
 * it: nothing of them is tracked.
 */
final class ExtensionsPagesTest extends PermalinkSiteCase
{
    private const PLUGIN = 'ZzExtensionPlugin';

    private const THEME = 'ZzExtensionTheme';

    /** Says the site needs no posts of Bob's content types, so it is seeded faster. */
    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    /** Makes a plugin and a theme in the checkout's code root for the test to switch on and off. */
    protected function setUp(): void
    {
        parent::setUp();
        self::removeFixtures();
        $plugin = self::root() . '/IdnoPlugins/' . self::PLUGIN;
        mkdir($plugin, 0777, true);
        file_put_contents($plugin . '/plugin.ini', "[Plugin description]\nname = 'Zz extension plugin'\nversion = '1.0'\nauthor = 'Test'\ndescription = 'A plugin the tests switch on and off.'\n");
        file_put_contents($plugin . '/Main.php', "<?php\nnamespace IdnoPlugins\\" . self::PLUGIN . " {\n    class Main extends \\Idno\\Common\\Plugin\n    {\n    }\n}\n");
        $theme = self::root() . '/Themes/' . self::THEME;
        mkdir($theme, 0777, true);
        file_put_contents($theme . '/theme.ini', "[Theme description]\nname = 'Zz extension theme'\nversion = '1.0'\nauthor = 'Test'\nauthor_url = 'https://theme.example/'\ndescription = 'A theme the tests choose.'\n");
    }

    /** Removes the plugin and the theme the test made, even when the parent's tear down fails. */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            self::removeFixtures();
        }
    }

    /** The checkout's root directory, where the site's plugins and themes are looked for. */
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /** Deletes the files and directories of the test's plugin and theme, if they exist. */
    private static function removeFixtures(): void
    {
        foreach ([self::root() . '/IdnoPlugins/' . self::PLUGIN, self::root() . '/Themes/' . self::THEME] as $directory) {
            foreach (glob($directory . '/*') ?: [] as $file) {
                is_file($file) && unlink($file);
            }
            is_dir($directory) && rmdir($directory);
        }
    }

    /** The plugins the site stores as enabled. @return list<string> */
    private function storedPlugins(): array
    {
        $document = $this->runInSite('return \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findLatest("config");');
        $this->assertIsArray($document);

        return array_values((array) ($document['plugins'] ?? []));
    }

    /** The theme the site stores. */
    private function storedTheme(): string
    {
        $document = $this->runInSite('return \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findLatest("config");');
        $this->assertIsArray($document);

        return (string) ($document['theme'] ?? '');
    }

    /**
     * Posts a form of the page at the path as the viewer, with the viewer's form token, and returns the answer.
     *
     * @param array<string, mixed> $fields The form fields to send, by name, besides the form token.
     */
    private function post(string $path, array $fields, string $viewer = 'admin'): SiteResponse
    {
        return $this->site()->request('POST', $path, $this->asViewer($viewer), ['__bTk' => $this->tokenOf($viewer)] + $fields);
    }

    /**
     * The page's script reads the answer of its POST as JSON (`response.json()`), so enabling a plugin answers JSON with no redirect, and the plugin is
     * stored; disabling it takes it off the list. Catches: the plugins page's Enable button doing nothing because the script was sent a redirect to the home page or an HTML page.
     */
    public function testEnablingAndDisablingAPluginAnswerJsonTheScriptReadsAndAreStored(): void
    {
        $this->seedPermalinkContent();

        $answer = $this->post('/admin/plugins/', ['plugin' => self::PLUGIN, 'plugin_action' => 'install']);

        $this->assertSame(200, $answer->status);
        $this->assertSame([], $answer->lines('location'), 'the script\'s request is not redirected');
        $this->assertStringStartsWith('application/json', (string) $answer->header('content-type'));
        $this->assertSame('nosniff', $answer->header('x-content-type-options'));
        $json = $answer->json();
        $this->assertSame(['install', true], [$json['action'] ?? null, $json['status'] ?? null]);
        $this->assertContains(self::PLUGIN, $this->storedPlugins());

        $disabled = $this->post('/admin/plugins/', ['plugin' => self::PLUGIN, 'plugin_action' => 'uninstall'])->json();
        $this->assertSame(['uninstall', true], [$disabled['action'] ?? null, $disabled['status'] ?? null]);
        $this->assertNotContains(self::PLUGIN, $this->storedPlugins(), 'disabling takes it off the stored list');
    }

    /**
     * A plugin the server's configuration keeps on is not switched off from the page: the answer is status false with a message, and nothing is stored.
     * Catches: a page that says a plugin was disabled when it loads again at the next request.
     */
    public function testAPluginTheConfigurationKeepsOnIsNotDisabled(): void
    {
        $this->seedPermalinkContent();
        $before = $this->storedPlugins();

        $answer = $this->post('/admin/plugins/', ['plugin' => 'Status', 'plugin_action' => 'uninstall']);

        $this->assertSame(200, $answer->status);
        $json = $answer->json();
        $this->assertSame(['uninstall', false], [$json['action'] ?? null, $json['status'] ?? null]);
        $this->assertNotSame('', (string) ($json['message'] ?? ''), 'the script is told why');
        $this->assertSame($before, $this->storedPlugins(), 'nothing was stored');
        $page = $this->site()->request('GET', '/admin/plugins/', $this->asViewer('admin'))->body;
        $this->assertStringContainsString('idno-plugin-always-on', $page, 'the page marks the plugin as always on');
        $this->assertSame(1, substr_count($page, 'idno-message-danger'), 'and says the request was refused');
    }

    /**
     * Choosing a theme stores it, the card of the built-in look stores `default`, and uninstalling a theme goes back to the built-in look; a theme that is
     * not there, a name that is no theme's, an action that is none and an empty request change nothing. Catches: a theme that cannot be chosen or left,
     * and a malformed request switching the site's look.
     */
    public function testAThemeIsChosenAndLeftAndARequestThatNamesNoThemeChangesNothing(): void
    {
        $this->seedPermalinkContent();

        foreach ([
            'choosing the theme' => [['theme' => self::THEME, 'action' => 'install'], self::THEME],
            'the built-in look' => [['theme' => 'default', 'action' => 'install'], 'default'],
            'choosing it again' => [['theme' => self::THEME, 'action' => 'install'], self::THEME],
            'a theme that is not there' => [['theme' => 'NoSuchTheme', 'action' => 'install'], self::THEME],
            'a name with a path in it' => [['theme' => '../IdnoPlugins', 'action' => 'install'], self::THEME],
            'an action that is none' => [['theme' => self::THEME, 'action' => 'delete'], self::THEME],
            'an empty request' => [[], self::THEME],
            'uninstalling it' => [['theme' => self::THEME, 'action' => 'uninstall'], ''],
        ] as $case => [$fields, $stored]) {
            $answer = $this->post('/admin/themes/', $fields);
            $this->assertSame(302, $answer->status, $case);
            $this->assertSame([$this->baseUrl() . 'admin/themes/'], $answer->lines('location'), $case . ': back to the themes page');
            $this->assertSame($stored, $this->storedTheme(), $case);
        }
    }

    /**
     * A request the page refuses (a plugin that is not there, a name that is no plugin's, no action, an action that is none) is answered with the same
     * JSON and status false, and nothing is redirected or stored: the script reads the answer. Catches: the script given a redirect to the home page's
     * HTML, which it cannot read, when a plugin is gone from the disk.
     */
    public function testARefusedPluginRequestAnswersJsonStatusFalseAndChangesNothing(): void
    {
        $this->seedPermalinkContent();
        $before = $this->storedPlugins();

        foreach ([
            'a plugin that is not there' => [['plugin' => 'NoSuchPlugin', 'plugin_action' => 'install'], 'install'],
            'a name with a path in it' => [['plugin' => '../Status', 'plugin_action' => 'install'], 'install'],
            'no action' => [['plugin' => self::PLUGIN], null],
            'an action that is none' => [['plugin' => self::PLUGIN, 'plugin_action' => 'delete'], 'delete'],
            'a plugin that was never enabled, disabled' => [['plugin' => self::PLUGIN, 'plugin_action' => 'uninstall'], 'uninstall'],
        ] as $what => [$fields, $action]) {
            $answer = $this->post('/admin/plugins/', $fields);
            $this->assertSame(200, $answer->status, $what);
            $this->assertSame([], $answer->lines('location'), $what);
            $this->assertSame(['action' => $action, 'status' => false], $answer->json(), $what);
        }
        $this->assertSame($before, $this->storedPlugins());
    }

    /**
     * A plugin or theme name is read as text and checked against the directory's own listing: a name in other letters than the directory's, a name that
     * is a list, and a name with a trailing line break are refused and nothing is stored (a case-insensitive file system answers for a spelling the
     * directory does not have, and a request that is not text is no request). Catches: a stored plugin name that is not the plugin's, and a malformed
     * request answered with the 500 page and a mail to the administrator.
     */
    public function testANameThatIsNotExactlyAnExtensionsNameIsRefusedAndNeverAnError(): void
    {
        $this->seedPermalinkContent();
        $plugins = $this->storedPlugins();
        $theme = $this->storedTheme();

        foreach ([strtolower(self::PLUGIN), strtoupper(self::PLUGIN), self::PLUGIN . "\n"] as $name) {
            $answer = $this->post('/admin/plugins/', ['plugin' => $name, 'plugin_action' => 'install']);
            $this->assertSame(['action' => 'install', 'status' => false], $answer->json(), json_encode($name) . ' is no plugin');
        }
        $answer = $this->post('/admin/plugins/', ['plugin' => [self::PLUGIN], 'plugin_action' => ['install']]);
        $this->assertSame(200, $answer->status, 'a list is no name, and no 500 page');
        $this->assertSame(['action' => null, 'status' => false], $answer->json());
        $this->assertSame($plugins, $this->storedPlugins(), 'no plugin was stored');

        foreach ([strtolower(self::THEME), self::THEME . "\n", [self::THEME]] as $name) {
            $answer = $this->post('/admin/themes/', ['theme' => $name, 'action' => 'install']);
            $this->assertSame(302, $answer->status, json_encode($name) . ': back to the themes page, with nothing chosen');
        }
        $this->assertSame($theme, $this->storedTheme(), 'no theme was chosen: a name that is no theme\'s, and a list, which is not the built-in look');
    }

    /**
     * Only an administrator's browser session switches code on and off: a member with a valid form token, and a signed request of the administrator (an
     * API key is never an administrator), are refused and nothing changes. Catches: a member or an API client enabling a plugin, which runs its code
     * on every request the site serves from then on.
     */
    public function testNoOneButAnAdministratorsSessionEnablesAPluginOrChoosesATheme(): void
    {
        $this->seedPermalinkContent();
        $plugins = $this->storedPlugins();
        $theme = $this->storedTheme();
        $adaKey = $this->storedKeyOf('ada');

        foreach (['/admin/plugins/' => ['plugin' => self::PLUGIN, 'plugin_action' => 'install'], '/admin/themes/' => ['theme' => self::THEME, 'action' => 'install']] as $path => $fields) {
            $this->assertSame(403, $this->post($path, $fields, 'member')->status, $path . ': a member');
            $this->assertSame(403, $this->site()->request('POST', $path, self::signedHeadersFor('ada', $adaKey, $path), $fields)->status, $path . ': a signed request of the administrator');
        }
        $this->assertSame($plugins, $this->storedPlugins());
        $this->assertSame($theme, $this->storedTheme());
    }

    /**
     * An administrator can always remove what the site has stored as enabled: a name that is exactly an entry of the stored list is taken off it although
     * no directory has that spelling (a name stored in other letters, a plugin whose directory is gone), and the same name is never enabled. Catches: a
     * plugin that loads on every request and that the plugins page can no longer switch off.
     */
    public function testAnEntryOfTheStoredListThatIsNoDirectoryCanBeRemovedButNotAdded(): void
    {
        $this->seedPermalinkContent();
        $this->runInSite('$config = \Idno\Core\Idno::site()->config(); $config->config["plugins"][] = "gonePlugin"; $config->save(); return true;');
        $this->assertContains('gonePlugin', $this->storedPlugins());

        $this->assertSame(['action' => 'install', 'status' => false], $this->post('/admin/plugins/', ['plugin' => 'gonePlugin', 'plugin_action' => 'install'])->json(), 'enabling needs a directory');
        $this->assertSame(['action' => 'uninstall', 'status' => false], $this->post('/admin/plugins/', ['plugin' => 'goneplugin', 'plugin_action' => 'uninstall'])->json(), 'another spelling is not the entry');
        $removed = $this->post('/admin/plugins/', ['plugin' => 'gonePlugin', 'plugin_action' => 'uninstall'])->json();

        $this->assertTrue($removed['status']);
        $this->assertNotContains('gonePlugin', $this->storedPlugins());

        // a stored entry outside letters and digits (a name an operator or an import wrote) can be removed too
        $this->runInSite('$config = \Idno\Core\Idno::site()->config(); $config->config["plugins"][] = "My_Plugin"; $config->save(); return true;');
        $this->assertContains('My_Plugin', $this->storedPlugins());
        $this->assertTrue($this->post('/admin/plugins/', ['plugin' => 'My_Plugin', 'plugin_action' => 'uninstall'])->json()['status']);
        $this->assertNotContains('My_Plugin', $this->storedPlugins());
    }

    /**
     * A theme the server's configuration names is pinned whatever it names: `Twenty26` (the old name of the built-in look) is merged over the stored theme on
     * every load as much as a third-party theme is. Catches: an administrator choosing a theme that appears to be chosen and is overridden on the next
     * request, with nothing on the page to say why.
     */
    public function testAThemeNamedInTheEnvironmentIsRefusedEvenWhenItIsTheBuiltInLook(): void
    {
        $this->seedPermalinkContent();
        $theme = $this->storedTheme();
        $pinned = new HttpSiteClient($this->startExtraServer(['IDNO_THEME' => 'Twenty26']));

        $answer = $pinned->request('POST', '/admin/themes/', $this->asViewer('admin'), ['__bTk' => $this->tokenOf('admin')] + ['theme' => self::THEME, 'action' => 'install']);
        $this->assertSame(302, $answer->status);
        $page = $pinned->request('GET', '/admin/themes/', $this->asViewer('admin'))->body;

        $this->assertSame($theme, $this->storedTheme(), 'nothing was stored');
        $this->assertStringContainsString('idno-notice-warning', $page, 'the page says the theme is set in the server\'s configuration');
    }
}
