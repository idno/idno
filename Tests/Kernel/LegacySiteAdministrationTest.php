<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\PrivateSiteTestCase;

/**
 * What the administration pages ask the site (`Idno\Legacy\LegacySiteAdministration`), on a site of the test's own, each method against the legacy
 * expression it wraps. The adapter holds facts only: which of them is a problem is `DiagnosticsChecks`' (a unit test).
 */
final class LegacySiteAdministrationTest extends PrivateSiteTestCase
{
    private const SEED = <<<'PHP'
    $site = \Idno\Core\Idno::site();
    $admin = new \Idno\Legacy\LegacySiteAdministration();
    PHP;

    /** Catches: the version check's request keeping the administrator's PHP session open (and its lock) while it waits for the project. */
    public function testReleasingTheSessionClosesIt(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $session = \Idno\Core\Idno::container()->get(\Idno\Security\NativeSession::class);
        $session->start(null);
        $before = $session->isActive();
        $admin->releaseSession();

        return [$before, $session->isActive()];
        PHP);

        $this->assertSame([true, false], $out);
    }

    /** Catches: the welcome page's links drawn from something other than the site's content types, mail setting and queue. */
    public function testWhatTheWelcomePageNeeds(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $first = '';
        foreach (\Idno\Common\ContentType::getRegistered() as $type) {
            if (!empty($type->createable)) {
                $first = (string) $type->getEditURL();
                break;
            }
        }
        $before = $admin->mailIsSetUp();
        $site->config()->smtp_host = 'mail.example.test';

        return [
            'compose' => [$admin->firstComposeUrl(), $first],
            'mailBefore' => $before,
            'mailAfter' => $admin->mailIsSetUp(),
            'queue' => [$admin->queueIsAsynchronous(), $site->queue()->isAsynchronous()],
        ];
        PHP);

        $this->assertSame($out['compose'][1], $out['compose'][0]);
        $this->assertNotSame('', $out['compose'][0]);
        $this->assertFalse($out['mailBefore']);
        $this->assertTrue($out['mailAfter']);
        $this->assertSame($out['queue'][1], $out['queue'][0]);
    }

    /** Catches: a statistics report that is no report answering with something, or the named report missing the listeners' additions. */
    public function testTheStatistics(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $site->events()->addListener('statistics/gather', static function (\Idno\Core\Event $e): void {
            $stats = $e->response();
            if (($e->data()['report'] ?? '') === 'Extra') {
                $stats['Extra'] = ['One' => 1];
            }
            $e->setResponse($stats);
        });

        return [
            'all' => array_keys($admin->statistics('')),
            'basic' => array_keys($admin->statistics('Basic')),
            'extra' => array_keys($admin->statistics('Extra')),
            'none' => $admin->statistics('NoSuchReport'),
            'legacy' => array_keys(\Idno\Core\Statistics::gather(null)),
        ];
        PHP);

        $this->assertSame($out['legacy'], $out['all']);
        $this->assertSame(['Basic'], $out['basic']);
        $this->assertSame(['Extra'], $out['extra']);
        $this->assertSame([], $out['none']);
    }

    /** Catches: a fact of the server's (release, HTTPS, PHP, extensions, settings records, the upload folder) answered from the wrong place. */
    public function testTheFactsTheDiagnosticsChecksReadAreTheSitesOwn(): void
    {
        $upload = $this->uploadDirectory();
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $folder = $admin->uploadFolder();
        $site->config()->uploadpath = '/no/such/folder/for/the/test';
        $missing = $admin->uploadFolder();
        $site->config()->uploadpath = '';
        $none = $admin->uploadFolder();

        return [
            'build' => [$admin->build(), (string) \Idno\Core\Version::build()],
            'packaged' => [$admin->isPackaged(), (bool) \Idno\Core\Version::get('revision')],
            'secure' => [$admin->isSecure(), \Idno\Common\Page::isSSL()],
            'php' => $admin->phpVersion(),
            'extensions' => [$admin->isExtensionLoaded('json'), $admin->isExtensionLoaded('no_such_extension')],
            'configs' => [$admin->configRecordCount(), count($site->db()->getRecords([], [], PHP_INT_MAX, 0, 'config'))],
            'filesystem' => [$admin->filesystem(), (string) $site->config()->filesystem],
            'folder' => $folder,
            'missing' => $missing,
            'none' => $none,
            'version' => $admin->version(),
            'installed' => [$admin->installedVersion(), \Idno\Core\Version::version()],
        ];
        PHP);

        $this->assertSame($out['build'][1], $out['build'][0]);
        $this->assertSame($out['packaged'][1], $out['packaged'][0]);
        $this->assertSame($out['secure'][1], $out['secure'][0]);
        $this->assertSame(PHP_VERSION, $out['php']);
        $this->assertSame([true, false], $out['extensions']);
        $this->assertSame($out['configs'][1], $out['configs'][0]);
        $this->assertSame($out['filesystem'][1], $out['filesystem'][0]);
        $this->assertSame(['configured' => true, 'resolved' => rtrim((string) realpath($upload), '/') . '/', 'directory' => true, 'readable' => true, 'writable' => true], $out['folder']);
        $this->assertSame(['configured' => true, 'resolved' => null, 'directory' => false, 'readable' => false, 'writable' => false], $out['missing']);
        $this->assertSame(['configured' => false, 'resolved' => null, 'directory' => false, 'readable' => false, 'writable' => false], $out['none']);
        $this->assertMatchesRegularExpression('/\A\S+\+\S+\z/', $out['version']);
        $this->assertSame($out['installed'][1], $out['installed'][0]);
    }

    /** Catches: a plugin's check or report text never reaching the page, and a listener that answers nonsense taking the whole page down. */
    public function testTheListenersOfTheChecksAndTheReportAreHeard(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $basics = ['status' => 'Ok', 'report' => []];
        $site->events()->addListener('diagnostics/basics', static function (\Idno\Core\Event $e): void {
            $b = $e->response();
            $b['report']['plugin'] = ['status' => 'Warning', 'message' => 'x'];
            $e->setResponse($b);
        });
        $added = $admin->filterBasics($basics);
        $site->events()->addListener('diagnostics/basics', static function (\Idno\Core\Event $e): void {
            $e->setResponse('not a list');
        });
        $nonsense = $admin->filterBasics($basics);
        $site->events()->addListener('diagnostics/report', static function (\Idno\Core\Event $e): void {
            $e->setResponse($e->response() . 'plugin text');
        });

        return ['added' => array_keys($added['report']), 'nonsense' => $nonsense, 'report' => $admin->filterDiagnosticsReport('report: ')];
        PHP);

        $this->assertSame(['plugin'], $out['added']);
        $this->assertSame(['status' => 'Ok', 'report' => []], $out['nonsense']);
        $this->assertSame('report: plugin text', $out['report']);
    }

    /** Catches: the report printing something other than the running configuration and the session (what it redacts before printing). */
    public function testTheConfigurationAndSessionTheReportPrints(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $_SESSION['a_key'] = 'a value';
        $shown = $admin->configurationForDiagnosticsReport();

        return [
            'keys' => array_keys($shown),
            'config' => $shown['config'] === (array) $site->config()->config,
            'ini' => $shown['ini_config'] === (array) $site->config()->ini_config,
            'session' => $admin->sessionForDiagnosticsReport()['a_key'] ?? null,
        ];
        PHP);

        $this->assertSame(['config', 'ini_config'], $out['keys']);
        $this->assertTrue($out['config']);
        $this->assertTrue($out['ini']);
        $this->assertSame('a value', $out['session']);
    }
    /** Catches: the privacy box being offered, or saved, on the word of anything but the listeners of the check and the site's own setting. */
    public function testWhetherTheSiteMayBeMadePrivateAndIsPrivate(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $may = [$admin->canMakeSitePrivate(), $site->config()->canMakeSitePrivate()];
        $site->events()->addListener('site/walledgarden/check', static function (\Idno\Core\Event $e): void {
            $e->setResponse(false);
        });
        $refused = [$admin->canMakeSitePrivate(), $site->config()->canMakeSitePrivate()];
        $site->config()->walled_garden = true;
        $private = [$admin->isSitePrivate(), (bool) $site->config()->walled_garden];
        $site->config()->walled_garden = false;

        return ['may' => $may, 'refused' => $refused, 'private' => $private, 'open' => $admin->isSitePrivate()];
        PHP);

        $this->assertSame([true, true], $out['may']);
        $this->assertSame([false, false], $out['refused']);
        $this->assertSame([true, true], $out['private']);
        $this->assertFalse($out['open']);
    }

    /**
     * Catches: the listeners of `admin/home/save` not seeing the settings the form set (or being given data), and what they set not being stored with
     * the rest.
     */
    public function testTheListenersOfTheSaveSeeTheFormsSettingsAndWhatTheySetIsStored(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $seen = [];
        $site->events()->addListener('admin/home/save', static function (\Idno\Core\Event $e) use ($site, &$seen): void {
            $seen = ['title' => $site->config()->title, 'url' => $site->config()->url, 'data' => $e->data()];
            $site->config()->listener_setting = 'set by a listener';
        });
        $saved = $admin->saveSiteSettings(['title' => 'A Saved Title', 'open_registration' => true, 'items_per_page' => 7]);
        $url = $site->config()->url;
        $stored = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findLatest('config');

        return ['saved' => $saved, 'seen' => $seen, 'url' => $url, 'stored' => [$stored['title'] ?? null, $stored['open_registration'] ?? null, $stored['items_per_page'] ?? null, $stored['listener_setting'] ?? null]];
        PHP);

        $this->assertTrue($out['saved']);
        $this->assertSame('A Saved Title', $out['seen']['title'], 'the listeners see the settings as the form set them');
        $this->assertSame($out['url'], $out['seen']['url'], 'and the site\'s own address');
        $this->assertSame([], $out['seen']['data'], 'the event carries no data');
        $this->assertSame(['A Saved Title', true, 7, 'set by a listener'], $out['stored'], 'what a listener set is stored too');
    }

    /** Catches: the home page settings form drawn from other content types than the site has, or from names it cannot read back. */
    public function testTheContentTypesTheHomePageSettingsKnow(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $registered = \Idno\Common\ContentType::getRegistered();
        $names = $admin->registeredContentTypeNames();
        $before = $admin->homepageContentTypeClasses();
        $saved = $admin->saveHomepageContentTypes([$names[1], 'no-such-type', $names[0]]);
        $chosen = $admin->homepageContentTypeClasses();
        $legacy = $site->config()->getHomepageContentTypes();
        $stored = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findLatest('config')['default_feed_content'] ?? 'missing';
        $cleared = $admin->saveHomepageContentTypes(false);

        return [
            'types' => $admin->contentTypes() === array_values($registered),
            'classes' => [$admin->registeredContentTypeClasses(), array_values(array_map(static fn ($t) => $t->getEntityClass(), $registered))],
            'names' => [$names, array_values(\Idno\Common\ContentType::getRegisteredCategorySlugs())],
            'before' => $before,
            'saved' => $saved,
            'chosen' => [$chosen, array_values($legacy)],
            'stored' => [$stored],
            'cleared' => [$cleared, $admin->homepageContentTypeClasses()],
            'firstTwo' => [$registered[1]->getEntityClass(), $registered[0]->getEntityClass()],
        ];
        PHP);

        $this->assertTrue($out['types']);
        $this->assertSame($out['classes'][1], $out['classes'][0]);
        $this->assertSame($out['names'][1], $out['names'][0]);
        $this->assertGreaterThanOrEqual(3, count($out['names'][0]));
        $this->assertSame([], $out['before'], 'no choice is stored on a new site');
        $this->assertTrue($out['saved']);
        $this->assertSame($out['chosen'][1], $out['chosen'][0]);
        $this->assertSame($out['firstTwo'], $out['chosen'][0], 'the classes of the names saved, a name that is no type having none');
        $this->assertSame([[$out['names'][0][1], 'no-such-type', $out['names'][0][0]]], $out['stored'], 'the names are stored as given: choosing among them is the page\'s');
        $this->assertSame([true, []], $out['cleared']);
    }
    /**
     * Catches: the settings page saying nothing about a hub the site does not use because it is shown the checked value, and the report's text scrub
     * missing the real session id.
     */
    public function testTheStoredHubAndTheSessionIdAreAsTheSiteHoldsThem(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $site->config()->hub = "https://hub.example/\r\nbad";
        $bad = [$admin->storedHub(), $site->config()->getHub(), (new \Idno\Legacy\LegacyTemplateHelpers())->setting('hub')];
        $site->config()->hub = 'https://hub.example/ok';
        $site->config()->items_per_page = 5000;
        $helpers = new \Idno\Legacy\LegacyTemplateHelpers();

        return [
            'bad' => $bad,
            'good' => [$admin->storedHub(), $helpers->setting('hub')],
            'session' => [$admin->sessionIdForDiagnosticsReport(), \Idno\Core\Idno::container()->get(\Idno\Security\NativeSession::class)->id()],
        ];
        PHP);

        $this->assertSame(["https://hub.example/\r\nbad", '', ''], $out['bad'], 'stored as it is, used as nothing');
        $this->assertSame(['https://hub.example/ok', 'https://hub.example/ok'], $out['good']);
        $this->assertSame($out['session'][1], $out['session'][0]);
    }
}
