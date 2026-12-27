<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Queue\WorkerRestart;
use Idno\Http\Controller\Admin\Extensions;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Kernel\BrokenPlugins;
use Idno\Templating\TemplateTranslation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administration pages that switch code on and off: the plugins (each can be enabled or disabled) and the themes (one is chosen). The class asks for
 * an administrator, and a save for the form token, before an action runs, so nothing here checks who is asking (a browser session: a signed API request is
 * never one). Each is a settings page, so its Markdown form is a title and one line and a JSONP request is answered as HTML. A page that reads and a page
 * that saves are two actions on one address, the one that reads declared first.
 *
 * What a save may name is checked here before anything is stored: to enable a plugin or choose a theme the name is letters and digits only and must be a directory
 * the site has (`Extensions::pluginExists()`, `themeExists()`: found in the directory's own listing, never by building a path from the name); to disable a plugin
 * it must be exactly an entry of the stored list (`Extensions::pluginIsStored()`), so a name stored in other letters or of a plugin whose directory is gone can be taken
 * off. Anything else is a request that changes nothing: a name that is not text is no name. A plugin whose code could not be loaded (`BrokenPlugins`) is listed with the
 * reason and cannot be enabled. Enabling a plugin stores it, and its code runs from the next request (a running queue worker is told to start again, `WorkerRestart`); the indexes
 * it declares are created now, and a failure to create them is shown and never stops the plugin from being enabled. The stored settings are one
 * document, written whole by a save: a save made while another changed them can write the older version back.
 *
 * What the pages ask the site is the interface `Extensions`, so the controller is built and tested without the legacy application.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class ExtensionsController
{
    /** What a plugin or theme name is made of. */
    private const NAME = '/\A[a-zA-Z0-9]+\z/';

    /**
     * Keeps the services the administration pages for plugins and themes use.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Extensions $extensions,
        private readonly TemplateTranslation $translation,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
        private readonly BrokenPlugins $brokenPlugins,
        private readonly WorkerRestart $workers,
    )
    {
    }

    /**
     * The plugins: each with its description and a button that enables or disables it (a plugin the configuration keeps on has none), and the plugins
     * that could not be loaded, each with the reason (no button enables one; one on the stored list can be switched off).
     *
     * @param PageContext $page The request's page context
     * @return Response The plugins page
     */
    #[Route('/{lead}admin/plugins{slash}', name: 'idno_admin_plugins', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Plugins', settingsPage: true)]
    public function plugins(PageContext $page): Response
    {
        $stored = $this->extensions->storedPlugins();
        $broken = $this->brokenPlugins();

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Plugins'),
            'body' => $this->renderer->template('admin/plugins', [
                'plugins_stored' => $stored,
                'plugins_loaded' => $this->extensions->loadedPlugins(),
                'plugins_visible' => $this->visiblePlugins($stored),
                'plugins_always_on' => $this->pluginsWhere($stored, $this->extensions->pluginIsAlwaysOn(...)),
                'plugins_barred' => $this->pluginsWhere($stored, $this->extensions->pluginIsBarred(...)),
                'plugins_broken' => $broken,
                // On the stored list though maybe not loaded (one that broke): the page offers to switch it off.
                'plugins_on_list' => $this->pluginsWhere(array_fill_keys(array_keys($stored), []) + array_fill_keys(array_keys($broken), []), $this->extensions->pluginIsStored(...)),
            ]),
        ]);
    }

    /**
     * The plugins that could not be loaded and that the site does not hide: name => the reason, written for the administrator.
     *
     * @return array<string, string> The reason each plugin could not be loaded, by plugin name; empty when none failed
     */
    private function brokenPlugins(): array
    {
        return array_filter($this->brokenPlugins->all(), fn (string $name): bool => !$this->extensions->pluginIsHidden($name), ARRAY_FILTER_USE_KEY);
    }

    /**
     * The names of the listed plugins for which `$fact` is true: the page shows those with a note in place of a button.
     *
     * @param array<string, array<string, mixed>> $stored what `Extensions::storedPlugins()` gave
     * @param \Closure(string): bool $fact the test of a plugin, given its short name
     *
     * @return list<string> The short names of the plugins for which the test is true, in the order of `$stored`
     */
    private function pluginsWhere(array $stored, \Closure $fact): array
    {
        $names = [];
        foreach (array_keys($stored) as $shortname) {
            if (!$this->extensions->pluginIsHidden((string) $shortname) && $fact((string) $shortname)) {
                $names[] = (string) $shortname;
            }
        }

        return $names;
    }

    /**
     * The plugins the page lists, in the order it lists them: the ones the site does not hide, each with its `shortname`, by name (two plugins of one
     * name are listed once: the later one).
     *
     * @param array<string, array<string, mixed>> $stored what `Extensions::storedPlugins()` gave
     *
     * @return list<array<string, mixed>> The stored description of each listed plugin, with its `shortname` added
     */
    public function visiblePlugins(array $stored): array
    {
        $listed = [];
        foreach ($stored as $shortname => $plugin) {
            if (!$this->extensions->pluginIsHidden((string) $shortname)) {
                $plugin['shortname'] = $shortname;
                $listed[(string) ($plugin['Plugin description']['name'] ?? $shortname)] = $plugin;
            }
        }
        ksort($listed);

        return array_values($listed);
    }

    /**
     * Enables or disables a plugin for the page's script, which reads the answer: JSON `{"action", "status"[, "message"]}`, always a 200, with status
     * true when the plugin was switched and false when nothing was (a name that is no plugin's, an action that is none, a plugin that was not enabled).
     * The administrator is told on the next page. The script's own request is never redirected.
     *
     * @param PageContext $page The request's page context; its `plugin` input names the plugin and `plugin_action` is `install` or `uninstall`
     * @return Response The JSON answer
     */
    #[Route('/{lead}admin/plugins{slash}', name: 'idno_admin_plugins_save', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Plugins', settingsPage: true, methods: ['POST'])]
    public function savePlugin(PageContext $page): Response
    {
        $name = $page->input('plugin');
        $action = $page->input('plugin_action');
        $action = is_string($action) ? $action : null;

        if (is_string($name)) {
            // Taking a name off the stored list needs only that the list has that exact entry, whatever its spelling: the name then reaches nothing
            // but that comparison, so an administrator can always remove what is stored. Enabling needs a plugin that is a directory of that exact name.
            $mayRemove = $action === 'uninstall' && ($this->extensions->pluginIsStored($name) || (preg_match(self::NAME, $name) === 1 && $this->extensions->pluginExists($name)));
            if ($mayRemove) {
                if ($this->extensions->pluginIsAlwaysOn($name)) {
                    return $this->refused($action, $this->translation->translate("This plugin is always on in the server's configuration, so it cannot be disabled here."));
                }
                if ($this->extensions->disablePlugin($name)) {
                    $this->workers->request();

                    return $this->answer($action, $this->translation->translate('The plugin was disabled.'));
                }
            }
            if ($action === 'install' && preg_match(self::NAME, $name) === 1 && $this->extensions->pluginExists($name)) {
                if ($this->extensions->pluginIsBarred($name)) {
                    return $this->refused($action, $this->translation->translate("This plugin is turned off in the server's configuration, so it cannot be enabled here."));
                }
                if ($this->brokenPlugins->has($name)) {
                    return $this->refused($action, $this->translation->translate('This plugin could not be loaded, so it cannot be enabled. The plugins page says why.'));
                }
                if ($this->extensions->enablePlugin($name)) {
                    // A queue worker that is running has the plugins of when it started: it is told to start again
                    $this->workers->request();
                    if (!$this->extensions->reconcilePluginIndexes($name)) {
                        $this->messages->addError($this->translation->translate('The plugin was enabled, but the indexes it declares could not be created. The site works without them; the error was logged.'));
                    }

                    return $this->answer($action, $this->translation->translate('The plugin was enabled.'));
                }
            }
        }

        return new JsonResponse(['action' => $action, 'status' => false], 200, ['X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * A change the server's configuration forbids: nothing is stored, and the answer and the next page say why.
     *
     * @param string|null $action The action that was asked for, repeated in the answer
     * @param string $message Why the change is refused, shown to the administrator
     * @return JsonResponse The JSON answer, with status false and the message
     */
    private function refused(?string $action, string $message): JsonResponse
    {
        $this->messages->addError($message);

        return new JsonResponse(['action' => $action, 'status' => false, 'message' => $message], 200, ['X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * The JSON answer for a change that worked: it repeats the action, has status true and the message, which is also kept for the next page.
     */
    private function answer(?string $action, string $message): JsonResponse
    {
        $this->messages->add($message);

        return new JsonResponse(['action' => $action, 'status' => true, 'message' => $message], 200, ['X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * The themes: the active one first, each with a button that chooses it.
     *
     * @param PageContext $page The request's page context
     * @return Response The themes page
     */
    #[Route('/{lead}admin/themes{slash}', name: 'idno_admin_themes', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Themes', settingsPage: true)]
    public function themes(PageContext $page): Response
    {
        $stored = $this->extensions->storedThemes();
        $vars = [
            'themes_stored' => $stored,
            'theme' => $this->extensions->currentTheme(),
            'themes_with_preview' => $this->themesWithPreview($stored),
        ];
        if ($this->extensions->themeIsPinned()) {
            $vars['theme_pinned'] = true;
        }

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Themes'),
            'body' => $this->renderer->template('admin/themes', $vars),
        ]);
    }

    /**
     * The themes that have a `preview.png` in their directory (the built-in look, `default`, has its own picture).
     *
     * @param array<string, array<string, mixed>> $stored what `Extensions::storedThemes()` gave
     *
     * @return list<string> The names of the themes with a preview picture (`default` is never among them)
     */
    public function themesWithPreview(array $stored): array
    {
        $themes = [];
        foreach ($stored as $shortname => $theme) {
            // As the card names it: the built-in look (no folder) is `default`
            $name = empty($shortname) ? 'default' : (string) $shortname;
            $path = $theme['Theme description']['path'] ?? '';
            if ($name !== 'default' && is_string($path) && $path !== '' && $this->extensions->themeHasPreview($path)) {
                $themes[] = $name;
            }
        }

        return $themes;
    }

    /**
     * Chooses a theme and returns to the themes page. `install` chooses the named theme (`default`, or no name at all, is the built-in look) and
     * `uninstall` goes back to the built-in look; a name that is no theme's, a name that is not text and an action that is none change nothing. A theme
     * the configuration pins cannot be chosen from the page: the request is refused with a message and nothing is stored.
     *
     * @param PageContext $page The request's page context; its `theme` input names the theme and `action` is `install` or `uninstall`
     * @return Response A redirect to the themes page
     */
    #[Route('/{lead}admin/themes{slash}', name: 'idno_admin_themes_save', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Themes', settingsPage: true, methods: ['POST'])]
    public function saveTheme(PageContext $page): Response
    {
        $name = $page->input('theme') ?? '';
        $action = $page->input('action');

        $named = is_string($name) && (
            $name === '' || $name === 'default'
            || (preg_match(self::NAME, $name) === 1 && $this->extensions->themeExists($name))
        );
        if ($named && $this->extensions->themeIsPinned()) {
            $this->messages->addError($this->translation->translate("The theme is set in the server's configuration, so it cannot be changed here."));
        } elseif ($named) {
            if ($action === 'install') {
                $this->extensions->setTheme($name);
            } elseif ($action === 'uninstall') {
                $this->extensions->setTheme('');
            }
        }

        return $this->renderer->redirect($page, $this->addresses->configuredUrl() . 'admin/themes/');
    }
}
