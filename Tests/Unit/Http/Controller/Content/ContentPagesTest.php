<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Content;

use Idno\Common\Entity;
use Idno\Entities\User;
use Idno\Http\Controller\Content\ContentEditing;
use Idno\Http\Controller\Content\ContentPages;
use Idno\Http\Controller\Content\Geocoding;
use Idno\Http\Controller\Content\PlaceLookup;
use Idno\Http\Controller\Permalink\PostDeletion;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Tests\Unit\Http\Controller\Permalink\PermalinkDrawerDouble;
use Tests\Unit\Http\Controller\Permalink\PermalinksDouble;

require_once __DIR__ . '/../Permalink/PermalinkPagesTest.php';

/**
 * The one implementation of every content type's form and delete (`ContentPages`), on a double of what it asks the site: the rules a recording of a page
 * does not reach on its own (the order of the checks before anything is read into a post, and where a member goes after a delete).
 */
final class ContentPagesTest extends TestCase
{
    private ContentEditingDouble $site;

    private PermalinksDouble $permalinks;

    private ContentMessages $messages;

    private PermalinkDrawerDouble $drawer;

    private ContentPages $pages;

    protected function setUp(): void
    {
        $this->site = new ContentEditingDouble();
        $this->permalinks = new PermalinksDouble();
        $this->messages = new ContentMessages();
        $this->drawer = new PermalinkDrawerDouble();
        $translation = new class implements TemplateTranslation {
            public function translate(string $text, array $subs = []): string
            {
                return vsprintf($text, $subs);
            }
        };
        $renderer = new PageRenderer($this->drawer, $translation);
        $addresses = new class implements SiteAddresses {
            public function configuredUrl(): string
            {
                return 'https://example.com/';
            }

            public function displayUrl(): string
            {
                return 'https://example.com/';
            }

            public function back(PageContext $page): string
            {
                return 'https://example.com/';
            }
        };
        $this->pages = new ContentPages($renderer, $this->site, new PostDeletion($renderer, $this->permalinks), $this->messages, $addresses, $translation, $this->places(''));
    }

    private const XHR = ['X-Requested-With' => 'XMLHttpRequest'];

    /** A place lookup that is switched off (its setting is empty): nothing is asked of anyone. */
    private function places(string $setting): PlaceLookup
    {
        $geocoding = new class ($setting) implements Geocoding {
            public function __construct(private readonly string $setting)
            {
            }

            public function endpoint(): ?string
            {
                return $this->setting;
            }

            public function searchEndpoint(): ?string
            {
                return null;
            }

            public function member(): string
            {
                return 'a-member';
            }
        };
        $nothing = static fn (): never => throw new \LogicException('a lookup that is off asks no one');

        return new PlaceLookup($geocoding, $nothing, $nothing, static fn (): \Psr\Log\LoggerInterface => new \Psr\Log\NullLogger());
    }

    // Catches: a form that sends no position (the page answered nothing, and the script reads that as "no place")
    public function testAPlaceRequestWithNoPositionIsAnsweredWithNothing(): void
    {
        $answer = $this->pages->geocode($this->context('GET', [], []));

        $this->assertSame(200, $answer->getStatusCode());
        $this->assertSame('', $answer->getContent());
    }

    // Catches: a value that is no position reaching the server the site asks (a script's typo, or a probe)
    public function testAPositionThatIsNoLatitudeAndLongitudeIsABadRequestAndAsksNoOne(): void
    {
        foreach ([['lat' => '91', 'long' => '0'], ['lat' => '0', 'long' => '181'], ['lat' => 'abc', 'long' => '1'], ['lat' => '1e5', 'long' => '1'], ['lat' => '51.5 ', 'long' => '1;rm']] as $query) {
            $answer = $this->pages->geocode($this->context('GET', self::XHR, $query));
            $this->assertSame(400, $answer->getStatusCode(), json_encode($query));
        }
    }

    // Catches: a site whose owner switched the lookup off still answering with a place (or erroring)
    public function testASwitchedOffLookupAnswersOffToAGoodPosition(): void
    {
        $answer = $this->pages->geocode($this->context('GET', self::XHR, ['lat' => '51.5033', 'long' => '-0.1195']));

        $this->assertSame(200, $answer->getStatusCode());
        $this->assertSame('off', json_decode((string) $answer->getContent(), true)['status']);
        $this->assertSame('nosniff', $answer->headers->get('X-Content-Type-Options'));
    }

