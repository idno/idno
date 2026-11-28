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

    /** Each save changes the site, so a capture that is verified records each case on a site of its own: this is the first. */
    public function testPluginsAreEnabledAndDisabledAndThemesAreChosen(): void
    {
        $this->scenario();
    }

    /** The second recording of each case, on another site: it is run only to verify a capture (compare mode needs the first alone). */
    public function testTheSameScenarioOnAnotherSiteAnswersTheSame(): void
    {
        if (self::captureMode() !== 'verify') {
            $this->markTestSkipped('only a verified capture records each case twice');
        }
        $this->scenario();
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
        $this->record('plugins-enable', 'POST', '/admin/plugins/', [], 'admin', $token() + ['plugin' => $plugin, 'plugin_action' => 'install']);
        $this->record('plugins-enable-next', 'GET', '/admin/plugins/', [], 'admin');
        $this->record('plugins-disable', 'POST', '/admin/plugins/', [], 'admin', $token() + ['plugin' => $plugin, 'plugin_action' => 'uninstall']);
        $this->record('plugins-disable-next', 'GET', '/admin/plugins/', [], 'admin');

        // a plugin that is not there, a name that is no plugin's, no action, an action that is none: nothing changes, and the answer says so
        $this->record('plugins-unknown', 'POST', '/admin/plugins/', [], 'admin', $token() + ['plugin' => 'NoSuchPlugin', 'plugin_action' => 'install']);
        $this->record('plugins-unknown-next', 'GET', '/admin/plugins/', [], 'admin');
        $this->record('plugins-bad-name', 'POST', '/admin/plugins/', [], 'admin', $token() + ['plugin' => '../Status', 'plugin_action' => 'uninstall']);
        $this->record('plugins-bad-name-next', 'GET', '/admin/plugins/', [], 'admin');
        $this->record('plugins-no-action', 'POST', '/admin/plugins/', [], 'admin', $token() + ['plugin' => $plugin]);
        $this->record('plugins-no-action-next', 'GET', '/admin/plugins/', [], 'admin');
        $this->record('plugins-bad-action', 'POST', '/admin/plugins/', [], 'admin', $token() + ['plugin' => $plugin, 'plugin_action' => 'delete']);
        $this->record('plugins-bad-action-next', 'GET', '/admin/plugins/', [], 'admin');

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
        $this->record('themes-unknown-next', 'GET', '/admin/themes/', [], 'admin');
        $this->record('themes-bad-name', 'POST', '/admin/themes/', [], 'admin', $token() + ['theme' => '../IdnoPlugins', 'action' => 'install']);
        $this->record('themes-bad-name-next', 'GET', '/admin/themes/', [], 'admin');
        $this->record('themes-bad-action', 'POST', '/admin/themes/', [], 'admin', $token() + ['theme' => $theme, 'action' => 'delete']);
        $this->record('themes-bad-action-next', 'GET', '/admin/themes/', [], 'admin');
        $this->record('themes-empty', 'POST', '/admin/themes/', [], 'admin', $token());
        $this->record('themes-empty-next', 'GET', '/admin/themes/', [], 'admin');

        // a theme the configuration pins (served by a second server of the same site that has one): choosing another changes the stored setting, and the pinned one stays
        $pinned = new HttpSiteClient($this->startExtraServer(['IDNO_THEME' => $theme]));
        foreach (range(1, static::passes()) as $_) {
            $answer = $pinned->request('POST', '/admin/themes/', $this->asViewer('admin'), $token() + ['theme' => 'default', 'action' => 'install']);
            $this->assertRecordedAnswer(static::GROUP, 'themes-pinned-install', $this->rebased($answer, $pinned->baseUrl()));
            $next = $pinned->request('GET', '/admin/themes/', $this->asViewer('admin'));
            $this->assertRecordedAnswer(static::GROUP, 'themes-pinned-install-next', $this->rebased($next, $pinned->baseUrl()));
        }

        // a plugin the configuration keeps on: the page offers no button, and a request that asks for it to be disabled is told it was
        $this->record('plugins-always-on-disable', 'POST', '/admin/plugins/', [], 'admin', $token() + ['plugin' => 'Status', 'plugin_action' => 'uninstall']);
        $this->record('plugins-always-on-disable-next', 'GET', '/admin/plugins/', [], 'admin');
    }
}
