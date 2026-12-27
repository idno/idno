<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * A webmention to a static page (`/pages/<slug>`), over HTTP, on a site of the test's own. The source is fetched from `http://93.184.216.34/<name>`, which the
 * test environment answers from the site's own `/_test/remote/<name>`. A mention changes the site, so the class does not share one.
 */
final class StaticPageWebmentionTest extends PrivateSiteTestCase
{
    private const SOURCES = 'http://93.184.216.34/';

    /**
     * Has the site fetch its webmention sources through the test stand-in address.
     *
     * @return array<string, string> Environment variables for the site, by name.
     */
    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_TEST_REMOTE_STAND_IN' => '93.184.216.34:80'];
    }

    /** Makes a static page with the access given and returns its id. */
    private function page(string $title, string $access): string
    {
        $id = $this->runInSite(
            '$admin = \Idno\Entities\User::getByHandle(\'ada\'); $page = new \IdnoPlugins\StaticPages\StaticPage(); $page->setOwner($admin);'
            . '$page->setTitle(' . $this->literal($title) . '); $page->body = \'<p>Body</p>\'; $page->category = \'No Category\';'
            . '$page->setAccess(' . ($access === 'OWNER' ? '$admin->getUUID()' : $this->literal($access)) . '); $page->save(true); return $page->getID();'
        );
        $this->assertIsString($id);

        return $id;
    }

    /** Stores a source that replies to `$target`, and returns its address. */
    private function source(string $name, string $target): string
    {
        $address = self::SOURCES . $name;
        $html = '<!doctype html><html><head><title>Elsewhere</title></head><body><div class="h-entry"><a class="u-url" href="' . $address . '">permalink</a>'
            . '<div class="p-author h-card"><a class="p-name u-url" href="https://remote.example/">Remote Author</a></div>'
            . '<a class="u-in-reply-to" href="' . $target . '">a page</a><div class="e-content p-name">The text of ' . $name . '</div></div></body></html>';
        $this->assertSame(204, $this->site()->request('PUT', '_test/remote/' . $name . '?status=200', ['Content-Type' => 'text/html'], $html)->status);

        return $address;
    }

    /**
     * Reads a static page's annotations from the stored record.
     *
     * @return array<mixed> the page's annotations as the record holds them
     */
    private function annotationsOf(string $id): array
    {
        $stored = $this->runInSite('return \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findById(\'entities\', ' . $this->literal($id) . ')[\'annotations\'] ?? [];');
        $this->assertIsArray($stored);

        return $stored;
    }

    public function testAMentionOfAStaticPageIsReceivedAndAMentionOfOneNobodyMayReadAnswersAsAMissingPage(): void
    {
        // Catches: a static page that takes no mention (they are dropped without a word), and an unreadable page that answers differently from a missing one (its existence given away)
        $this->addUser('ada', 'correct-horse-battery-9', null, true);
        $public = $this->page('Open page', 'PUBLIC');
        $private = $this->page('Kept page', 'OWNER');
        $base = rtrim($this->baseUrl(), '/');

        $answer = $this->site()->request('POST', 'webmention/', [], ['source' => $this->source('to-open', $base . '/pages/open-page'), 'target' => $base . '/pages/open-page']);
        $this->assertSame(202, $answer->status, $answer->body);
        $this->assertNotSame([], $this->annotationsOf($public), 'the mention is stored on the page');
        $this->assertStringContainsString('to-open', (string) json_encode($this->annotationsOf($public)));

        $missing = $this->site()->request('POST', 'webmention/', [], ['source' => $this->source('to-missing', $base . '/pages/no-such-page'), 'target' => $base . '/pages/no-such-page']);
        $hidden = $this->site()->request('POST', 'webmention/', [], ['source' => $this->source('to-kept', $base . '/pages/kept-page'), 'target' => $base . '/pages/kept-page']);
        $this->assertSame(400, $missing->status);
        $this->assertSame(400, $hidden->status);
        $this->assertSame('target_not_found', $missing->json()['error'] ?? null);
        $this->assertSame(str_replace('no-such-page', 'kept-page', $missing->body), $hidden->body, 'the same answer, naming only the address asked about');
        $this->assertSame([], $this->annotationsOf($private), 'nothing is stored on a page nobody may read');
    }
}
