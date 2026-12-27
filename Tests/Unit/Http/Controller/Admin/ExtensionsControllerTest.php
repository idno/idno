<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Admin;

use Idno\Http\Controller\ExtensionsController;
use Idno\Http\Controller\Admin\Extensions;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Idno\Kernel\BrokenPlugins;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Tests\Unit\Http\Controller\Discovery\DiscoveryDoubles;
use Tests\Unit\Http\Page\FixedAddresses;
use Tests\Unit\Http\Page\RecordingMessages;

require_once dirname(__DIR__) . '/Discovery/DiscoveryDoubles.php';

/**
 * The plugins and themes pages on a double of what they ask the site: what a save may name, what it tells the administrator and what the lists hold.
 */
final class ExtensionsControllerTest extends TestCase
{
    private FakeExtensions $site;

    private \Tests\Unit\Http\Controller\Discovery\RecordingDrawer $drawer;

    private RecordingMessages $messages;

    private \Symfony\Component\Cache\Adapter\ArrayAdapter $restartSignal;

    /** The plugins and themes controller over a fresh double of the site, with new recording drawer, messages and restart signal. */
    private function pages(): ExtensionsController
    {
        $this->site = new FakeExtensions();
        $this->messages = new RecordingMessages();
        $this->restartSignal = new \Symfony\Component\Cache\Adapter\ArrayAdapter();

        $this->drawer = DiscoveryDoubles::drawer();

        return new ExtensionsController(DiscoveryDoubles::renderer($this->drawer), $this->site, new class implements \Idno\Templating\TemplateTranslation {
            /**
             * The English rule, the count alone when no values are given.
             *
             * @param string $singular The text used when the count is 1 or -1
             * @param string $plural The text used for any other count
             * @param int $count The number the text is about
             * @param array<int, mixed> $subs The values put into the text; the count alone when empty
             * @return string The chosen text with the values put in
             */
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return vsprintf($count === 1 || $count === -1 ? $singular : $plural, $subs === [] ? [$count] : $subs);
            }

            /** The locale is American English. */
            public function locale(): string
            {
                return 'en_US';
            }

            /** Gives the text back as it is. */
            public function translate(string $text, array $subs = []): string
            {
                return $text;
            }
        }, $this->messages, new FixedAddresses(), new BrokenPlugins(new ContainerBag(new Container(new ParameterBag(['idno.broken_plugins' => []])))), new \Idno\Queue\WorkerRestart($this->restartSignal));
    }

    /**
     * A POST request to a plugins page, as the page's context.
     *
     * @param string $uri The address that is posted to
     * @param array<string, mixed> $fields The posted form fields
     * @return PageContext The page context of the request
     */
    private static function posted(string $uri, array $fields): PageContext
    {
        return new PageContext(Request::create($uri, 'POST', $fields), new SitePage('Idno\Pages\Admin\Plugins', settingsPage: true, methods: ['POST']));
    }

    /**
     * A name that is not letters and digits, that has a line break after it or that is not text is never looked for on the disk or stored. Catches: a
     * plugin name with a path in it, or a request that sends a list, reaching the file system or the stored list of the plugins that run on every request.
     */
    public function testANameThatIsNotLettersAndDigitsIsNeverAskedAbout(): void
    {
        $pages = $this->pages();
        foreach (['../Status', 'Status/../Text', "Status\n", 'Sta tus', '', 'Status.php', ['Status'], null] as $name) {
            $answer = $pages->savePlugin(self::posted('/admin/plugins/', ['plugin' => $name, 'plugin_action' => 'install']));

            $this->assertInstanceOf(JsonResponse::class, $answer);
            $this->assertSame(['action' => 'install', 'status' => false], json_decode((string) $answer->getContent(), true), json_encode($name));
        }
        $this->assertSame([], $this->site->asked, 'the site was never asked about any of them');
        $this->assertSame([], $this->site->changes);
        $this->assertSame([], $this->messages->messages);
    }

    /**
     * What the page's script is sent is JSON that a browser never runs, whatever the request called its action. Catches: an action name with markup in it
     * reflected into an answer a browser could be made to open as a page.
     */
    public function testTheActionIsNeverMarkupInTheAnswer(): void
    {
        $answer = $this->pages()->savePlugin(self::posted('/admin/plugins/', ['plugin' => 'Status', 'plugin_action' => '<script>alert(1)</script>']));

        $this->assertSame('nosniff', $answer->headers->get('X-Content-Type-Options'));
        $this->assertStringNotContainsString('<script>', (string) $answer->getContent());
        $this->assertSame('<script>alert(1)</script>', json_decode((string) $answer->getContent(), true)['action']);
        $this->assertSame([], $this->site->changes, 'an action that is none changes nothing');
    }

    /**
     * Enabling a plugin whose declared indexes cannot be created enables it, says so and says what failed, and the administrator is told once each. Catches:
     * a plugin that is switched on being reported as not switched on, or its index failure passing without a word.
     */
    public function testAFailureToCreateTheIndexesIsShownAndThePluginIsStillEnabled(): void
    {
        $pages = $this->pages();
        $this->site->plugins = ['Status'];
        $this->site->indexesWork = false;

        $answer = $pages->savePlugin(self::posted('/admin/plugins/', ['plugin' => 'Status', 'plugin_action' => 'install']));

        $this->assertSame(['action' => 'install', 'status' => true, 'message' => 'The plugin was enabled.'], json_decode((string) $answer->getContent(), true));
        $this->assertSame([['enable', 'Status'], ['indexes', 'Status']], $this->site->changes);
        $this->assertSame(
            [
                ['The plugin was enabled, but the indexes it declares could not be created. The site works without them; the error was logged.', 'alert-danger'],
                ['The plugin was enabled.', 'alert-info'],
            ],
            $this->messages->messages,
        );
    }

    /**
     * Catches: a post made right after a plugin is switched on never reaching that plugin's queued work (its syndication, say), because the queue
     * worker that was already running had started without the plugin.
     */
    public function testSwitchingAPluginOnOrOffTellsRunningQueueWorkersToStartAgain(): void
    {
        $pages = $this->pages();
        $this->site->plugins = ['Status'];
        $asked = fn (): bool => $this->restartSignal->getItem(\Symfony\Component\Messenger\EventListener\StopWorkerOnRestartSignalListener::RESTART_REQUESTED_TIMESTAMP_KEY)->isHit();

        // A save that changes nothing asks nothing of the workers
        $pages->savePlugin(self::posted('/admin/plugins/', ['plugin' => 'Status', 'plugin_action' => 'uninstall']));
        $this->assertFalse($asked());

        $pages->savePlugin(self::posted('/admin/plugins/', ['plugin' => 'Status', 'plugin_action' => 'install']));
        $this->assertTrue($asked(), 'enabling a plugin');

        $this->restartSignal->clear();
        $this->site->disables = true;
        $pages->savePlugin(self::posted('/admin/plugins/', ['plugin' => 'Status', 'plugin_action' => 'uninstall']));
        $this->assertTrue($asked(), 'disabling it');
    }

    /** Catches: a plugin that was not enabled being disabled in silence, or the indexes of a plugin being created when it was disabled. */
    public function testDisablingAPluginThatIsNotEnabledSaysSoAndTellsNoOne(): void
    {
        $pages = $this->pages();
        $this->site->plugins = ['Status'];

        $answer = $pages->savePlugin(self::posted('/admin/plugins/', ['plugin' => 'Status', 'plugin_action' => 'uninstall']));

        $this->assertSame(['action' => 'uninstall', 'status' => false], json_decode((string) $answer->getContent(), true));
        $this->assertSame([], $this->messages->messages);
        $this->assertSame([['disable', 'Status']], $this->site->changes);
    }

    /**
     * The plugins page lists the plugins the site does not hide, by name and once for a name (the later plugin of two with one name). Catches: a hidden
     * plugin offered to the administrator, a list in the order of the directories, and two plugins of one name drawn as one card twice.
     */
    public function testThePluginsListedAreTheVisibleOnesByNameOnceEach(): void
    {
        $pages = $this->pages();
        $this->site->hidden = ['Hidden'];
        $stored = [
            'Zed' => ['Plugin description' => ['name' => 'Zed']],
            'Hidden' => ['Plugin description' => ['name' => 'Aaa']],
            'Mid' => ['Plugin description' => ['name' => 'Mid', 'version' => '1']],
            'Twin' => ['Plugin description' => ['name' => 'Mid', 'version' => '9']],
            'Bare' => ['Other' => []],
        ];

        $listed = $pages->visiblePlugins($stored);

        $this->assertSame(['Bare', 'Twin', 'Zed'], array_column($listed, 'shortname'), 'a plugin with no description is listed by its folder, and the later of two of one name is listed');
        $this->assertSame('9', $listed[1]['Plugin description']['version']);
    }

    /**
     * Catches: a theme card that offers a preview picture that is not there, the built-in look being asked for one, and a theme with no directory being looked
     * for in whatever directory the server happens to run in.
     */
    public function testOnlyThemesWithAPreviewPictureAreListedAsHavingOne(): void
    {
        $pages = $this->pages();
        $this->site->previews = ['/themes/Alpha/'];
        $stored = [
            '' => ['Theme description' => ['name' => 'Idno 2026 (built in)', 'path' => '/themes/Alpha/']],
            'Alpha' => ['Theme description' => ['path' => '/themes/Alpha/']],
            'Beta' => ['Theme description' => ['path' => '/themes/Beta/']],
            'Gone' => ['Theme description' => []],
        ];

        $this->assertSame(['Alpha'], $pages->themesWithPreview($stored));
        $this->assertSame(['/themes/Alpha/', '/themes/Beta/'], $this->site->asked, 'a theme with no directory and the built-in look are never asked about');
    }

    /**
     * Choosing a theme stores the name the card posts (`default` for the built-in look), uninstalling goes back to the built-in look, and a name that is
     * no theme's, a list or an action that is none stores nothing. Catches: a request that is no theme's name switching the site to the built-in look.
     */
    public function testChoosingATheme(): void
    {
        $pages = $this->pages();
        $this->site->themes = ['Alpha'];

        foreach ([
            [['theme' => 'Alpha', 'action' => 'install'], 'Alpha'],
            [['theme' => 'default', 'action' => 'install'], 'default'],
            [['action' => 'install'], ''],
            [['theme' => 'Alpha', 'action' => 'uninstall'], ''],
        ] as [$fields, $stored]) {
            $this->site->changes = [];
            $answer = $pages->saveTheme(self::posted('/admin/themes/', $fields));
            $this->assertSame([['theme', $stored]], $this->site->changes, json_encode($fields));
            $this->assertSame('https://example.com/admin/themes/', $answer->headers->get('Location'));
        }
        foreach ([['theme' => 'Beta', 'action' => 'install'], ['theme' => ['Alpha'], 'action' => 'install'], ['theme' => '../Alpha', 'action' => 'install'], ['theme' => "Alpha\n", 'action' => 'install'], ['theme' => 'Alpha', 'action' => 'delete'], ['theme' => 'Alpha']] as $fields) {
            $this->site->changes = [];
            $answer = $pages->saveTheme(self::posted('/admin/themes/', $fields));
            $this->assertSame([], $this->site->changes, json_encode($fields));
            $this->assertSame('https://example.com/admin/themes/', $answer->headers->get('Location'));
        }
    }
    /**
     * A plugin the server's configuration keeps on cannot be switched off from the page: the answer says it is set in the configuration, nothing is stored and
     * the administrator is told. Catches: a page that says "The plugin was disabled." for a plugin that loads again at the next request.
     */
    public function testAPluginTheConfigurationKeepsOnCannotBeDisabled(): void
    {
        $pages = $this->pages();
        $this->site->plugins = ['Status'];
        $this->site->stored = ['Status'];
        $this->site->alwaysOn = ['Status'];

        $answer = $pages->savePlugin(self::posted('/admin/plugins/', ['plugin' => 'Status', 'plugin_action' => 'uninstall']));

        $decoded = json_decode((string) $answer->getContent(), true);
        $this->assertFalse($decoded['status']);
        $this->assertStringContainsString("server's configuration", $decoded['message']);
        $this->assertSame([], $this->site->changes, 'nothing was stored');
        $this->assertSame([[$decoded['message'], 'alert-danger']], $this->messages->messages);
    }

    /**
     * A plugin the server's configuration bars cannot be enabled, and its code is not read: no indexes are created for it. Catches: a barred plugin's entity
     * files being loaded, and its name stored, by a request the operator meant to refuse.
     */
    public function testAPluginTheConfigurationBarsCannotBeEnabledNorItsIndexesCreated(): void
    {
        $pages = $this->pages();
        $this->site->plugins = ['Barred'];
        $this->site->barred = ['Barred'];

        $answer = $pages->savePlugin(self::posted('/admin/plugins/', ['plugin' => 'Barred', 'plugin_action' => 'install']));

        $decoded = json_decode((string) $answer->getContent(), true);
        $this->assertFalse($decoded['status']);
        $this->assertStringContainsString("server's configuration", $decoded['message']);
        $this->assertSame([], $this->site->changes, 'nothing was stored and no indexes were created');
    }

    /**
     * A name that is exactly an entry of the stored list can always be taken off it, even when no directory has that spelling (a name stored in other letters
     * than its directory's, or a plugin whose directory is gone); enabling keeps the strict rule. Catches: an administrator unable to remove what is stored.
     */
    public function testAnExactStoredEntryCanBeRemovedWhetherOrNotItIsADirectory(): void
    {
        $pages = $this->pages();
        $this->site->stored = ['status', 'My_Plugin', '../x'];

        foreach (['My_Plugin', '../x'] as $odd) {
            $pages->savePlugin(self::posted('/admin/plugins/', ['plugin' => $odd, 'plugin_action' => 'uninstall']));
            $this->assertSame([['disable', $odd]], $this->site->changes, 'a stored entry in any spelling can be removed');
            $this->site->changes = [];
        }
        $this->assertSame([], array_intersect(['My_Plugin', '../x'], $this->site->asked), 'and it is never asked of the file system');

        $removed = $pages->savePlugin(self::posted('/admin/plugins/', ['plugin' => 'status', 'plugin_action' => 'uninstall']));
        $this->assertSame([['disable', 'status']], $this->site->changes);
        $this->assertSame(['action' => 'uninstall', 'status' => false], json_decode((string) $removed->getContent(), true), 'the double refuses to disable: the question was asked');

        $this->site->changes = [];
        $pages->savePlugin(self::posted('/admin/plugins/', ['plugin' => 'status', 'plugin_action' => 'install']));
        $this->assertSame([], $this->site->changes, 'a name in no directory is never enabled');

        $pages->savePlugin(self::posted('/admin/plugins/', ['plugin' => 'other', 'plugin_action' => 'uninstall']));
        $this->assertSame([], $this->site->changes, 'a name that is neither a directory nor stored changes nothing');
    }

    /**
     * The plugins page hands the template which plugins the server keeps on and which it bars, so the page says so in place of a button. Catches: a barred
     * plugin shown as always on (or with an Enable button), and a hidden plugin's name in the lists.
     */
    public function testThePluginsPageNamesTheOnesTheConfigurationKeepsOnAndBars(): void
    {
        $pages = $this->pages();
        $this->site->storedPlugins = ['On' => [], 'Off' => [], 'Free' => [], 'Hid' => []];
        $this->site->alwaysOn = ['On', 'Hid'];
        $this->site->barred = ['Off'];
        $this->site->hidden = ['Hid'];

        $pages->plugins(self::posted('/admin/plugins/', []));

        $vars = $this->drawer->templates[array_key_last($this->drawer->templates)][1];
        $this->assertSame(['On'], $vars['plugins_always_on']);
        $this->assertSame(['Off'], $vars['plugins_barred']);
    }

    /**
     * Choosing a theme while the server's configuration pins one is refused with a message and nothing is stored, and the themes page says which theme is in
     * use. Catches: a choice that appears to work and is overridden on every load, with nothing on the page to say why.
     */
    public function testChoosingAThemeWhileOneIsPinnedIsRefusedAndThePageSaysSo(): void
    {
        $pages = $this->pages();
        $this->site->themes = ['Alpha'];
        $this->site->pinned = true;

        $answer = $pages->saveTheme(self::posted('/admin/themes/', ['theme' => 'Alpha', 'action' => 'install']));

        $this->assertSame([], $this->site->changes);
        $this->assertSame('https://example.com/admin/themes/', $answer->headers->get('Location'));
        $this->assertCount(1, $this->messages->messages);
        $this->assertSame('alert-danger', $this->messages->messages[0][1], 'the refusal is an error message');

        $pages->themes(self::posted('/admin/themes/', []));
        $vars = $this->drawer->templates[array_key_last($this->drawer->templates)][1];
        $this->assertArrayHasKey('theme_pinned', $vars);

        $this->site->pinned = false;
        $pages->themes(self::posted('/admin/themes/', []));
        $this->assertArrayNotHasKey('theme_pinned', $this->drawer->templates[array_key_last($this->drawer->templates)][1], 'an unpinned site\'s page is as it was');
    }
}

