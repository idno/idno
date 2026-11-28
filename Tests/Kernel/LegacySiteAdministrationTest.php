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
            'latest' => $admin->latestBuild(),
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
        $this->assertNull($out['latest'], 'the test client refuses a request to GitHub, so nothing is reported');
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
}
