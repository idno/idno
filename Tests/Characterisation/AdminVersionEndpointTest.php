<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * The address the About page and the admin home ask, after they have drawn, whether a newer Idno exists (`/admin/version/`). Who is let in and every
 * form of request is held by the settings-pages matrix; this holds what the answer says and that the site asks the project once, not on every page.
 * No request leaves a test: the site's own lookup fails ("No network in tests") unless the pool already holds an answer, which these tests put there
 * with a mock client in the site's own cache pool.
 */
final class AdminVersionEndpointTest extends PrivateSiteTestCase
{
    /** The code of a process that stores an answer in the site's pool as the check does, with a client that counts its requests. */
    private const STORE_AN_ANSWER = <<<'PHP'
        $pool = \Idno\Core\Idno::container()->get(\Psr\Cache\CacheItemPoolInterface::class);
        $pool->deleteItem(\Idno\Http\Controller\Admin\ReleaseCheck::KEY);
        $asked = 0;
        $client = new \Symfony\Component\HttpClient\MockHttpClient(function () use (&$asked) {
            $asked++;

            return new \Symfony\Component\HttpClient\Response\MockResponse("version = '9.9.9'\nbuild = 2999010101\n");
        });
        $check = static fn () => new \Idno\Http\Controller\Admin\ReleaseCheck(static fn () => $client, static fn () => $pool, static fn () => new \Psr\Log\NullLogger());
        $first = $check()->latest();
        $second = $check()->latest();

        return ['first' => $first, 'second' => $second, 'asked' => $asked];
        PHP;

    /**
     * Catches: the check for a newer version asking the project on every use (each admin page and each process), so a slow or blocked GitHub slows the
     * administration pages and the project is asked more than once in twelve hours.
     */
    public function testTheProjectIsAskedOnceAndAnotherProcessReadsTheKeptAnswer(): void
    {
        $out = $this->runInSite(self::STORE_AN_ANSWER, true);
        $this->assertSame(1, $out['asked']);
        $this->assertSame($out['first'], $out['second']);

        $again = $this->runInSite(<<<'PHP'
        $pool = \Idno\Core\Idno::container()->get(\Psr\Cache\CacheItemPoolInterface::class);
        $client = new \Symfony\Component\HttpClient\MockHttpClient(static fn () => throw new \LogicException('asked again'));
        $check = new \Idno\Http\Controller\Admin\ReleaseCheck(static fn () => $client, static fn () => $pool, static fn () => new \Psr\Log\NullLogger());

        return $check->latest();
        PHP, true);
        $this->assertSame(['version' => '9.9.9', 'build' => '2999010101'], $again);
    }

    /**
     * Catches: the script on the About page and the admin home being given the wrong thing: the installed version, the latest as a string, whether it is
     * newer, sent as JSON that is not sniffed and never kept by a cache.
     */
    public function testTheAdministratorIsToldTheInstalledVersionAndWhetherANewerOneExists(): void
    {
        $cookie = $this->registerUser('ada');
        $this->runInSite(self::STORE_AN_ANSWER, true);

        $answer = $this->site()->request('GET', 'admin/version/', ['Cookie' => $cookie, 'X-Requested-With' => 'XMLHttpRequest']);

        $this->assertSame(200, $answer->status);
        $this->assertStringStartsWith('application/json', (string) $answer->header('Content-Type'));
        $this->assertSame('nosniff', $answer->header('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $answer->header('Cache-Control'));
        $this->assertStringContainsString('private', (string) $answer->header('Cache-Control'));
        $json = $answer->json();
        $this->assertSame(['installed', 'latest', 'newer'], array_keys($json));
        $this->assertSame(\Idno\Core\Version::version(), $json['installed']);
        $this->assertSame('9.9.9', $json['latest']);
        $this->assertTrue($json['newer']);
    }

    /**
     * Catches: an administrator's page failing, or showing a made-up version, when the project cannot be reached: the answer says "could not find out"
     * (null) and the script shows nothing.
     */
    public function testWhenTheProjectCannotBeReachedTheAnswerIsNull(): void
    {
        $cookie = $this->registerUser('ada');

        $json = $this->site()->request('GET', 'admin/version/', ['Cookie' => $cookie, 'X-Requested-With' => 'XMLHttpRequest'])->json();

        $this->assertNull($json['latest']);
        $this->assertNull($json['newer']);
        $this->assertSame(\Idno\Core\Version::version(), $json['installed']);
    }
}