    // Catches: a HEAD or a page opened in the browser making the site ask a third party for a place (only a script's GET is a lookup)
    public function testOnlyAScriptsGetMakesALookup(): void
    {
        foreach ([['GET', []], ['HEAD', self::XHR], ['POST', self::XHR]] as [$method, $headers]) {
            $answer = $this->pages->geocode($this->context($method, $headers, ['q' => 'The Cafe']));
            $this->assertSame('', $answer->getContent(), $method);
        }
    }

    // Catches: a typed place being looked up on a site whose owner switched the lookup off
    public function testASwitchedOffLookupAnswersOffToATypedPlace(): void
    {
        $answer = $this->pages->geocode($this->context('GET', self::XHR, ['q' => 'The Cafe']));

        $this->assertSame('off', json_decode((string) $answer->getContent(), true)['status']);
    }

    private function context(string $method = 'GET', array $headers = [], array $fields = []): PageContext
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return new PageContext(Request::create('/status/edit/abc', $method, $fields, [], [], $server), new SitePage('Idno\Pages\Entity\Edit', methods: ['GET', 'POST']));
    }

    // Catches: a form that reads the request into another member's post (storing its files, fetching its addresses, announcing it) before it asks whether the member may edit it
    public function testNothingIsReadIntoAPostBeforeTheSiteSaysTheMemberMayEditIt(): void
    {
        $this->site->post = new ContentPost();
        $this->site->editable = false;

        $response = $this->pages->save($this->context('POST'), 'abc');

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNotContains('saveFromInput', $this->site->calls);
    }

    // Catches: another member being shown the edit form of a post that is not theirs (the form is refused as its save is)
    public function testAMemberWhoMayNotEditAStoredPostIsRefusedItsForm(): void
    {
        $this->site->post = new ContentPost();
        $this->site->editable = false;

        $this->assertSame(403, $this->pages->form($this->context(), 'abc')->getStatusCode());
        $this->assertNotContains('entity/Status/edit', array_column($this->drawer->templates, 0), 'the form is not drawn');
    }

    // Catches: a member who may not read a post being told it exists (a 403, or its form) instead of getting the page of a post that is not there
    public function testAStoredPostTheMemberMayNotReadIsNotFoundWhetherOrNotTheyMayEditIt(): void
    {
        $this->site->post = new ContentPost();
        $this->site->readable = false;
        $this->site->editable = true;

        $this->assertSame(404, $this->pages->form($this->context(), 'abc')->getStatusCode());
        $this->assertSame(404, $this->pages->save($this->context('POST'), 'abc')->getStatusCode());
        $this->site->editable = false;
        $this->assertSame(404, $this->pages->form($this->context(), 'abc')->getStatusCode(), 'not a 403, which would say the post is there');
        $this->assertNotContains('canEdit', $this->site->calls);
        $this->assertNotContains('saveFromInput', $this->site->calls);
        $this->assertNotContains('newPost', $this->site->calls);
    }

    // Catches: a photo edited, or deleted, through the status form's address (the form of one type around a post of another)
    public function testAPostOfAnotherTypeIsNotFound(): void
    {
        $this->site->post = new ContentPost();
        $this->site->ofType = false;

        $this->assertSame(404, $this->pages->form($this->context(), 'abc')->getStatusCode());
        $this->assertSame(404, $this->pages->save($this->context('POST'), 'abc')->getStatusCode());
        $this->permalinks->entity = $this->site->post;
        $this->assertSame(404, $this->pages->delete($this->context('POST'), 'abc')->getStatusCode());
        $this->assertNotContains('saveFromInput', $this->site->calls);
        $this->assertNotContains('delete', $this->site->calls);
    }

    // Catches: a mistyped or stale id in an edit address publishing a new post
    public function testAnEditAddressWhoseIdNamesNoPostStoresNothing(): void
    {
        $this->site->post = null;

        $this->assertSame(404, $this->pages->save($this->context('POST'), 'no-such-post')->getStatusCode());
        $this->assertNotContains('newPost', $this->site->calls);
        $this->assertNotContains('saveFromInput', $this->site->calls);
    }

    // Catches: a form that cannot be saved losing what the member typed (the page answered a redirect home)
    public function testAFormThatCannotBeSavedIsDrawnAgainAt400(): void
    {
        $this->site->saved = false;

        $response = $this->pages->save($this->context('POST'), null);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('entity/Status/edit', $this->drawer->templates[0][0], 'the form is drawn again, with the post as the form left it');
        $this->assertSame($this->site->made, $this->drawer->templates[0][1]['object']);
    }

    // Catches: a member sent back, after a delete, to the post (or its edit page) that is no longer there
    public function testAfterADeleteTheMemberIsNotSentBackToThePostItself(): void
    {
        $this->site->post = new ContentPost();
        $this->permalinks->entity = $this->site->post;
        $fromItsEditPage = ['Referer' => 'https://example.com/status/edit/abc'];

        $this->assertSame('https://example.com/', $this->pages->delete($this->context('POST', $fromItsEditPage), 'abc')->headers->get('Location'), 'a published post: home');

        $this->site->draft = true;
        $this->assertSame('https://example.com/drafts/', $this->pages->delete($this->context('POST', $fromItsEditPage), 'abc')->headers->get('Location'), 'a draft: the drafts');

        $fromItsViewAddress = ['Referer' => 'https://example.com/view/abc'];
        $this->site->draft = false;
        $this->assertSame('https://example.com/', $this->pages->delete($this->context('POST', $fromItsViewAddress), 'abc')->headers->get('Location'), 'from the post\'s /view/ address: not back to the post that is gone');

        $elsewhere = ['Referer' => 'https://example.com/content/all/'];
        $this->assertSame('https://example.com/content/all/', $this->pages->delete($this->context('POST', $elsewhere), 'abc')->headers->get('Location'), 'from another page: back there');
    }

    // Catches: the edit address of a post the member may not read sending them to the post's own address (which says it exists) instead of home
    public function testTheEditAddressOfAPostTheMemberMayNotReadIsAnsweredAsOneThatIsNotThere(): void
    {
        $this->site->post = new ContentPost();
        $this->site->readable = false;
        $this->site->editable = false;

        $this->assertSame('https://example.com/', $this->pages->editAny($this->context(), 'abc')->headers->get('Location'));
        $this->site->post = null;
        $this->assertSame('https://example.com/', $this->pages->editAny($this->context(), 'abc')->headers->get('Location'));
    }

    // Catches: a member who may not edit a post being shown its form instead of sent to the post
    public function testTheEditAddressOfAPostTheMemberMayNotEditSendsThemToThePost(): void
    {
        $this->site->post = new ContentPost();
        $this->site->editable = false;

        $response = $this->pages->editAny($this->context(), 'abc');

        $this->assertSame('https://example.com/2026/a-post', $response->headers->get('Location'));
        $this->assertSame([], $this->drawer->templates);
    }

    // Catches: the generic edit page drawing the post without its own form (the edit wrapper takes the post and asks it)
    public function testTheEditAddressOfAPostTheMemberMayEditDrawsThePostsOwnForm(): void
    {
        $this->site->post = new ContentPost();

        $response = $this->pages->editAny($this->context(), 'abc');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('entity/editwrapper', $this->drawer->templates[0][0]);
        $this->assertSame($this->site->post, $this->drawer->templates[0][1]['object']);
        $this->assertContains('releaseSession', $this->site->calls, 'the form is drawn after the session is let go of, as the legacy page did');
    }

    // Catches: a delete of a post that is not there saying nothing (the member is sent home with no word)
    public function testDeletingAPostThatIsNotThereSaysSoAndSendsTheMemberHome(): void
    {
        $this->site->post = null;

        $response = $this->pages->deleteAny($this->context('POST'), 'abc');

        $this->assertSame('https://example.com/', $response->headers->get('Location'));
        $this->assertCount(1, $this->messages->added);
        $this->assertNotContains('delete', $this->site->calls);
    }

    // Catches: a post another member may not edit being deleted through the generic address
    public function testDeletingThroughTheGenericAddressNeedsTheRightToEditThePost(): void
    {
        $this->site->post = new ContentPost();
        $this->permalinks->entity = $this->site->post;
        $this->permalinks->editable = false;

        $this->assertSame(403, $this->pages->deleteAny($this->context('POST'), 'abc')->getStatusCode());
        $this->assertNotContains('delete', $this->site->calls);
    }

    // Catches: the generic delete address refusing a post of any content type (it takes every kind, accounts included)
    public function testTheGenericDeleteAddressDeletesAPostOfAnyType(): void
    {
        $this->site->post = new ContentPost();
        $this->site->ofType = false;
        $this->permalinks->entity = $this->site->post;

        $response = $this->pages->deleteAny($this->context('POST'), 'abc');

        $this->assertContains('delete', $this->site->calls);
        $this->assertSame('https://example.com/', $response->headers->get('Location'));
        $this->assertStringContainsString('A &lt;post&gt; was deleted.', $this->messages->added[0]);
    }

    // Catches: a file being removed from a post by someone who may not edit it, or one that is not there
    public function testAnAttachmentIsRemovedOnlyFromAPostTheMemberMayEdit(): void
    {
        $this->site->post = null;
        $this->assertSame(410, $this->pages->deleteAttachment($this->context('POST'), 'abc', 'file1')->getStatusCode());

        $this->site->post = new ContentPost();
        $this->site->readable = false;
        $this->assertSame(410, $this->pages->deleteAttachment($this->context('POST'), 'abc', 'file1')->getStatusCode(), 'a post the member may not read is a post that is not there');

        $this->site->readable = true;
        $this->site->editable = false;
        $this->assertSame(403, $this->pages->deleteAttachment($this->context('POST'), 'abc', 'file1')->getStatusCode());
        $this->assertNotContains('deleteAttachment', $this->site->calls);
        $this->assertNotContains('save', $this->site->calls);
    }

    // Catches: a request naming a file the post does not have re-saving the post (it fires the updated event and federates for nothing)
    public function testAFileThePostDoesNotHaveChangesAndSavesNothing(): void
    {
        $this->site->post = new ContentPost();
        $this->site->attached = false;

        $response = $this->pages->deleteAttachment($this->context('POST', ['Referer' => 'https://example.com/2026/a-post']), 'abc', 'someone-elses-file');

        $this->assertSame('https://example.com/', $response->headers->get('Location'));
        $this->assertContains('deleteAttachment:someone-elses-file', $this->site->calls);
        $this->assertNotContains('save', $this->site->calls);
    }

    // Catches: a removed attachment that is not saved (the post still lists the file that is gone)
    public function testAnAttachmentThePostHasIsRemovedAndThePostSaved(): void
    {
        $this->site->post = new ContentPost();

        $this->pages->deleteAttachment($this->context('POST'), 'abc', 'file1');

        $this->assertSame(['post:abc', 'canEdit', 'deleteAttachment:file1', 'save'], array_slice($this->site->calls, -4));
    }
}

