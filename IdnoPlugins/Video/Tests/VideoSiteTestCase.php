<?php

declare(strict_types=1);

namespace IdnoPlugins\Video\Tests;

use Tests\Characterisation\SiteResponse;
use Tests\Support\LogsIn;
use Tests\Support\PrivateSiteTestCase;

/**
 * A private site with the Video plugin enabled, members, and helpers to store a video post as an older Idno stored it and to post forms with the form token. Not a test.
 */
abstract class VideoSiteTestCase extends PrivateSiteTestCase
{
    use LogsIn;

    protected const PASSWORD = 'correct-horse-battery-9';

    /** @var array<string, string> handle => session cookie */
    private array $cookies = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->cookies = [];
        $this->assertTrue((bool) $this->runInSite('return \Idno\Core\Idno::site()->plugins()->enable("Video");'));
    }

    protected function member(string $handle, bool $admin = false): void
    {
        $this->addUser($handle, self::PASSWORD, null, $admin);
    }

    protected function cookie(string $handle): string
    {
        return $this->cookies[$handle] ??= $this->loginCookie($handle, self::PASSWORD);
    }

    /**
     * A video post of the member with the fields an Idno 1.9 site stored (nothing else is set), and its record id and address.
     *
     * @param array<string, mixed> $fields
     *
     * @return array{id: string, url: string}
     */
    protected function storedVideo(string $handle, string $title, array $fields): array
    {
        return (array) $this->runInSite(
            '\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $u = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ');'
            . ' $v = new \IdnoPlugins\Video\Video(); $v->setOwner($u); $v->setAccess("PUBLIC"); $v->title = ' . $this->literal($title) . ';'
            . ' foreach (json_decode(' . $this->literal((string) json_encode($fields)) . ', true) as $k => $x) { $v->$k = $x; }'
            . ' $v->setPublishStatus("published"); $v->created = time(); $v->setSlugResilient($v->title); $v->save(true);'
            . ' return ["id" => $v->getID(), "url" => $v->getURL()];'
        );
    }

    protected function get(string $path, ?string $handle = null): SiteResponse
    {
        return $this->site()->request('GET', $path, $handle === null ? [] : ['Cookie' => $this->cookie($handle)]);
    }

    /**
     * A POST by the member with the session's form token read from a page that holds the form.
     *
     * @param array<string, string> $fields
     */
    protected function submit(string $handle, string $path, array $fields, string $tokenPage, string $tokenAction): SiteResponse
    {
        $cookie = $this->cookie($handle);
        $page = $this->site()->request('GET', $tokenPage, ['Cookie' => $cookie]);

        return $this->site()->request('POST', $path, ['Cookie' => $cookie], self::formToken($page->body, $tokenAction) + $fields);
    }
}
