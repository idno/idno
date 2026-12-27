<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Admin;

use Idno\Http\Controller\Admin\ReleaseCheck;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** How the administration pages learn the latest release: the answer fetched from the release's version file is kept for twelve hours (a failed lookup for an hour), a short request with no redirects and a cut body, a lookup that works with no cache, and one logged failure a process. */
final class ReleaseCheckTest extends TestCase
{
    private const FILE = "version = '2.0.1'\nbuild = 2026112801\n";

    /** @var list<array{string, array<string, mixed>}> */
    private array $requests = [];

    /** @var list<string> */
    private array $warnings = [];

    private MockClock $clock;

    /** Sets the mock clock the release check and its cache use. */
    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-28 12:00:00');
    }

    /**
     * A release check on a mock HTTP client that gives the answers, with a cache pool (a new one by default, or none) on the mock clock, and a logger that collects its warnings.
     *
     * @param list<MockResponse|\Throwable>|MockResponse|\Closure $answers What the client answers: a list used one response for each request, in order (a throwable is thrown, and an empty list answers 500), one response for every request, or a closure that gives the response.
     */
    private function check(array|MockResponse|\Closure $answers, bool $cached = true, ?ArrayAdapter $pool = null): ReleaseCheck
    {
        $queue = is_array($answers) ? $answers : null;
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$queue, $answers) {
            $this->requests[] = [$url, $options];
            if ($queue !== null) {
                $next = array_shift($queue) ?? new MockResponse('', ['http_code' => 500]);
                if ($next instanceof \Throwable) {
                    throw $next;
                }

                return $next;
            }

            return $answers instanceof \Closure ? $answers() : $answers;
        });
        $pool ??= $cached ? new ArrayAdapter(0, true, 0, 0, $this->clock) : null;
        $logger = new class ($this->warnings) extends AbstractLogger {
            /** @param list<string> $warnings */
            public function __construct(private array &$warnings)
            {
            }

            /**
             * Records the level and message as a warning line.
             *
             * @param mixed $level The log level the line was written at.
             */
            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->warnings[] = $level . ': ' . $message;
            }
        };

        return new ReleaseCheck(static fn () => $client, static fn () => $pool ?? new NullAdapter(), static fn () => $logger);
    }

    /** Catches: every administration page that asks (the About page, the admin home) asking GitHub again, so a slow or blocked GitHub slows the admin pages down. */
    public function testTheAnswerIsKeptForTwelveHoursAndAskedForAgainAfterThat(): void
    {
        $pool = new ArrayAdapter(0, true, 0, 0, $this->clock);
        $first = $this->check([new MockResponse(self::FILE), new MockResponse("version = '2.0.2'\nbuild = 2026112901\n")], pool: $pool);

        $this->assertSame(['version' => '2.0.1', 'build' => '2026112801'], $first->latest());
        $this->assertSame(['version' => '2.0.1', 'build' => '2026112801'], $this->check([], pool: $pool)->latest(), 'another request of the site is answered from the pool');
        $this->assertCount(1, $this->requests);

        $this->clock->sleep(11 * 3600);
        $this->assertSame('2.0.1', $this->check([], pool: $pool)->latest()['version']);
        $this->assertCount(1, $this->requests, 'still kept after eleven hours');

        $this->clock->sleep(2 * 3600);
        $this->assertSame('2.0.2', $this->check([new MockResponse("version = '2.0.2'\nbuild = 2026112901\n")], pool: $pool)->latest()['version']);
        $this->assertCount(2, $this->requests);
    }

    /** Catches: an offline or blocked site trying GitHub on every admin page (each try waits for its timeout), or never trying again once GitHub is reachable. */
    public function testAFailedLookupIsKeptForAnHourAndNotRetriedBeforeThat(): void
    {
        $pool = new ArrayAdapter(0, true, 0, 0, $this->clock);
        $this->assertNull($this->check([new MockResponse('', ['http_code' => 503])], pool: $pool)->latest());
        $this->assertNull($this->check([new MockResponse(self::FILE)], pool: $pool)->latest(), 'the failure is remembered');
        $this->assertCount(1, $this->requests);

        $this->clock->sleep(3601);
        $this->assertSame('2.0.1', $this->check([new MockResponse(self::FILE)], pool: $pool)->latest()['version']);
        $this->assertCount(2, $this->requests);
    }

    /** Catches: a GitHub that answers with a page that is no version file (a block page, an error page) being shown, or cached, as a version. */
    public function testAnAnswerThatIsNoVersionFileIsAFailure(): void
    {
        $this->assertNull($this->check(new MockResponse('<html>Blocked</html>'))->latest());
        $this->assertNull($this->check(new MockResponse(self::FILE, ['http_code' => 404]))->latest());
        $this->assertNull($this->check([new \Symfony\Component\HttpClient\Exception\TransportException('offline')])->latest());
    }

    /**
     * Catches: a page that waits a minute for GitHub (the client's own limit), follows a redirect to another host, or reads a body of any size from a server it
     * does not control.
     */
    public function testTheRequestIsShortHasNoRedirectsAndTheBodyIsCut(): void
    {
        $this->check(new MockResponse(self::FILE))->latest();

        [$url, $options] = $this->requests[0];
        $this->assertSame(ReleaseCheck::ADDRESS, $url);
        $this->assertSame(3.0, (float) $options['timeout']);
        $this->assertSame(3.0, (float) $options['max_duration']);
        $this->assertSame(0, $options['max_redirects']);

        $this->assertNull($this->check(new MockResponse(str_repeat('# padding' . "\n", 100) . self::FILE))->latest(), 'only the first bytes of a body are read');
    }

    /** Catches: a site whose cache is switched off failing the check, or the check asking GitHub more than once while one request draws. */
    public function testWithTheCacheDisabledTheLookupStillWorksUncached(): void
    {
        $check = $this->check([new MockResponse(self::FILE), new MockResponse(self::FILE)], cached: false);
        $this->assertSame('2.0.1', $check->latest()['version']);
        $this->assertSame('2.0.1', $check->latest()['version']);
        $this->assertCount(2, $this->requests);
    }

    /** Catches: the log filling with a warning for every admin page of an offline site, or a warning that names the address (and so any query) it asked. */
    public function testAFailureIsLoggedOncePerProcessWithoutAnAddress(): void
    {
        $check = $this->check([new MockResponse('', ['http_code' => 500]), new MockResponse('', ['http_code' => 500])], cached: false);
        $check->latest();
        $check->latest();

        $this->assertCount(1, $this->warnings);
        $this->assertStringStartsWith('warning:', $this->warnings[0]);
        $this->assertStringNotContainsString('githubusercontent', $this->warnings[0]);
        $this->assertStringNotContainsString('http', $this->warnings[0]);
    }

    /** Catches: the JSON the script reads telling it a version is newer when it is not, or carrying more than the two versions and the verdict. */
    public function testTheAnswerCarriesTheInstalledVersionTheLatestAndWhetherItIsNewer(): void
    {
        $this->assertSame(['installed' => '2.0.0', 'latest' => '2.0.1', 'newer' => true], $this->check(new MockResponse(self::FILE))->answer('2.0.0', '2026112701'));
        $this->assertSame(['installed' => '2.0.1', 'latest' => '2.0.1', 'newer' => false], $this->check(new MockResponse(self::FILE))->answer('2.0.1', '2026112801'));
        $this->assertSame(['installed' => '2.0.1', 'latest' => null, 'newer' => null], $this->check(new MockResponse('nope'))->answer('2.0.1', '2026112801'));
    }
}