/** What the plugins and themes pages ask the site, kept in memory. */
final class FakeExtensions implements Extensions
{
    /** @var list<string> */
    public array $plugins = [];

    /** Whether a plugin asked to be disabled was enabled (and so is disabled). */
    public bool $disables = false;

    /** @var list<string> */
    public array $themes = [];

    /** @var list<string> */
    public array $hidden = [];

    /** @var list<string> */
    public array $previews = [];

    public bool $indexesWork = true;

    /** @var list<string> */
    public array $stored = [];

    /** @var list<string> */
    public array $alwaysOn = [];

    /** @var list<string> */
    public array $barred = [];

    public bool $pinned = false;

    /** @var list<string> every name or directory the site was asked about */
    public array $asked = [];

    /** @var list<array{string, string}> */
    public array $changes = [];

    /** @var array<string, array<string, mixed>> */
    public array $storedPlugins = [];

    /** The plugins the test stored. */
    public function storedPlugins(): array
    {
        return $this->storedPlugins;
    }

    /** No plugin is loaded. */
    public function loadedPlugins(): array
    {
        return [];
    }

    /** Whether the test listed the plugin as hidden. */
    public function pluginIsHidden(string $name): bool
    {
        return in_array($name, $this->hidden, true);
    }

    /** Records the name and says whether the test listed it as an existing plugin. */
    public function pluginExists(string $name): bool
    {
        $this->asked[] = $name;

        return in_array($name, $this->plugins, true);
    }

