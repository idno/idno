<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Idno\Core\EventDispatcher;
use Idno\Core\Idno;

/**
 * Test-environment only: the configurator of the legacy event dispatcher (config/services_test.php), which installs
 * the recorders and stand-ins that are inert unless their environment variable is set (EventRecorder, AuthHook, PageEventRecorder),
 * and registers the legacy pages of the Legacy pages plugin's tests on every site of the test environment, the rig's included (pages under `/_test/`
 * that nothing links to, answered only while that plugin is on).
 */
final class TestEventHooks
{
    /**
     * Installs the test recorders and the test-only pages on the dispatcher, and the test catalogues and routes the environment variables ask for.
     */
    public static function install(EventDispatcher $dispatcher): void
    {
        EventRecorder::install($dispatcher);
        AuthHook::install($dispatcher);
        PageEventRecorder::install($dispatcher);
        WebSubRecorder::install($dispatcher);
        RegistrationEventHook::install($dispatcher);
        // A plugin's legacy page that only answers (LegacyPlainPage, LegacyForwardPage, ClaimingPage at `/_test/legacy-claim`): served only while the
        // Legacy pages plugin is on, the 404 otherwise
        $dispatcher->addListener('plugins/loaded', static function (): void {
            Idno::site()->routes()->addRoute('/_test/legacy-plain/?', LegacyPlainPage::class);
            Idno::site()->routes()->addRoute('/_test/legacy-claim/?', ClaimingPage::class);
            Idno::site()->routes()->addRoute('/_test/legacy-forward/?', LegacyForwardPage::class);
        });
        // The legacy page the drawing tests compare a controller's answer with, in each directory that has a shell of its own (served only while the Legacy
        // pages plugin is on)
        $dispatcher->addListener('plugins/loaded', static function (): void {
            foreach (['_test/site-page/' => LegacyDrawPage::class, 'admin/_test-site-page/' => LegacyAdminDrawPage::class, 'account/_test-site-page/' => LegacyAccountDrawPage::class] as $directory => $page) {
                Idno::site()->routes()->addRoute('/' . $directory . 'draw-legacy/?', $page);
            }
        });
        // With IDNO_TEST_TRANSLATIONS (JSON: locale => {string => translation}) a catalogue of those strings for each locale (TestCatalogue)
        $translations = getenv('IDNO_TEST_TRANSLATIONS');
        if (is_string($translations) && $translations !== '') {
            $dispatcher->addListener('plugins/loaded', static function () use ($translations): void {
                $catalogues = json_decode($translations, true);
                foreach (is_array($catalogues) ? $catalogues : [] as $locale => $strings) {
                    Idno::site()->language()->register(new TestCatalogue((string) $locale, is_array($strings) ? $strings : []));
                }
            });
        }
        // With IDNO_TEST_ROUTED=1 the page routed by the table (RoutedFixtureController): a placeholder at an address that holds a stored setting (the
        // permalink structure is one)
        if (getenv('IDNO_TEST_ROUTED') === '1') {
            $dispatcher->addListener('plugins/loaded', static function (): void {
                $word = Idno::site()->config()->test_routed_word;
                Idno::site()->routes()->addRoute('/_test/routed/' . (is_string($word) && $word !== '' ? $word : 'word') . '/:id/?', RoutedPlaceholder::class);
            });
        }
        // With IDNO_TEST_CLAIM_ROUTES the registrations of a plugin's pages, on `plugins/loaded` (the first event the boot fires after every plugin's
        // registerPages()):
        //   login-hijack   a plugin's hijackRoute() of the login page's address, for ClaimingPage (a legacy page)
        //   broad          a plugin's hijackRoute() of a pattern that matches every address, `/(.*)`, and its addRoute() of `/:id/?`, for ClaimingPage
        //   content-pages  a third-party content type's own edit page (ThirdPartyEditPage, a legacy page) at `/thirdparty/edit/?`, a content type that opts
        //                  in to the site's form and delete (OptedInContentType, with addContentEditRoute() and addContentDeleteRoute()), and a plugin's
        //                  addRoute() of the status form's own pattern, after the Status plugin's
        $claim = getenv('IDNO_TEST_CLAIM_ROUTES');
        if (is_string($claim) && $claim !== '') {
            $dispatcher->addListener('plugins/loaded', static function () use ($claim): void {
                $routes = Idno::site()->routes();
                match ($claim) {
                    'login-hijack' => $routes->hijackRoute('/session/login', ClaimingPage::class),
                    'broad' => [$routes->hijackRoute('/(.*)', ClaimingPage::class), $routes->addRoute('/:id/?', ClaimingPage::class)],
                    'content-pages' => [
                        $routes->addRoute('/thirdparty/edit/?', ThirdPartyEditPage::class),
                        $routes->addContentEditRoute('/optedin/edit/?', OptedInContentType::class),
                        $routes->addContentEditRoute('/optedin/edit/:id/?', OptedInContentType::class),
                        $routes->addContentDeleteRoute('/optedin/delete/:id/?', OptedInContentType::class),
                        $routes->addRoute('/status/edit/?', ThirdPartyEditPage::class),
                    ],
                    default => null,
                };
            });
        }
        // With IDNO_TEST_PERMALINK_ROUTES=third-party a plugin's addRoute() of a pattern of its own for the permalink page itself, on `plugins/loaded`
        $permalinkRoutes = getenv('IDNO_TEST_PERMALINK_ROUTES');
        if ($permalinkRoutes === 'third-party') {
            $dispatcher->addListener('plugins/loaded', static function (): void {
                Idno::site()->routes()->addRoute('/widget/:id/.*', '\Idno\Pages\Entity\View');
            });
        }
        // With IDNO_TEST_HOMEPAGE_LISTENERS (a comma-separated list) listeners of the home page's replacement event (`homepage/replace`), with the
        // priorities that put them before (10) and after (-10, -20) the StaticPages plugin's own (0), and a public route for the home page:
        //   first        sets the Response `FIRST-LISTENER-PAGE`
        //   late         sets the Response `LATE-LISTENER-PAGE`
        //   erase        sets `false` (what a listener that gives its default does)
        //   nonresponse  sets the string `NOT-A-RESPONSE` and then an array
        //   throw        throws a RuntimeException `the homepage listener broke`
        //   public       a plugin's addPublicRoute() of the home page, which a private site then lets a visitor reach
        $homepage = getenv('IDNO_TEST_HOMEPAGE_LISTENERS');
        if (is_string($homepage) && $homepage !== '') {
            $modes = explode(',', $homepage);
            $dispatcher->addListener('plugins/loaded', static function () use ($modes): void {
                $events = Idno::site()->events();
                if (in_array('public', $modes, true)) {
                    Idno::site()->routes()->addPublicRoute('Idno\Pages\Homepage');
                }
                if (in_array('first', $modes, true)) {
                    $events->addListener('homepage/replace', static function (\Idno\Core\Event $event): void {
                        $event->setResponse(new \Symfony\Component\HttpFoundation\Response('FIRST-LISTENER-PAGE'));
                    }, 10);
                }
                if (in_array('nonresponse', $modes, true)) {
                    $events->addListener('homepage/replace', static function (\Idno\Core\Event $event): void {
                        $event->setResponse('NOT-A-RESPONSE');
                        $event->setResponse(['NOT-A-RESPONSE']);
                    }, 10);
                }
                if (in_array('throw', $modes, true)) {
                    $events->addListener('homepage/replace', static function (): void {
                        throw new \RuntimeException('the homepage listener broke');
                    }, 10);
                }
                if (in_array('late', $modes, true)) {
                    $events->addListener('homepage/replace', static function (\Idno\Core\Event $event): void {
                        $event->setResponse(new \Symfony\Component\HttpFoundation\Response('LATE-LISTENER-PAGE'));
                    }, -10);
                }
                if (in_array('erase', $modes, true)) {
                    $events->addListener('homepage/replace', static function (\Idno\Core\Event $event): void {
                        $event->setResponse(false);
                    }, -20);
                }
            });
        }
        // With IDNO_TEST_REFUSE_PRIVATE_SITE=1 a listener of `site/walledgarden/check` that says the site may not be made private (what a plugin that
        // limits the site's privacy does): the site settings page then does not save the setting. Inert otherwise.
        if (getenv('IDNO_TEST_REFUSE_PRIVATE_SITE') === '1') {
            $dispatcher->addListener('site/walledgarden/check', static function (\Idno\Core\Event $event): void {
                $event->setResponse(false);
            });
        }
        // With IDNO_TEST_RECORD_ADMIN_SAVE=<file> a listener of `admin/home/save` (fired by the site settings save) that appends to the file one JSON line of the
        // site's address, host and path and its title as the configuration holds them while the event runs. Inert otherwise.
        $adminSave = getenv('IDNO_TEST_RECORD_ADMIN_SAVE');
        if (is_string($adminSave) && $adminSave !== '') {
            $dispatcher->addListener('admin/home/save', static function () use ($adminSave): void {
                $config = Idno::site()->config();
                file_put_contents($adminSave, json_encode(['url' => $config->url, 'host' => $config->host, 'path' => $config->path, 'title' => $config->title]) . "\n", FILE_APPEND | LOCK_EX);
            });
        }
        // With IDNO_TEST_DRAW_HEADERS=1 a directory of templates that send headers while a page is drawn: an extension of `shell/headers`
        // and a third-party `json` shell (SitePageDrawingHeadersTest). Inert otherwise.
        if (getenv('IDNO_TEST_DRAW_HEADERS') === '1') {
            $dispatcher->addListener('plugins/loaded', static function (): void {
                \Idno\Core\Bonita\Main::additionalPath(__DIR__ . '/DrawHeaders');
                Idno::site()->template()->extendTemplate('shell/headers', 'tests/draw-headers');
            });
        }
    }
}
