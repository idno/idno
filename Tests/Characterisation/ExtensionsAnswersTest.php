<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\RecordedAnswers;

/**
 * What the two pages that switch code on and off answer, recorded from the legacy pages over HTTP on a site of the test's own (each save changes the
 * site): the plugins page (`/admin/plugins/`: enabling, disabling, a plugin that is not there, a name that is no plugin's, no action, a plugin the
 * configuration keeps on) and the themes page (`/admin/themes/`: installing, going back to the built-in look, a theme that is not there, a name that is
 * no theme's, an action that is none, a theme the configuration pins), each followed by the page the browser loads next, which shows what was stored.
 * The answers are `Tests/Characterisation/fixtures/answers/admin-extensions/`, kept as the status, the headers and the page's `<main>`
 * (`RECORD_MAIN_ONLY`); each case is a literal, in the call. The viewer is `admin` (Ada).
 *
 * The plugin and the theme are made in the checkout's `IdnoPlugins/` and `Themes/` (the site's code root) for the length of each test and removed after
 * it: nothing of them is tracked. A form token is a secret of its session: no recording holds one.
 */
final class ExtensionsAnswersTest extends PermalinkSiteCase
{
    use RecordedAnswers;

    protected const GROUP = 'admin-extensions';

    protected const RECORD_MAIN_ONLY = true;

    private const PLUGIN = 'ZzExtensionPlugin';

    private const THEME = 'ZzExtensionTheme';

    private const JSON_WHY = 'the answer to the plugins page\'s script is JSON sent as `application/json` with `nosniff` (it was sent as `text/html`), and is never followed by a redirect home (a refused request was the JSON and then a `Location`, which the script cannot read)';

    /**
     * The cases the page that replaced the legacy one answers differently ON PURPOSE, with why: the recordings are the legacy page's and are kept as they
     * were, and the scenario holds each answer to its recording but for what changed (`recordChanged()`).
     */
    private const CHANGED = [
        'plugins-enable' => self::JSON_WHY,
        'plugins-disable' => self::JSON_WHY,
        'plugins-unknown' => self::JSON_WHY,
        'plugins-bad-name' => self::JSON_WHY,
        'plugins-no-action' => self::JSON_WHY,
        'plugins-bad-action' => self::JSON_WHY,
        'plugins-always-on-disable' => 'a plugin the server\'s configuration keeps on is not switched off: the answer is JSON with status false and a message that says so, and nothing is stored (the legacy page answered "The plugin was disabled." and the plugin loaded again at the next request)',
        'plugins-always-on-disable-next' => 'the next page carries the message that the plugin is set in the server\'s configuration, where the legacy page told the administrator it was disabled',
        'themes-pinned-install-next' => 'while the server\'s configuration pins a theme the page says so and shows which is in use (the legacy page said nothing)',
    ];