final class ContentPost extends Entity
{
    public function __construct()
    {
    }
}

final class ContentEditingDouble implements ContentEditing
{
    /** @var list<string> */
    public array $calls = [];

    public ?Entity $post = null;

    public ?Entity $made = null;

    public bool $readable = true;

    public bool $editable = true;

    public bool $ofType = true;

    public bool $saved = true;

    public bool $draft = false;

    public bool $attached = true;

    public function contentTypeFor(PageContext $page): ?string
    {
        return 'IdnoPlugins\Status\ContentType';
    }

    public function newPost(string $contentType, PageContext $page): Entity
    {
        $this->calls[] = 'newPost';

        return $this->made = new ContentPost();
    }

    public function post(string $id): ?Entity
    {
        $this->calls[] = 'post:' . $id;

        return $this->post;
    }

    public function canRead(Entity $post): bool
    {
        return $this->readable;
    }

    public function isOfType(Entity $post, string $contentType): bool
    {
        return $this->ofType;
    }

    public function canEdit(Entity $post): bool
    {
        $this->calls[] = 'canEdit';

        return $this->editable;
    }

    public function owner(Entity $post): ?User
    {
        return null;
    }

    public function formTemplate(string $contentType): string
    {
        return 'entity/Status/edit';
    }

    public function formTitle(string $contentType, Entity $post): string
    {
        return 'Title';
    }