    /** Whether the test listed the plugin as stored. */
    public function pluginIsStored(string $name): bool
    {
        return in_array($name, $this->stored, true);
    }

    /** Whether the test listed the plugin as always on. */
    public function pluginIsAlwaysOn(string $name): bool
    {
        return in_array($name, $this->alwaysOn, true);
    }

    /** Whether the test listed the plugin as barred. */
    public function pluginIsBarred(string $name): bool
    {
        return in_array($name, $this->barred, true);
    }

    /** Whether the test pinned a theme. */
    public function themeIsPinned(): bool
    {
        return $this->pinned;
    }

    /** Records the change and says it worked. */
    public function enablePlugin(string $name): bool
    {
        $this->changes[] = ['enable', $name];

        return true;
    }

    /** Records the change and answers with what the test set for disabling. */
    public function disablePlugin(string $name): bool
    {
        $this->changes[] = ['disable', $name];

        return $this->disables;
    }

    /** Records the change and answers with what the test set for the indexes. */
    public function reconcilePluginIndexes(string $name, ?string $directory = null): bool
    {
        $this->changes[] = ['indexes', $name];

        return $this->indexesWork;
    }

    /** No theme is stored. */
    public function storedThemes(): array
    {
        return [];
    }

    /** No theme is current: the built-in look. */
    public function currentTheme(): string
    {
        return '';
    }

    /** Records the name and says whether the test listed it as an existing theme. */
    public function themeExists(string $name): bool
    {
        $this->asked[] = $name;

        return in_array($name, $this->themes, true);
    }

    /** Records the directory and says whether the test listed it as having a preview. */
    public function themeHasPreview(string $directory): bool
    {
        $this->asked[] = $directory;

        return in_array($directory, $this->previews, true);
    }

    /** Records the theme chosen. */
    public function setTheme(string $name): void
    {
        $this->changes[] = ['theme', $name];
    }
}
