<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * A reply shows the post it answers above it: a post of this site as its reader may see it, a page of another site as the queue stored it.
 * Each test starts a site of its own, because it stores posts.
 */
final class ReplyContextTest extends PermalinkSiteCase
{
    /**
     * Finds the quoted posts (reply contexts) on a page.
     *
     * @return list<string> the text of each quoted post on the page, with its white space collapsed
     */
    private function contexts(string $body): array
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $body);
        $found = [];
        foreach ((new \DOMXPath($document))->query('//blockquote[contains(concat(" ", normalize-space(@class), " "), " idno-reply-context ")]') as $quote) {
            $found[] = trim((string) preg_replace('/\s+/', ' ', $quote->textContent));
        }

        return $found;
    }

    /**
     * Posts a reply to the address as the member and returns the path of the new reply, which the form redirects to.
     *
     * @param string $target The address of the post replied to.
     * @param string $text The words of the reply.
     * @return string The path of the reply's page.
     */
    private function reply(string $target, string $text): string
    {
        $posted = $this->site()->request('POST', '/status/edit/', $this->asViewer('member'), ['__bTk' => $this->tokenOf('member'), 'body' => $text, 'inreplyto' => [$target], 'access' => 'PUBLIC']);
        $this->assertSame(302, $posted->status);

        return (string) parse_url((string) $posted->header('Location'), PHP_URL_PATH);
    }

    /** Catches: a reply to a post of this site shown with a bare link, and the text of a post a reader may not read leaking through a reply to it. */
    public function testAReplyToAPostOfThisSiteQuotesItForThoseWhoMayReadIt(): void
    {
        $paths = $this->seedPermalinkContent();
        $text = fn (string $id): string => (string) $this->runInSite('return trim(strip_tags((string) \Idno\Common\Entity::getByID(' . $this->literal($id) . ')->getDescription()));');

        $public = $this->reply(rtrim($this->baseUrl(), '/') . '/' . $paths['bob-public'], 'Agreed.');
        $quoted = $this->contexts($this->site()->request('GET', $public)->body);
        $this->assertCount(1, $quoted);
        $this->assertStringContainsString($text((string) $paths['ids']['bob-public']), $quoted[0], 'the post that is answered is quoted');
        $this->assertStringContainsString('Bob', $quoted[0], 'with its author');

        $members = $this->reply(rtrim($this->baseUrl(), '/') . '/' . $paths['bob-site'], 'Agreed again.');
        $this->assertSame([], $this->contexts($this->site()->request('GET', $members)->body), 'a visitor is not shown a post only members may read');
        $this->assertCount(1, $this->contexts($this->site()->request('GET', $members, $this->asViewer('member'))->body), 'a member is');
    }

    /** Catches: a reply to another site fetching that page while it is saved or drawn, showing nothing once the queue has it, or printing the other site's markup. */
    public function testAReplyToAnotherSiteQuotesWhatTheQueueStored(): void
    {
        $this->seedPermalinkContent();
        $target = 'https://remote.example/notes/1';
        $this->assertTrue($this->runInSite(
            '$u = new \Idno\Entities\UnfurledUrl(); $u->source_url = ' . $this->literal($target) . '; $u->setAccess("PUBLIC");'
            . ' $u->data = ["mf2" => ["items" => [["type" => ["h-entry"], "properties" => ['
            . '"url" => [' . $this->literal($target) . '], "published" => ["2026-03-01T10:00:00+00:00"],'
            . '"content" => [["value" => "Gardens need <script>alert(1)</script> patience.", "html" => "x"]],'
            . '"author" => [["type" => ["h-card"], "properties" => ["name" => ["Rosa Remote"], "url" => ["javascript:alert(2)"]]]]]]]]];'
            . ' return (bool) $u->save(true);'
        ));

        $reply = $this->reply($target, 'So true.');
        $page = $this->site()->request('GET', $reply)->body;
        $quoted = $this->contexts($page);
        $this->assertCount(1, $quoted, 'the stored page is quoted without a request to it');
        $this->assertStringContainsString('Rosa Remote', $quoted[0]);
        $this->assertStringContainsString('patience.', $quoted[0]);
        $this->assertStringNotContainsString('<script>alert(1)', $page, 'the other site\'s text is text');
        $this->assertStringNotContainsString('javascript:alert(2)', $page, 'and an address that is not http is not printed');
    }
}
