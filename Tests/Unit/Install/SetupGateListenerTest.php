<?php

declare(strict_types=1);

namespace Tests\Unit\Install;

use Idno\Config\BootConfig;
use Idno\Install\AdministratorDetails;
use Idno\Install\FirstAdministrator;
use Idno\Install\InstallPaths;
use Idno\Install\SetupGateListener;
use Idno\Install\SetupToken;
use Idno\Kernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The setup gate once the site has an administrator: it removes the marker, and the request goes on. When the marker
 * cannot be removed (it was written by `idno:setup:link` run as a user whose folder the web server cannot write), every
 * request asks the database whether the site has an administrator: that is said in the log, once in a process, with what
 * to do, so that the cost is not silent.
 */
final class SetupGateListenerTest extends TestCase
{
    use TemporaryRoot;

    protected function setUp(): void
    {
        $this->makeRoot();
    }

    protected function tearDown(): void
    {
        \Idno\Translation\CatalogueLoader::forget();
        $this->removeRoot();
    }

    private function listener(\Psr\Log\LoggerInterface $logger, int &$asked, bool $hasAdministrator = true): SetupGateListener
    {
        $kernel = new class('test', true, false, $this->root) extends Kernel {
            public function __construct(string $environment, bool $debug, bool $bootLegacy, private readonly string $project)
            {
                parent::__construct($environment, $debug, $bootLegacy);
            }

            public function legacyBooted(): bool
            {
                return true;
            }

            public function getProjectDir(): string
            {
                return $this->project;
            }
        };
        $administrator = new class($asked, $hasAdministrator) implements FirstAdministrator {
            public function __construct(private int &$asked, private readonly bool $exists)
            {
            }

            public function administratorExists(): bool
            {
                ++$this->asked;

                return $this->exists;
            }

            public function problems(AdministratorDetails $details): array
            {
                return [];
            }

            public function create(AdministratorDetails $details, string $siteTitle): string
            {
                throw new \LogicException('not here');
            }

            public function signIn(string $uuid): void
            {
            }
        };

        return new SetupGateListener($kernel, new SetupToken(new InstallPaths($this->root)), new BootConfig([], false), static fn (): FirstAdministrator => $administrator, static fn (): \Psr\Log\LoggerInterface => $logger);
    }

    private function event(): RequestEvent
    {
        $kernel = $this->createStub(HttpKernelInterface::class);

        return new RequestEvent($kernel, Request::create('https://example.com/'), HttpKernelInterface::MAIN_REQUEST);
    }

    private function logger(): object
    {
        return new class extends \Psr\Log\AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = $level . ': ' . $message;
            }
        };
    }

    public function testTheMarkerIsRemovedOnceTheSiteHasAnAdministrator(): void
    {
        (new SetupToken(new InstallPaths($this->root)))->issue('Ada');
        $asked = 0;
        $logger = $this->logger();
        $listener = $this->listener($logger, $asked);

        $listener->onKernelRequest($this->event());
        $listener->onKernelRequest($this->event());

        self::assertFileDoesNotExist($this->root . '/configuration/setup-pending');
        self::assertSame(1, $asked, 'asked once: with the marker gone, nothing is asked');
        self::assertSame([], $logger->lines);
    }

    /**
     * Catches: the "create your account" step and the "being set up" page staying English on a server whose installer was translated: the
     * person who has just installed in their language, and a stranger who arrives meanwhile, each read the page in the browser's language.
     */
    public function testTheSetupStepAndTheWaitingPageAreInTheBrowsersLanguage(): void
    {
        mkdir($this->root . '/languages/qaa/LC_MESSAGES', 0755, true);
        copy(__DIR__ . '/fixtures/languages/qaa/LC_MESSAGES/idno.po', $this->root . '/languages/qaa/LC_MESSAGES/idno.po');
        $token = (new SetupToken(new InstallPaths($this->root)))->issue('Ada');
        $asked = 0;
        $listener = $this->listener($this->logger(), $asked, false);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $owner = new RequestEvent($kernel, Request::create('https://example.com/_setup/', 'GET', [], [SetupToken::COOKIE => $token], [], ['HTTP_ACCEPT_LANGUAGE' => 'qaa']), HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelRequest($owner);
        $stranger = new RequestEvent($kernel, Request::create('https://example.com/', 'GET', [], [], [], ['HTTP_ACCEPT_LANGUAGE' => 'qaa']), HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelRequest($stranger);

        self::assertStringContainsString('<html lang="qaa">', (string) $owner->getResponse()?->getContent());
        self::assertStringContainsString('QAA-ACCOUNT', (string) $owner->getResponse()?->getContent());
        self::assertSame(503, $stranger->getResponse()?->getStatusCode());
        self::assertStringContainsString('<html lang="qaa">', (string) $stranger->getResponse()?->getContent());
    }

    public function testAMarkerThatCannotBeRemovedIsLoggedOnceInAProcessWithTheFix(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root can remove the file whatever the folder allows.');
        }
        (new SetupToken(new InstallPaths($this->root)))->issue('Ada');
        chmod($this->root . '/configuration', 0555);
        $asked = 0;
        $logger = $this->logger();
        $listener = $this->listener($logger, $asked);
        try {
            $listener->onKernelRequest($this->event());
            $listener->onKernelRequest($this->event());
            $this->listener($logger, $asked)->onKernelRequest($this->event());
        } finally {
            chmod($this->root . '/configuration', 0755);
        }

        self::assertFileExists($this->root . '/configuration/setup-pending');
        self::assertSame(3, $asked, 'each request asks while the marker is there');
        self::assertCount(1, $logger->lines, 'said once in a process');
        self::assertStringStartsWith('warning: ', $logger->lines[0]);
        self::assertStringContainsString('configuration/setup-pending', $logger->lines[0]);
        self::assertStringNotContainsString($this->root, $logger->lines[0], 'named from the project');
    }
}