    public function formVariables(string $contentType, Entity $post, PageContext $page): array
    {
        return ['object' => $post];
    }

    public function drawsInEditWrapper(string $contentType): bool
    {
        return true;
    }

    public function saveFromInput(Entity $post): bool
    {
        $this->calls[] = 'saveFromInput';

        return $this->saved;
    }

    public function delete(Entity $post): bool
    {
        $this->calls[] = 'delete';

        return true;
    }

    public function isDraft(Entity $post): bool
    {
        return $this->draft;
    }

    public function displayUrl(Entity $post): string
    {
        return 'https://example.com/2026/a-post';
    }

    public function ownAddresses(Entity $post): array
    {
        return ['https://example.com/2026/a-post', 'https://example.com/status/edit/abc', 'https://example.com/status/delete/abc', 'https://example.com/view/abc'];
    }

    public function title(Entity $post): string
    {
        return 'A <post>';
    }

    public function releaseSession(): void
    {
        $this->calls[] = 'releaseSession';
    }

    public function deleteAttachment(Entity $post, string $fileId): bool
    {
        $this->calls[] = 'deleteAttachment:' . $fileId;

        return $this->attached;
    }

    public function save(Entity $post): bool
    {
        $this->calls[] = 'save';

        return true;
    }
}

final class ContentMessages implements SessionMessages
{
    /** @var list<string> */
    public array $added = [];

    public function add(string $html, string $type = 'alert-info'): void
    {
        $this->added[] = $html;
    }

    public function addError(string $html): void
    {
        $this->added[] = $html;
    }

    public function addAtStart(string $html, string $type = 'alert-info'): void
    {
        $this->added[] = $html;
    }
}
