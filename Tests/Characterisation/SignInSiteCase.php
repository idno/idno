<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * The site the tests of signing in, registration and the password reset run on, and what they share: `ProfileSiteCase`'s (Ada the administrator, Bob a
 * member, Carol) with the API keys of Ada and Bob fixed, and the helpers that open a visitor's session, sign Bob in, follow a redirect and empty the
 * login throttle's counts.
 */
abstract class SignInSiteCase extends ProfileSiteCase
{
    protected const KEY_ADA = 'ada-fixed-api-key-for-the-sign-in-tests';

    protected const KEY_BOB = 'bob-fixed-api-key-for-the-sign-in-tests';

    protected function seedSharedSite(): void
    {
        $this->seedProfiles();
        $fixed = $this->runInSite(str_replace(['%ADA%', '%BOB%'], [$this->literal(self::KEY_ADA), $this->literal(self::KEY_BOB)], <<<'PHP'
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $at = (int) strtotime('2026-03-20 12:00:00 UTC');
        foreach (['ada' => %ADA%, 'bob' => %BOB%] as $handle => $key) {
            $user = \Idno\Entities\User::getByHandle($handle);
            $record = $store->findById('entities', (string) $user->getID());
            $record['apikey'] = $key;
            $record['updated'] = $at;
            $store->save('entities', $record);
        }

        return true;
        PHP));
        $this->assertTrue($fixed);
    }

    /** The tests on this site assert their answers themselves and record none (`PermalinkSiteCase` asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException(static::class . ' records no answer.');
    }

    /** Empties the site's cache pool (where the throttle keeps its counts), as the shared site does after each test. */
    protected function clearTheThrottle(): void
    {
        $directory = $this->cachePoolDirectory();
        if (!is_dir($directory)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
    }

    /** The login page as a visitor, for its session cookie and its form token. @return array{string, string} */
    protected function visitorSession(): array
    {
        $form = $this->site()->request('GET', 'session/login');
        $this->assertSame(200, $form->status);

        return [self::sessionCookie($form), self::formToken($form->body, 'session/login')['__bTk']];
    }

    /** A request for the page a response sends the browser to, with the session cookie the response set (else the one it had). */
    protected function follow(SiteResponse $response, string $cookie): SiteResponse
    {
        $location = (string) $response->header('Location');
        $this->assertStringStartsWith($this->baseUrl(), $location);

        return $this->site()->request('GET', substr($location, strlen($this->baseUrl())), ['Cookie' => self::sessionCookieOrNull($response) ?? $cookie]);
    }

    protected function bobsSession(): string
    {
        return $this->loginCookie('bob', self::PASSWORD);
    }
}
