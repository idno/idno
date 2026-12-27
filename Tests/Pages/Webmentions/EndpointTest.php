<?php

namespace Tests\Pages\Webmentions;

use Idno\Core\Idno;
use Idno\Entities\GenericDataItem;

/**
 * The webmention endpoint takes a mention one page of the site sends to another (or to itself) and answers with the status and error that fit it.
 */
class EndpointTest extends \Tests\IdnoTestCase
{
    protected $toDelete = [];

    /** Signs in as the test user, so that saving a post passes the edit check. */
    function setUp(): void
    {
        // Log in so that publish() -> save() passes the canEdit() check
        \Idno\Core\Idno::site()->session()->logUserOn($this->user());
    }

    /** Signs the user out and deletes the entities the test made. */
    function tearDown(): void
    {
        \Idno\Core\Idno::site()->session()->logUserOff();
        foreach ($this->toDelete as $entity) {
            $entity->delete();
        }
    }

    /**
     * Test that a same-site cross-post webmention is accepted.
     * When Post B (reply) sends a webmention to Post A (original),
     * both on the same site, the webmention should be processed
     * and a reply annotation should appear on Post A.
     */
    function testSameSiteCrossPostWebmention()
    {
        // Create the target entity (original post)
        $target_entity = new GenericDataItem();
        $target_entity->setDatatype('webmention-test');
        $target_entity->setOwner($this->user());
        $target_entity->title = "Original post for webmention test";
        $target_entity->publish();
        $this->toDelete[] = $target_entity;
        $target = $target_entity->getURL();

        // Create the source entity (reply post)
        $source_entity = new GenericDataItem();
        $source_entity->setDatatype('webmention-test');
        $source_entity->setOwner($this->user());
        $source_entity->title = "Reply post for webmention test";
        $source_entity->publish();
        $this->toDelete[] = $source_entity;
        $source = $source_entity->getURL();

        // Get the page handler for the target URL
        $found = Idno::container()->get(\Idno\Http\Webmention\WebmentionTargets::class)->resolve($target);
        $this->assertNotNull($found, 'Should find the page of the target URL.');

        // Simulate source content: an h-entry reply pointing at the target
        $user_url = $this->user()->getDisplayURL();
        $user_name = $this->user()->getTitle();
        $sourceContent = <<<EOD
<!DOCTYPE html>
<html>
<body class="h-entry">
  <a class="u-in-reply-to" href="$target">in reply to</a>
  <span class="p-name e-content">This is a reply from the same site</span>
  <a class="u-url" href="$source">permalink</a>
  <a class="p-author h-card" href="$user_url">$user_name</a>
</body>
</html>
EOD;
        $sourceResp = ['response' => 200, 'content' => $sourceContent];
        $sourceMf2 = (new \Mf2\Parser($sourceContent, $source))->parse();

        $result = Idno::container()->get(\Idno\Http\Controller\PermalinkController::class)
            ->receiveWebmention($found->route, $found->arguments, new \Idno\Http\Webmention\ReceivedWebmention($source, $target, $sourceResp, $sourceMf2));

        $this->assertTrue($result, 'Same-site cross-post webmention should be accepted.');

        // Reload the target entity to verify annotation was saved
        $reloaded = GenericDataItem::getByID($target_entity->getID());
        $annotations = $reloaded->getAllAnnotations();
        $this->assertArrayHasKey('reply', $annotations, 'A reply annotation should have been stored on the target entity.');
        $this->assertCount(1, $annotations['reply'], 'There should be exactly one reply annotation.');

        $anno = array_values($annotations['reply'])[0];
        $this->assertEquals($user_name, $anno['owner_name'], 'Reply owner name should match the source author.');
    }

    /**
     * The endpoint as the site builds it, with the real resolver and the real check of what is this site's own address: the permalink's receiver says whether the target names a post (a
     * self-mention is refused before the source is looked at).
     */
    private function endpoint(): \Idno\Http\Webmention\WebmentionEndpoint
    {
        $translation = new class implements \Idno\Templating\TemplateTranslation {
            /** The English rule, the count alone when no values are given. */
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return vsprintf($count === 1 || $count === -1 ? $singular : $plural, $subs === [] ? [$count] : $subs);
            }

            /** The language of the strings, always US English. */
            public function locale(): string
            {
                return 'en_US';
            }

            /** Returns the text unchanged. */
            public function translate(string $text, array $subs = []): string
            {
                return $text;
            }
        };

