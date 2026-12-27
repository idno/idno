<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Content;

use Idno\Common\Entity;
use Idno\Entities\User;
use Idno\Http\Controller\Content\ContentEditing;
use Idno\Http\Controller\Content\ContentPages;
use Idno\Http\Controller\Content\Geocoding;
use Idno\Http\Controller\Content\PlaceLookup;
use Idno\Http\Controller\Content\Sharing;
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

require_once __DIR__ . '/../Permalink/PermalinkControllerTest.php';

/**
 * The one implementation of every content type's form and delete (`ContentPages`), on a double of what it asks the site: the rules a request over HTTP
 * does not reach on its own (the order of the checks before anything is read into a post, and where a member goes after a delete).
 */
final class ContentPagesTest extends TestCase
{
    private ContentEditingDouble $site;

    private PermalinksDouble $permalinks;

    private ContentMessages $messages;

    private PermalinkDrawerDouble $drawer;

    private ContentPages $pages;

    private SharingDouble $sharing;

    /** Make the doubles the pages ask, a translation that puts values into the text, and the pages on them with a place lookup that is off. */
    protected function setUp(): void
    {
        $this->site = new ContentEditingDouble();
        $this->sharing = new SharingDouble();
        $this->permalinks = new PermalinksDouble();
        $this->messages = new ContentMessages();
        $this->drawer = new PermalinkDrawerDouble();
        $translation = new class implements TemplateTranslation {
            /** The English rule, the count alone when no values are given. */
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return vsprintf($count === 1 || $count === -1 ? $singular : $plural, $subs === [] ? [$count] : $subs);
            }

            /** The locale the double reports. */
            public function locale(): string
            {
                return 'en_US';
            }

            /** The text with the values put in. */
            public function translate(string $text, array $subs = []): string
            {
                return vsprintf($text, $subs);
            }
        };
        $renderer = new PageRenderer($this->drawer, $translation);
        $addresses = new class implements SiteAddresses {
            /** The site's configured address, fixed. */
            public function configuredUrl(): string
            {
                return 'https://example.com/';
            }

            /** The address the site displays, fixed. */
            public function displayUrl(): string
            {
                return 'https://example.com/';
            }

            /** The address a member goes back to, fixed. */
            public function back(PageContext $page): string
            {
                return 'https://example.com/';
            }
        };
        $this->pages = new ContentPages($renderer, $this->site, new PostDeletion($renderer, $this->permalinks), $this->messages, $addresses, $translation, $this->places(''), $this->sharing);
    }

    private const XHR = ['X-Requested-With' => 'XMLHttpRequest'];

    /** A place lookup that is switched off (its setting is empty): nothing is asked of anyone. */
    private function places(string $setting): PlaceLookup
    {
        $geocoding = new class ($setting) implements Geocoding {
            /** Takes the geocoder address setting to answer with. */
            public function __construct(private readonly string $setting)
            {
            }

            /** The geocoder address: the setting given (an empty string when the lookup is off). */
            public function endpoint(): ?string
            {
                return $this->setting;
            }

            /** No search address is set. */
            public function searchEndpoint(): ?string
            {
                return null;
            }

            /** The id of the member asking, fixed. */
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

    // ------------------------------------------------------------------ the share page

    /**
     * The share page, asked with the query.
     *
     * @param array<string, string> $query The query string of the share request, by name
     */
    private function shared(array $query): \Symfony\Component\HttpFoundation\Response
    {
        return $this->pages->share(new PageContext(Request::create('/share/', 'GET', $query), new SitePage('Idno\Pages\Entity\Share')));
    }

    /**
     * The query string of the address a response redirects to, after checking that it redirects.
     *
     * @return array<string, mixed> The fields of the query, by name
     */
    private function queryOf(\Symfony\Component\HttpFoundation\Response $response): array
    {
        $this->assertSame(302, $response->getStatusCode());
        $location = (string) $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    }

    // Catches: a shared page that is no post being sent to a form for something else, or its words and address being lost on the way
    public function testAPageThatIsNoPostIsSharedAsANoteWhoseWordsAreTheTitleAndTheShortAddress(): void
    {
        $this->sharing->short = 'https://short.example/a';
        $response = $this->shared(['share_url' => 'https://example.org/page', 'share_title' => 'Worth reading']);

        $this->assertStringStartsWith('https://example.com/note/edit?', (string) $response->headers->get('Location'));
        $query = $this->queryOf($response);
        $this->assertSame('Worth reading https://short.example/a', $query['body']);
        $this->assertSame(['note', '1', 'https://example.org/page'], [$query['share_type'], $query['sharing'], $query['share_url']]);
    }

    // Catches: `url` and `title` being ignored (a bookmarklet that sends them under those names), and `share_url` not winning when both are sent
    public function testTheAddressAndTheWordsFallBackToUrlAndTitle(): void
    {
        $query = $this->queryOf($this->shared(['url' => 'https://example.org/page', 'title' => 'Plain']));
        $this->assertSame('Plain https://example.org/page', $query['body']);
        $this->assertArrayNotHasKey('share_url', $query);

        $this->sharing->short = 'S';
        $query = $this->queryOf($this->shared(['url' => 'https://a.example/', 'share_url' => 'https://b.example/', 'share_title' => 'T', 'title' => 'U']));
        $this->assertSame('T S', $query['body']);
        $this->assertSame('https://b.example', end($this->sharing->shortened), 'the address a bookmarklet names wins over `url`');
    }

    // Catches: a mobile app's "Look at this https://... via App" text making the address the whole text, which is then fetched and posted
    public function testTheCruftAMobileAppPutsAroundAnAddressIsRemoved(): void
    {
        $this->sharing->type = 'reply';
        $query = $this->queryOf($this->shared(['share_url' => 'Look at this https://example.org/post?a=1 via App']));

        $this->assertSame('https://example.org/post?a=1', $query['url']);
        $this->assertSame(['https://example.org/post?a=1'], $this->sharing->probed);
    }

    // Catches: a page with an h-entry opening the note form instead of a reply's, or its syndicated copies being forgotten
    public function testAPageThatIsAnEntryIsARepliedToWithTheCopiesItSaysItHas(): void
    {
        $this->sharing->type = 'reply';
        $this->sharing->targets = ['https://elsewhere.example/copy'];
        $response = $this->shared(['share_url' => 'https://example.org/post']);

        $this->assertStringStartsWith('https://example.com/reply/edit?', (string) $response->headers->get('Location'));
        $query = $this->queryOf($response);
        $this->assertSame(['https://elsewhere.example/copy'], $query['syndicatedto']);
        $this->assertSame('https://example.org/post', $query['url']);
        $this->assertSame(['reply', ''], [$query['share_type'], $query['hidenav']]);
    }

    // Catches: a hostile page's syndication links and a huge title, made of the characters a query string expands to three to nine bytes each (`/`, `%`, letters outside ASCII), making the redirect's address so long that a proxy answers 502
    public function testWhatAFetchedPageSaysIsBoundedInTheEncodedRedirect(): void
    {
        $this->sharing->type = 'reply';
        $this->sharing->targets = [];
        for ($i = 0; $i < 200; $i++) {
            $this->sharing->targets[] = 'https://elsewhere.example/' . str_repeat('/%é', 150);
        }
        $this->sharing->targets[] = 'javascript:alert(1)';
        $response = $this->shared(['share_url' => 'https://example.org/post', 'share_title' => str_repeat('/%é', 20_000)]);

        $location = (string) $response->headers->get('Location');
        $this->assertLessThanOrEqual(4000, strlen($location));
        $query = $this->queryOf($response);
        $this->assertSame('https://example.org/post', $query['url']);
        foreach ($query['syndicatedto'] ?? [] as $target) {
            $this->assertStringStartsWith('https://', $target);
        }
    }

    // Catches: a note's words, made of expanding characters, pushing the redirect past a proxy's limit (the shared address stays whole)
    public function testANotesWordsAreShortenedToFitTheEncodedRedirect(): void
    {
        $this->sharing->type = 'note';
        $response = $this->shared(['share_url' => 'https://example.org/post', 'share_title' => str_repeat('/%é', 20_000)]);

        $location = (string) $response->headers->get('Location');
        $this->assertLessThanOrEqual(4000, strlen($location));
        $this->assertSame('https://example.org/post', $this->queryOf($response)['share_url']);
    }

    // Catches: a shared address too long to fit being cut to something else, or sent in a redirect a proxy refuses: it is refused with the page's note
    public function testASharedAddressThatCannotFitIsRefusedNotCut(): void
    {
        $this->sharing->type = 'reply';
        $response = $this->shared(['share_url' => 'https://example.org/' . str_repeat('/', 1_900)]);

        $this->assertNull($response->headers->get('Location'));
        $this->assertSame(400, $response->getStatusCode(), 'a share that cannot be sent is refused, not answered as a page that worked');
        $this->assertTrue($this->drawer->templates[0][1]['too_long'], 'the page says why, and not that no kind of post was found');
    }

    // Catches: a HEAD request to the share address making the site fetch the shared page (a way to make the site request another server for free)
    public function testAHeadRequestIsNotMadeToFetchTheSharedPage(): void
    {
        $this->sharing->type = 'reply';
        $response = $this->pages->share(new PageContext(Request::create('/share/', 'HEAD', ['share_url' => 'https://example.org/post']), new SitePage('Idno\Pages\Entity\Share')));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([], $this->sharing->probed);
    }

    // Catches: a share that names a registered kind of post fetching the page anyway (a request to another server for nothing), or an unregistered kind being trusted
    public function testAKindOfPostThatHasAContentTypeIsNotProbedAndOneThatHasNoneIs(): void
    {
        $query = $this->queryOf($this->shared(['share_type' => 'bookmark', 'share_url' => 'https://example.org/a']));
        $this->assertSame('bookmark', $query['share_type']);
        $this->assertSame([], $this->sharing->probed);

        $this->sharing->type = 'rsvp';
        $query = $this->queryOf($this->shared(['share_type' => 'made-up', 'share_url' => 'https://example.org/e']));
        $this->assertSame('rsvp', $query['share_type'], 'a kind no content type is registered for is worked out from the page');
    }

    // Catches: a reply to a Twitter address starting without the @-name of the person answered (and with the member's own name in it)
    public function testAReplyToATwitterAddressStartsWithTheirNameAndNotTheMembersOwn(): void
    {
        $this->sharing->type = 'reply';
        $this->sharing->handles = ['bob'];
        $query = $this->queryOf($this->shared(['share_url' => 'https://twitter.com/ada/status/1', 'share_title' => 'cc @bob @carol']));

        $this->assertSame('@ada @carol ', $query['body']);
    }

    // Catches: the Firefox share popup showing the site's navigation again (it asks for none), and any other caller hiding it
    public function testTheFirefoxSocialPopupAsksForNoNavigation(): void
    {
        $this->assertSame('1', $this->queryOf($this->shared(['share_url' => 'https://example.org/', 'via' => 'ff_social']))['hidenav']);
        $this->assertSame('', $this->queryOf($this->shared(['share_url' => 'https://example.org/', 'via' => 'other']))['hidenav']);
    }

    // Catches: an address with `&` or `#` in it spilling into the form's own query (adding fields, or a fragment, to the redirect)
    public function testWhatIsSharedCannotAddToTheRedirectsQueryOrChangeItsTarget(): void
    {
        $this->sharing->type = 'reply';
        $response = $this->shared(['share_url' => 'https://example.org/a?x=1&sharing=0&hidenav=9#frag']);
        $query = $this->queryOf($response);

        $this->assertSame('https://example.org/a?x=1&sharing=0&hidenav=9#frag', $query['url']);
        $this->assertSame('1', $query['sharing']);
        $this->assertStringStartsWith('https://example.com/reply/edit?', (string) $response->headers->get('Location'));
        $this->assertStringNotContainsString('#', (string) $response->headers->get('Location'));
    }

    // Catches: a share of a kind of post no content type exists for ending in an empty page or a redirect to nowhere
    public function testAKindOfPostNoContentTypeIsRegisteredForIsSaidSo(): void
    {
        $this->sharing->forms = [];
        $response = $this->shared(['share_url' => 'https://example.org/']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('entity/share', $this->drawer->templates[0][0]);
        $this->assertFalse($this->drawer->templates[0][1]['too_long']);
    }

    /**
     * A request to a content page (the address of an edit form) with the method, headers and fields given.
     *
     * @param string                $method  The HTTP method
     * @param array<string, string> $headers Request headers to send, by name
     * @param array<string, string> $fields  The query string for a GET and the body fields otherwise
     */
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
        $this->assertContains('releaseSession', $this->site->calls, 'the form is drawn after the session is let go of');
    }

    // Catches: a delete telling a member whether an id exists (a missing post and one they may not read get the same answer: sent home, no word)
    public function testDeletingAPostThatIsNotThereAnswersAsOneTheMemberMayNotRead(): void
    {
        $this->site->post = null;
        $missing = $this->pages->deleteAny($this->context('POST'), 'abc');

        $this->site->post = new ContentPost();
        $this->permalinks->entity = $this->site->post;
        $this->permalinks->readable = false;
        $unreadable = $this->pages->deleteAny($this->context('POST'), 'abc');

        $this->assertSame('https://example.com/', $missing->headers->get('Location'));
        $this->assertSame($missing->getStatusCode(), $unreadable->getStatusCode());
        $this->assertSame($missing->headers->get('Location'), $unreadable->headers->get('Location'));
        $this->assertSame([], $this->messages->added);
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

/** A post with nothing in it, for tests of what is asked before one is read into. */
final class ContentPost extends Entity
{
    /** Makes the post without setting up an entity. */
    public function __construct()
    {
    }
}

/** Stands in for what the pages ask the site about a content type and its posts: it answers from the fields set on it and records the calls made in order. */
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

    /** The content type of every page: the status type. */
    public function contentTypeFor(PageContext $page): ?string
    {
        return 'IdnoPlugins\Status\ContentType';
    }

    /** Make and remember a new post. */
    public function newPost(string $contentType, PageContext $page): Entity
    {
        $this->calls[] = 'newPost';

        return $this->made = new ContentPost();
    }

    /** The post the double holds, whatever the id; the id is recorded. */
    public function post(string $id): ?Entity
    {
        $this->calls[] = 'post:' . $id;

        return $this->post;
    }

    /** Whether the member may read the post, as set. */
    public function canRead(Entity $post): bool
    {
        return $this->readable;
    }

    /** Whether the post is of the type, as set. */
    public function isOfType(Entity $post, string $contentType): bool
    {
        return $this->ofType;
    }

    /** Whether the member may edit the post, as set; the question is recorded. */
    public function canEdit(Entity $post): bool
    {
        $this->calls[] = 'canEdit';

        return $this->editable;
    }

    /** The post has no owner. */
    public function owner(Entity $post): ?User
    {
        return null;
    }

    /** The template of the form, fixed. */
    public function formTemplate(string $contentType): string
    {
        return 'entity/Status/edit';
    }

    /** The title of the form, fixed. */
    public function formTitle(string $contentType, Entity $post): string
    {
        return 'Title';
    }

    /** The variables of the form: the post. */
    public function formVariables(string $contentType, Entity $post, PageContext $page): array
    {
        return ['object' => $post];
    }

    /** Every form is drawn in the edit wrapper. */
    public function drawsInEditWrapper(string $contentType): bool
    {
        return true;
    }

    /** Whether the input was saved into the post, as set; the call is recorded. */
    public function saveFromInput(Entity $post): bool
    {
        $this->calls[] = 'saveFromInput';

        return $this->saved;
    }

    /** Record the deletion; it succeeds. */
    public function delete(Entity $post): bool
    {
        $this->calls[] = 'delete';

        return true;
    }

    /** Whether the post is a draft, as set. */
    public function isDraft(Entity $post): bool
    {
        return $this->draft;
    }

    /** The post's address, fixed. */
    public function displayUrl(Entity $post): string
    {
        return 'https://example.com/2026/a-post';
    }

    /** The addresses that name the post: its permalink, edit, delete and view pages. */
    public function ownAddresses(Entity $post): array
    {
        return ['https://example.com/2026/a-post', 'https://example.com/status/edit/abc', 'https://example.com/status/delete/abc', 'https://example.com/view/abc'];
    }

    /** The post's title, fixed, with characters that need escaping. */
    public function title(Entity $post): string
    {
        return 'A <post>';
    }

    /** Record that the session was released. */
    public function releaseSession(): void
    {
        $this->calls[] = 'releaseSession';
    }

    /** Whether the attachment was deleted, as set; the call is recorded with the file id. */
    public function deleteAttachment(Entity $post, string $fileId): bool
    {
        $this->calls[] = 'deleteAttachment:' . $fileId;

        return $this->attached;
    }

    /** Record the save; it succeeds. */
    public function save(Entity $post): bool
    {
        $this->calls[] = 'save';

        return true;
    }
}

/** Collects the messages the pages add to the session, whatever the kind. */
final class ContentMessages implements SessionMessages
{
    /** @var list<string> */
    public array $added = [];

    /** Keep the message. */
    public function add(string $html, string $type = 'alert-info'): void
    {
        $this->added[] = $html;
    }

    /** Keep the error message. */
    public function addError(string $html): void
    {
        $this->added[] = $html;
    }

    /** Keep the message, which would go first. */
    public function addAtStart(string $html, string $type = 'alert-info'): void
    {
        $this->added[] = $html;
    }
}

/** Stands in for the site's sharing: the short address, post type, reply targets and handles are set on it, and the addresses it was asked about are recorded. */
final class SharingDouble implements Sharing
{
    public string $short = '';

    public string $type = 'note';

    /** @var list<string> */
    public array $targets = [];

    /** @var list<string> */
    public array $handles = [];

    /** @var array<string, string> */
    public array $forms = ['note' => 'https://example.com/note/edit', 'reply' => 'https://example.com/reply/edit', 'rsvp' => 'https://example.com/rsvp/edit', 'bookmark' => 'https://example.com/like/edit'];

    /** @var list<string> */
    public array $probed = [];

    /** @var list<string> */
    public array $shortened = [];

    /** The short address set, or the address itself when none is set; the address is recorded. */
    public function shortUrl(string $url): string
    {
        $this->shortened[] = $url;

        return $this->short !== '' ? $this->short : $url;
    }

    /** The post type set; the address is recorded. */
    public function postTypeOf(string $url): string
    {
        $this->probed[] = $url;

        return $this->type;
    }

    /** The reply targets set. */
    public function replyTargetsOf(string $url): array
    {
        return $this->targets;
    }

    /** The form address of the post type, or null when there is none. */
    public function editUrlFor(string $postType): ?string
    {
        return $this->forms[$postType] ?? null;
    }

    /** The Twitter handles set. */
    public function twitterHandlesOfMember(): array
    {
        return $this->handles;
    }
}