    public static function tearDownAfterClass(): void
    {
        try {
            self::assertRecordedAnswersComplete();
        } finally {
            parent::tearDownAfterClass();
        }
    }

    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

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

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            self::removeFixtures();
        }
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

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

    /** @param array<string, mixed> $fields */
    private function post(string $path, array $fields, string $viewer = 'admin'): SiteResponse
    {
        return $this->site()->request('POST', $path, $this->asViewer($viewer), ['__bTk' => $this->tokenOf($viewer)] + $fields);
    }

    /**
     * The page's script reads the answer of its POST as JSON (`response.json()`), so enabling a plugin answers JSON with no redirect, and the plugin is
     * stored. Catches: the plugins page's Enable button doing nothing because the script was sent a redirect to the home page or an HTML page.
     */
    public function testEnablingAPluginFromThePageAnswersJsonTheScriptReads(): void
    {
        $this->seedPermalinkContent();

        $answer = $this->post('/admin/plugins/', ['plugin' => self::PLUGIN, 'plugin_action' => 'install']);

        $this->assertSame(200, $answer->status);
        $this->assertSame([], $answer->lines('location'), 'the script\'s request is not redirected');
        $this->assertStringStartsWith('application/json', (string) $answer->header('content-type'));
        $this->assertSame('nosniff', $answer->header('x-content-type-options'));
        $this->assertSame(['action' => 'install', 'status' => true, 'message' => 'The plugin was enabled.'], $answer->json());
        $this->assertContains(self::PLUGIN, $this->storedPlugins());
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
        $page = html_entity_decode($pinned->request('GET', '/admin/themes/', $this->asViewer('admin'))->body, ENT_QUOTES);

        $this->assertSame($theme, $this->storedTheme(), 'nothing was stored');
        $this->assertStringContainsString("The theme is set in the server's configuration, so it cannot be changed here.", $page);
        $this->assertStringContainsString('In use: ', $page);
    }

    /**
     * Each save changes the site, so a capture that is verified records each case on a site of its own: the scenario is run once, and when a capture is
     * verified a second time on a fresh site.
     */
    public function testPluginsAreEnabledAndDisabledAndThemesAreChosen(): void
    {
        $this->scenario();
        if (self::captureMode() === 'verify') {
            $this->tearDown();
            $this->setUp();
            $this->scenario();
        }
    }

    /**
     * A POST to the plugins page whose recording is the legacy page's: the answer is held to that recording but for what changed on purpose (the status
     * of a refused request, the type of the JSON, `nosniff`, and no `Location`).
     *
     * @param array<string, mixed> $fields
     */
    private function recordChanged(string $case, array $fields): void
    {
        $answer = $this->record($case, 'POST', '/admin/plugins/', [], 'admin', $fields);
        $recorded = (string) file_get_contents(self::recordedAnswersDirectory() . '/' . self::GROUP . '/' . $case . '.txt');
        $expected = str_replace(
            ["status 302\n", "content-type: text/html; charset=UTF-8\n", "x-clacks-overhead: GNU Terry Pratchett\n"],
            ["status 200\n", "content-type: application/json\n", "x-clacks-overhead: GNU Terry Pratchett\nx-content-type-options: nosniff\n"],
            preg_replace('/^location: .*\n/m', '', $recorded) ?? '',
        );
        $this->assertSame($expected, self::normalise($answer, $this->baseUrl()), $case . ': what the legacy page answered, but for the status, the type, nosniff and no redirect');
    }

    /** The scenario is run once for each recording (twice when a capture is verified, each on a site of its own): a request is never repeated on one site. */
    protected static function passes(): int
    {
        return 1;
    }

    private function scenario(): void
    {
        $this->seedPermalinkContent();
        $token = fn (): array => ['__bTk' => $this->tokenOf('admin')];
        $plugin = self::PLUGIN;
        $theme = self::THEME;

        // enabling a plugin, and the page the browser loads next (the script re-reads it), then disabling it again
        $this->recordChanged('plugins-enable', $token() + ['plugin' => $plugin, 'plugin_action' => 'install']);
        $this->record('plugins-enable-next', 'GET', '/admin/plugins/', [], 'admin');
        $this->recordChanged('plugins-disable', $token() + ['plugin' => $plugin, 'plugin_action' => 'uninstall']);
        $this->record('plugins-disable-next', 'GET', '/admin/plugins/', [], 'admin');

        // a plugin that is not there, a name that is no plugin's, no action, an action that is none: nothing changes, and the answer says so
        $this->recordChanged('plugins-unknown', $token() + ['plugin' => 'NoSuchPlugin', 'plugin_action' => 'install']);
        $this->recordChanged('plugins-bad-name', $token() + ['plugin' => '../Status', 'plugin_action' => 'uninstall']);
        $this->recordChanged('plugins-no-action', $token() + ['plugin' => $plugin]);
        $this->recordChanged('plugins-bad-action', $token() + ['plugin' => $plugin, 'plugin_action' => 'delete']);

        // choosing a theme, going back to the built-in look (the card of the built-in look posts `default`), and the other way to leave a theme
        $this->record('themes-install', 'POST', '/admin/themes/', [], 'admin', $token() + ['theme' => $theme, 'action' => 'install']);
        $this->record('themes-install-next', 'GET', '/admin/themes/', [], 'admin');
        $this->record('themes-install-default', 'POST', '/admin/themes/', [], 'admin', $token() + ['theme' => 'default', 'action' => 'install']);
        $this->record('themes-install-default-next', 'GET', '/admin/themes/', [], 'admin');
        $this->record('themes-uninstall', 'POST', '/admin/themes/', [], 'admin', $token() + ['theme' => $theme, 'action' => 'uninstall']);
        $this->record('themes-uninstall-next', 'GET', '/admin/themes/', [], 'admin');

        // a theme that is not there, a name that is no theme's, an action that is none, a request that says nothing: nothing changes
        $this->record('themes-reinstall', 'POST', '/admin/themes/', [], 'admin', $token() + ['theme' => $theme, 'action' => 'install']);
        $this->record('themes-unknown', 'POST', '/admin/themes/', [], 'admin', $token() + ['theme' => 'NoSuchTheme', 'action' => 'install']);
        $this->record('themes-bad-name', 'POST', '/admin/themes/', [], 'admin', $token() + ['theme' => '../IdnoPlugins', 'action' => 'install']);
        $this->record('themes-bad-action', 'POST', '/admin/themes/', [], 'admin', $token() + ['theme' => $theme, 'action' => 'delete']);
        $this->record('themes-empty', 'POST', '/admin/themes/', [], 'admin', $token());

        // a theme the configuration pins (served by a second server of the same site that has one): choosing another changes the stored setting, and the pinned one stays
        $beforePinned = $this->storedTheme();
        $pinned = new HttpSiteClient($this->startExtraServer(['IDNO_THEME' => $theme]));
        foreach (range(1, static::passes()) as $_) {
            $answer = $pinned->request('POST', '/admin/themes/', $this->asViewer('admin'), $token() + ['theme' => 'default', 'action' => 'install']);
            $this->assertRecordedAnswer(static::GROUP, 'themes-pinned-install', $this->rebased($answer, $pinned->baseUrl()));
            $next = $pinned->request('GET', '/admin/themes/', $this->asViewer('admin'));
            $this->assertRecordedAnswer(static::GROUP, 'themes-pinned-install-next', $this->rebased($next, $pinned->baseUrl()));
            $page = html_entity_decode($next->body, ENT_QUOTES);
            $this->assertStringContainsString("The theme is set in the server's configuration, so it cannot be changed here.", $page);
            $this->assertStringContainsString('In use: Zz extension theme', $page);
        }
        $this->assertSame($beforePinned, $this->storedTheme(), 'the choice was refused: the stored theme is as it was');

        // a plugin the configuration keeps on: the page offers no button, and a request that asks for it to be disabled is told it was
        $refused = $this->record('plugins-always-on-disable', 'POST', '/admin/plugins/', [], 'admin', $token() + ['plugin' => 'Status', 'plugin_action' => 'uninstall']);
        $this->assertSame(200, $refused->status);
        $this->assertSame(['action' => 'uninstall', 'status' => false, 'message' => "This plugin is always on in the server's configuration, so it cannot be disabled here."], $refused->json());
        $next = html_entity_decode($this->record('plugins-always-on-disable-next', 'GET', '/admin/plugins/', [], 'admin')->body, ENT_QUOTES);
        $this->assertStringContainsString("This plugin is always on in the server's configuration", $next);
        $this->assertStringNotContainsString('The plugin was disabled.', $next);
        $this->assertStringContainsString('Always on', $next);
    }
}