        return new \Idno\Http\Webmention\WebmentionEndpoint(
            Idno::container()->get(\Idno\Http\Webmention\WebmentionTargets::class),
            Idno::container()->get(\Idno\Http\Webmention\WebmentionSources::class),
            new \Symfony\Component\DependencyInjection\ServiceLocator(['Idno\\Pages\\Entity\\View' => static fn () => Idno::container()->get(\Idno\Http\Controller\PermalinkController::class)]),
            Idno::container()->get(\Idno\Http\Page\PageRenderer::class),
            $translation
        );
    }

    /**
     * What the endpoint answers to a mention: the status and the error it names.
     *
     * @return array{int, string} the status code, and the `error` of the answer's JSON (empty when it names none)
     */
    private function answerTo(string $source, string $target): array
    {
        $request = \Symfony\Component\HttpFoundation\Request::create('/webmention/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], http_build_query(['source' => $source, 'target' => $target]));
        $response = $this->endpoint()->receive(new \Idno\Http\Page\PageContext($request, new \Idno\Http\Page\SitePage('Idno\Pages\Webmentions\Endpoint', methods: ['GET', 'POST'], formTokenReplacedBy: 'a test')));

        return [$response->getStatusCode(), (string) (json_decode((string) $response->getContent(), true)['error'] ?? '')];
    }

    /**
     * Test that a page of this site cannot mention itself: the source is the target's own address, spelled with a trailing slash.
     */
    function testSelfWebmentionDetected()
    {
        $entity = new GenericDataItem();
        $entity->setDatatype('webmention-test');
        $entity->setOwner($this->user());
        $entity->title = "Post that tries to mention itself";
        $entity->publish();
        $this->toDelete[] = $entity;
        $url = $entity->getURL();

        $this->assertSame([400, 'target_not_supported'], $this->answerTo($url . '/', $url));
    }

    /**
     * Test that the self-webmention check handles trailing slashes, in either direction.
     */
    function testSelfWebmentionTrailingSlash()
    {
        $entity = new GenericDataItem();
        $entity->setDatatype('webmention-test');
        $entity->setOwner($this->user());
        $entity->title = "Post that mentions itself with a slash";
        $entity->publish();
        $this->toDelete[] = $entity;
        $url = $entity->getURL();

        $this->assertSame([400, 'target_not_supported'], $this->answerTo($url, $url . '/'));
        $this->assertSame([400, 'target_not_supported'], $this->answerTo($url . '/', $url));
    }

    /**
     * Test that different same-site posts are not falsely flagged as self-webmentions: the answer is the next check's (this site's own address is
     * one the site will not fetch from), never the self-mention's.
     */
    function testDifferentPostsPassSelfCheck()
    {
        $entity = new GenericDataItem();
        $entity->setDatatype('webmention-test');
        $entity->setOwner($this->user());
        $entity->title = "Original post for the self check";
        $entity->publish();
        $this->toDelete[] = $entity;
        $base = Idno::site()->config()->getURL();

        $this->assertSame([400, 'source_not_allowed'], $this->answerTo($base . '2024/reply-post', $entity->getURL()));
    }

    /**
     * Test that a target that names no post is refused as one that is not there, whatever the source.
     */
    function testATargetThatNamesNoPostIsNotFound()
    {
        $base = Idno::site()->config()->getURL();

        $this->assertSame([400, 'target_not_found'], $this->answerTo($base . '2024/reply-post', $base . '2024/original-post'));
    }

    /**
     * Test that the permalink's receiver ignores a self-webmention
     * where source equals target.
     */
    function testWebmentionContentRejectsSelfMention()
    {
        $entity = new GenericDataItem();
        $entity->setDatatype('webmention-test');
        $entity->setOwner($this->user());
        $entity->title = "Post for self-mention rejection test";
        $entity->publish();
        $this->toDelete[] = $entity;
        $url = $entity->getURL();

        $found = Idno::container()->get(\Idno\Http\Webmention\WebmentionTargets::class)->resolve($url);
        $this->assertNotNull($found, 'Should find the page of the entity URL.');

        $sourceContent = <<<EOD
<!DOCTYPE html>
<html>
<body class="h-entry">
  <a class="u-in-reply-to" href="$url">in reply to</a>
  <span class="p-name e-content">Self-referencing content</span>
  <a class="u-url" href="$url">permalink</a>
  <a class="p-author h-card" href="http://example.com/">Test</a>
</body>
</html>
EOD;
        $sourceResp = ['response' => 200, 'content' => $sourceContent];
        $sourceMf2 = (new \Mf2\Parser($sourceContent, $url))->parse();

        // the permalink's receiver checks $source != $target, so this should be a no-op
        $result = Idno::container()->get(\Idno\Http\Controller\PermalinkController::class)
            ->receiveWebmention($found->route, $found->arguments, new \Idno\Http\Webmention\ReceivedWebmention($url, $url, $sourceResp, $sourceMf2));

        // It returns true (accepted) but does NOT create an annotation
        $this->assertTrue($result, 'webmentionContent should return true even for self-mention (no-op).');
        $reloaded = GenericDataItem::getByID($entity->getID());
        $this->assertEmpty($reloaded->getAllAnnotations(), 'No annotation should be created for a self-webmention.');
    }
}
