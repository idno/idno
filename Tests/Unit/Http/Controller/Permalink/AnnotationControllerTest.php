<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Permalink;

use Idno\Common\Entity;
use Idno\Entities\User;
use Idno\Http\Controller\AnnotationController;
use Idno\Http\Controller\Permalink\Annotations;
use Idno\Http\Page\DrawnPage;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageDrawer;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Http\Page\FixedAddresses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The annotation pages' one implementation (`AnnotationController`), on a double of what it asks the site and a real renderer over a double of the drawing: the
 * order of its checks, what it draws and with which variables, which annotation an address names, who is answered what, and what a delete does.
 */
final class AnnotationControllerTest extends TestCase
{
    private AnnotationsDouble $site;

    private AnnotationDrawerDouble $drawer;

    private AnnotationController $pages;

    /**
     * Builds the page service over a double of the site, a double of the drawing and an English translation.
     */
    protected function setUp(): void
    {
        $this->site = new AnnotationsDouble();
        $this->drawer = new AnnotationDrawerDouble();
        $translation = new class implements TemplateTranslation {
            /** The English rule, the count alone when no values are given. */
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return vsprintf($count === 1 || $count === -1 ? $singular : $plural, $subs === [] ? [$count] : $subs);
            }

            /**
             * The locale is always US English.
             */
            public function locale(): string
            {
                return 'en_US';
            }

            /**
             * Gives the text back as it is, without its values filled in.
             */
            public function translate(string $text, array $subs = []): string
            {
                return $text;
            }
        };
        $this->pages = new AnnotationController(new PageRenderer($this->drawer, $translation), $this->site, new FixedAddresses(), $translation);
        $this->site->entity = $this->getMockBuilder(Entity::class)->disableOriginalConstructor()->getMock();
    }

    /**
     * A page context for a request to the annotations address.
     *
     * @param list<string> $arguments The address's arguments, as the router would give them.
     * @param string $method The request method.
     * @param array<string, string|array<int, string>> $fields The query or form fields of the request.
     * @return PageContext The context, with the arguments set.
     */
    private function context(array $arguments, string $method = 'GET', array $fields = []): PageContext
    {
        $context = new PageContext(Request::create('/2026/a-note/annotations/', $method, $fields), new SitePage('Idno\Pages\Annotation\View'));
        $context->setArguments($arguments);

        return $context;
    }

    // ------------------------------------------------------------------ a like or a reply

    public function testAReplyToAPostIsMadeAndTheMemberIsSentToItsComments(): void
    {
        $response = $this->pages->post($this->context([], 'POST', ['object' => 'https://example.com/view/abc', 'type' => 'reply', 'body' => 'Well said']));

        $this->assertSame(302, $response->getStatusCode());
        // Catches: a site with `unique_urls` losing its cache-buster after a like or a reply (the member is sent to the address the post is shown at)
        $this->assertSame('https://example.com/2026/a-note?rnd=1#comments', $response->headers->get('Location'));
        $this->assertSame([['reply', 'Well said']], $this->site->annotated);
    }

    public function testAnyTypeButLikeIsAReplyAndAnArrayFieldIsAnEmptyOne(): void
    {
        $this->pages->post($this->context([], 'POST', ['object' => 'u', 'type' => ['like'], 'body' => ['x']]));

        $this->assertSame([['reply', '']], $this->site->annotated, 'a field sent as a list is empty: it neither makes a like nor an error');
    }

    public function testAPostThatIsNotThereOrThatTheMemberMayNotReadIsGoneAndNothingIsStored(): void
    {
        $this->site->entity = null;
        $this->assertSame(410, $this->pages->post($this->context([], 'POST', ['object' => 'u', 'type' => 'like']))->getStatusCode());

        $this->site->entity = $this->getMockBuilder(Entity::class)->disableOriginalConstructor()->getMock();
        $this->site->readable = false;
        $this->assertSame(410, $this->pages->post($this->context([], 'POST', ['object' => 'u', 'type' => 'like']))->getStatusCode(), 'a post the member may not read is as missing as one that is not there');

        $this->assertSame([], $this->site->annotated, 'a member cannot annotate what they cannot read');
    }

    // Catches: a script's like on a post that is not there or that the member may not read being answered with anything but the page's 410 (it would leak that the post exists)
    public function testAScriptsLikeOnAPostThatIsNotThereOrNotReadableIsGone(): void
    {
        $xhr = static fn (): PageContext => new PageContext(Request::create('/annotation/post/', 'POST', ['object' => 'u', 'type' => 'like'], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']), new SitePage('Idno\Pages\Annotation\Post', methods: ['POST']));
        $this->site->entity = null;
        $this->assertSame(410, $this->pages->post($xhr())->getStatusCode());

        $this->site->entity = $this->getMockBuilder(Entity::class)->disableOriginalConstructor()->getMock();
        $this->site->readable = false;
        $this->assertSame(410, $this->pages->post($xhr())->getStatusCode());
        $this->assertSame([], $this->site->annotated);
    }

    public function testAScriptsLikeIsAnsweredWithTheNumberOfStarsAndNothingElse(): void
    {
        $this->site->likes = 1;
        $request = Request::create('/annotation/post/', 'POST', ['object' => 'u', 'type' => 'like'], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $context = new PageContext($request, new SitePage('Idno\Pages\Annotation\Post', methods: ['POST']));

        $response = $this->pages->post($context);

        $this->assertSame('{"number":1,"text":"1 star"}', $response->getContent());
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->site->likes = 0;
        $this->assertSame('{"number":0,"text":"0 stars"}', $this->pages->post($context)->getContent());
    }

    public function testAGetOfTheAddressSendsTheVisitorBackToWhereTheyCameFrom(): void
    {
        $request = Request::create('/annotation/post/', 'GET', [], [], [], ['HTTP_REFERER' => 'https://example.com/elsewhere']);
        $response = $this->pages->backFromPost(new PageContext($request, new SitePage('Idno\Pages\Annotation\Post')));

        $this->assertSame('https://example.com/elsewhere', $response->headers->get('Location'));
    }

    // ------------------------------------------------------------------ show: what is not there, and what may not be read

    public function testAPostThatIsNotThereIsGone(): void
    {
        $this->site->entity = null;

        $response = $this->pages->show($this->context(['no-such-post']));

        $this->assertSame(410, $response->getStatusCode());
        $this->assertSame(['pages/410'], array_column($this->drawer->templates, 0));
        $this->assertSame(['find:no-such-post'], $this->site->calls);
    }

    public function testAnAddressWithNoPostOrAPostOfZeroIsGoneAndAsksNothing(): void
    {
        foreach ([[], [''], ['0']] as $arguments) {
            $this->assertSame(410, $this->pages->show($this->context($arguments))->getStatusCode(), json_encode($arguments));
            $this->assertSame(410, $this->pages->delete($this->context($arguments, 'POST'))->getStatusCode(), json_encode($arguments));
            $this->assertSame(410, $this->pages->otherLayout($this->context($arguments))->getStatusCode(), json_encode($arguments));
        }
        $this->assertSame([], $this->site->calls);
    }

    public function testAPostTheFinderReturnsButTheViewerMayNotReadIsGoneNotDenied(): void
    {
        $this->site->readable = false;

        $response = $this->pages->show($this->context(['a-note', 'abc']));

        $this->assertSame(410, $response->getStatusCode(), 'the same answer as a post that is not there, never a refusal that says the post exists');
        $this->assertSame(['pages/410'], array_column($this->drawer->templates, 0));
        $this->assertSame(['find:a-note', 'canRead'], $this->site->calls, 'nothing of the post is asked before the viewer may read it');
        $this->assertSame([], array_filter($this->drawer->templates, static fn (array $t): bool => $t[0] === 'entity/annotations/shell'), 'no annotation is drawn');
    }

    // ------------------------------------------------------------------ show: one annotation

    public function testOneAnnotationIsDrawnInItsShellWithTheVariablesTheLegacyPagePassed(): void
    {
        $this->site->annotations = ['reply' => ['https://example.com/2026/a-note/annotations/abc' => ['content' => 'Hello']]];
        $this->site->owner = $this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock();

        $response = $this->pages->show($context = $this->context(['a-note', 'abc']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($context->isPermalink(), 'the page is a permalink');
        $this->assertSame($this->site->owner, $context->owner());
        $this->assertSame([['entity/annotations/shell', [
            'annotation' => ['content' => 'Hello'],
            'subtype' => 'reply',
            'permalink' => 'https://example.com/2026/a-note/annotations/abc',
            'object' => $this->site->entity,
        ]]], $this->drawer->templates);
        // the shell's variables are the template's, and the page is the post's (the title and the description are the post's)
        $this->assertSame(['title' => 'Title', 'body' => '<entity/annotations/shell>', 'description' => 'Description'], $this->drawer->pages[0][0]);
    }

    public function testTheAnnotationIsFoundByItsOwnIdWhateverAddressItWasStoredUnder(): void
    {
        $old = 'https://example.com/2026/03/a-note/annotations/abc';
        $this->site->keys = ['abc' => $old];
        $this->site->annotations = ['like' => [$old => ['content' => '']]];

        $this->pages->show($this->context(['a-note', 'abc']));

        $this->assertSame($old, $this->drawer->templates[0][1]['permalink']);
        $this->assertSame('like', $this->drawer->templates[0][1]['subtype']);
        $this->assertSame(['content' => ''], $this->drawer->templates[0][1]['annotation']);
    }

    public function testAnAnnotationThePostDoesNotHoldIsAnEmptyShellAtTheAddressItWouldHaveNow(): void
    {
        $this->pages->show($this->context(['a-note', 'nothing']));

        $this->assertSame([
            'annotation' => false,
            'subtype' => false,
            'permalink' => 'https://example.com/2026/a-note/annotations/nothing',
            'object' => $this->site->entity,
        ], $this->drawer->templates[0][1], 'false for both, as the legacy page passed them (a JSON page prints them)');
    }

    public function testAnAnnotationIdOfZeroIsTheListAsAnEmptyOneIs(): void
    {
        foreach (['0', ''] as $id) {
            $this->drawer->templates = [];
            $this->pages->show($this->context(['a-note', $id]));
            $this->assertSame([], $this->drawer->templates, 'an empty list draws no annotation');
            $this->assertSame('[t]Annotations on: Title', $this->drawer->pages[array_key_last($this->drawer->pages)][0]['title']);
        }
    }

    // ------------------------------------------------------------------ show: the list

    public function testTheListDrawsEachAnnotationAndLeavesOnlyThePostOnThePage(): void
    {
        // any type but the built-in look's, which draws the likes as one group (the next test)
        $this->site->type = 'json';
        $this->site->annotations = [
            'reply' => ['k1' => ['content' => 'one'], 'k2' => ['content' => 'two']],
            'like' => ['k3' => ['content' => 'three']],
        ];

        $response = $this->pages->show($this->context(['a-note']));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['k1', 'k2', 'k3'], array_column(array_column($this->drawer->templates, 1), 'permalink'));
        $this->assertSame(['reply', 'reply', 'like'], array_column(array_column($this->drawer->templates, 1), 'subtype'));
        $this->assertSame([], array_filter(array_column($this->drawer->templates, 1), static fn (array $vars): bool => isset($vars['group'])), 'only the built-in look draws the likes as one group');
        $this->assertSame(
            [['annotation', 'annotation_permalink', 'annotations', 'action', 'subtype', 'permalink']],
            array_values(array_unique($this->site->forgotten, SORT_REGULAR)),
            'what the shell drew is taken off the page after each (the post stays: an HTML or JSON page names it)'
        );
        $this->assertCount(3, $this->site->forgotten);
        $this->assertSame('[t]Annotations on: Title', $this->drawer->pages[0][0]['title']);
        $this->assertSame('<entity/annotations/shell><entity/annotations/shell><entity/annotations/shell>', $this->drawer->pages[0][0]['body']);
        $this->assertSame('Description', $this->drawer->pages[0][0]['description']);
        $this->assertArrayNotHasKey('annotations', $this->drawer->pages[0][0]);
    }

    /** Catches: the responses page of the built-in look listing each like on its own again, or dropping a like from the group. */
    public function testTheBuiltInLooksListDrawsTheLikesOnceAsOneGroupBeforeTheRest(): void
    {
        $this->site->type = 'default';
        $this->site->annotations = [
            'reply' => ['k1' => ['content' => 'one']],
            'like' => ['k2' => ['content' => 'two'], 'k3' => ['content' => 'three']],
        ];

        $this->pages->show($this->context(['a-note']));

        $drawn = array_column($this->drawer->templates, 1);
        $this->assertSame(['like', 'reply'], array_column($drawn, 'subtype'));
        $this->assertSame(['k2' => ['content' => 'two'], 'k3' => ['content' => 'three']], $drawn[0]['group']);
        $this->assertArrayNotHasKey('group', $drawn[1]);
        $this->assertContains('group', $this->site->forgotten[0], 'the group is not left on the page');
    }

    public function testAnRssListNamesItsAnnotationsAndNotThePost(): void
    {
        $this->site->type = 'rss';
        $this->site->annotations = ['reply' => ['k1' => ['content' => 'one']], 'like' => ['k2' => ['content' => 'two']]];

        $this->pages->show($this->context(['a-note']));

        $this->assertSame([['annotation', 'annotation_permalink', 'annotations', 'action', 'subtype', 'permalink', 'object']], array_values(array_unique($this->site->forgotten, SORT_REGULAR)));
        $this->assertSame(['annotations', 'title', 'body', 'description'], array_keys($this->drawer->pages[0][0]), 'the annotations come first, as the legacy page set them');
        $this->assertSame([['content' => 'one'], ['content' => 'two']], $this->drawer->pages[0][0]['annotations']);
    }

    public function testTheListsTitleIsTheSitesOwnForTheListOfThePost(): void
    {
        $this->site->title = '100% sure';

        $this->pages->show($this->context(['a-note']));

        $this->assertSame('[t]Annotations on: 100% sure', $this->drawer->pages[0][0]['title']);
    }

    // ------------------------------------------------------------------ delete

    public function testDeleteOfAPostThatIsNotThereOrNotReadableIsGone(): void
    {
        $this->site->entity = null;
        $this->assertSame(410, $this->pages->delete($this->context(['x'], 'POST'))->getStatusCode());

        $this->site->entity = $this->getMockBuilder(Entity::class)->disableOriginalConstructor()->getMock();
        $this->site->readable = false;
        $this->site->editable = true;
        $this->assertSame(410, $this->pages->delete($this->context(['a-note'], 'POST', ['permalink' => $this->encoded('k1')]))->getStatusCode());
        $this->assertSame([], $this->site->removed, 'nothing is removed before the viewer may read the post');
        $this->assertNotContains('canEditAnnotation:k1', $this->site->calls);
    }

    public function testTheEditorOfThePostRemovesTheAnnotationTheRequestNamesAndIsSentToTheComments(): void
    {
        $response = $this->pages->delete($this->context(['a-note'], 'POST', ['permalink' => $this->encoded('https://example.com/2026/a-note/annotations/abc')]));

        $this->assertSame(['https://example.com/2026/a-note/annotations/abc'], $this->site->removed);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https://example.com/2026/a-note#comments', $response->headers->get('Location'));
    }

    public function testARequesterWhoMayNotEditTheAnnotationRemovesNothingAndIsSentToTheComments(): void
    {
        $this->site->editable = false;

        $response = $this->pages->delete($this->context(['a-note'], 'POST', ['permalink' => $this->encoded('k1')]));

        $this->assertSame([], $this->site->removed);
        $this->assertSame(['find:a-note', 'canRead', 'canEditAnnotation:k1', 'url'], $this->site->calls);
        $this->assertSame([], $this->site->removedAsAuthor);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https://example.com/2026/a-note#comments', $response->headers->get('Location'));
    }

    public function testTheEditorRemovesAsTheViewerAndAnAuthorWhoMayNotEditThePostRemovesAsTheAuthor(): void
    {
        $this->pages->delete($this->context(['a-note'], 'POST', ['permalink' => $this->encoded('k1')]));
        $this->assertSame(['k1'], $this->site->removed);
        $this->assertSame([], $this->site->removedAsAuthor);

        $this->site->removed = [];
        $this->site->mayEditPost = false;
        $this->pages->delete($this->context(['a-note'], 'POST', ['permalink' => $this->encoded('k2')]));
        $this->assertSame([], $this->site->removed);
        $this->assertSame(['k2'], $this->site->removedAsAuthor);

        $this->site->removedAsAuthor = [];
        $this->site->editable = false;
        $this->pages->delete($this->context(['a-note'], 'POST', ['permalink' => $this->encoded('k3')]));
        $this->assertSame([], $this->site->removedAsAuthor, 'one who is neither removes nothing');
    }

    public function testWithNoPermalinkTheAnnotationTheAddressNamesIsRemovedWhereverItIsStored(): void
    {
        $this->site->keys = ['abc' => 'https://example.com/2026/03/a-note/annotations/abc'];

        $this->pages->delete($this->context(['a-note', 'abc'], 'POST'));
        $this->assertSame(['https://example.com/2026/03/a-note/annotations/abc'], $this->site->removed);

        $this->site->removed = [];
        $this->pages->delete($this->context(['a-note', 'other'], 'POST'));
        $this->assertSame(['https://example.com/2026/a-note/annotations/other'], $this->site->removed, 'an annotation the post does not hold: the address it would have now, which names nothing');
    }

    public function testAPermalinkOfZeroOrOneThatIsNotTextIsNoPermalink(): void
    {
        foreach ([['permalink' => 'MA'], ['permalink' => ['a', 'b']], ['permalink' => '']] as $fields) {
            $this->site->removed = [];
            $this->pages->delete($this->context(['a-note', 'abc'], 'POST', $fields));
            $this->assertSame(['https://example.com/2026/a-note/annotations/abc'], $this->site->removed, json_encode($fields));
        }
    }

    public function testThePermalinkIsReadAsTheTemplatesWriteIt(): void
    {
        // base64 with `-`, `_` and `,` for `+`, `/` and `=`
        $address = 'https://example.com/2026/a-note/annotations/ab?x=>>>???';
        $encoded = strtr(base64_encode($address), '+/=', '-_,');
        $this->assertNotSame(base64_encode($address), $encoded);

        $this->pages->delete($this->context(['a-note'], 'POST', ['permalink' => $encoded]));

        $this->assertSame([$address], $this->site->removed);
    }

    // ------------------------------------------------------------------ the other layouts

    public function testAnAnnotationAddressOfAnotherLayoutIsSentPermanentlyToTheAddressTheAnnotationHasNow(): void
    {
        $response = $this->pages->otherLayout($this->context(['a-note', 'abc']));

        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame('https://example.com/2026/a-note/annotations/abc', $response->headers->get('Location'));
        $this->assertSame([], $this->drawer->templates);
    }

    public function testTheListOfAnotherLayoutIsSentToTheList(): void
    {
        $response = $this->pages->otherLayout($this->context(['a-note']));

        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame('https://example.com/2026/a-note/annotations/', $response->headers->get('Location'));
    }

    public function testAnAddressOfAnotherLayoutForAPostThatIsMissingOrNotReadableIsTheSameGone(): void
    {
        $this->site->entity = null;
        $missing = $this->pages->otherLayout($this->context(['a-note', 'abc']));
        $this->site->entity = $this->getMockBuilder(Entity::class)->disableOriginalConstructor()->getMock();
        $this->site->readable = false;
        $hidden = $this->pages->otherLayout($this->context(['a-note', 'abc']));

        $this->assertSame(410, $missing->getStatusCode());
        $this->assertSame(410, $hidden->getStatusCode());
        $this->assertNull($hidden->headers->get('Location'));
    }

    /**
     * Encodes an address as the annotation addresses carry it: base64 with the characters that do not belong in a path swapped.
     *
     * @param string $address The address to encode.
     * @return string The encoded address.
     */
    private function encoded(string $address): string
    {
        return strtr(base64_encode($address), '+/=', '-_,');
    }
}

/**
 * Stands in for what the annotation pages ask the site: it answers from public fields the tests set and records what was asked and done.
 */
final class AnnotationsDouble implements Annotations
{
    /** @var list<string> */
    public array $calls = [];

    public ?Entity $entity = null;

    public bool $readable = true;

    public bool $editable = true;

    public ?User $owner = null;

    public string $title = 'Title';

    public string $type = 'default';

    /** @var array<string, array<string, mixed>> */
    public array $annotations = [];

    /** @var array<string, string> id => the key the post stores it under */
    public array $keys = [];

    /** @var list<string> */
    public array $removed = [];

    /** @var list<list<string>> */
    public array $forgotten = [];

    /**
     * Answers with the set entity, whatever the id or slug, and records the question.
     *
     * @param string $idOrSlug The id or slug asked for.
     */
    public function find(string $idOrSlug): ?Entity
    {
        $this->calls[] = 'find:' . $idOrSlug;

        return $this->entity;
    }

    /**
     * Answers with the `readable` setting, and records the question.
     *
     * @param Entity $entity The post asked about.
     */
    public function canRead(Entity $entity): bool
    {
        $this->calls[] = 'canRead';

        return $this->readable;
    }

    /**
     * Answers with the set owner.
     *
     * @param Entity $entity The post asked about.
     */
    public function owner(Entity $entity): ?User
    {
        return $this->owner;
    }

    /**
     * Answers with a fixed address with a cache-buster.
     *
     * @param Entity $entity The post asked about.
     */
    public function displayUrl(Entity $entity): string
    {
        return 'https://example.com/2026/a-note?rnd=1';
    }

    /**
     * Answers with a fixed address, and records the question.
     *
     * @param Entity $entity The post asked about.
     */
    public function url(Entity $entity): string
    {
        $this->calls[] = 'url';

        return 'https://example.com/2026/a-note';
    }

    /**
     * Answers with the set title.
     *
     * @param Entity $entity The post asked about.
     */
    public function title(Entity $entity): string
    {
        return $this->title;
    }

    /**
     * Answers with the set title in the form of a translated list title.
     *
     * @param Entity $entity The post asked about.
     */
    public function listTitle(Entity $entity): string
    {
        return '[t]Annotations on: ' . $this->title;
    }

    /**
     * Answers with a fixed description.
     *
     * @param Entity $entity The post asked about.
     */
    public function shortDescription(Entity $entity): string
    {
        return 'Description';
    }

    /**
     * Answers with the key set for the id, or null.
     *
     * @param Entity $entity The post asked about.
     * @param string $id The annotation's own id.
     */
    public function keyOf(Entity $entity, string $id): ?string
    {
        return $this->keys[$id] ?? null;
    }

    /**
     * Answers with the annotation set under the key, or false.
     *
     * @param Entity $entity The post asked about.
     * @param string $permalink The key the annotation is stored under.
     */
    public function annotation(Entity $entity, string $permalink): mixed
    {
        foreach ($this->annotations as $list) {
            if (isset($list[$permalink])) {
                return $list[$permalink];
            }
        }

        return false;
    }

    /**
     * Answers with the kind whose list holds the key, or null.
     *
     * @param Entity $entity The post asked about.
     * @param string $permalink The key the annotation is stored under.
     */
    public function subtype(Entity $entity, string $permalink): ?string
    {
        foreach ($this->annotations as $subtype => $list) {
            if (isset($list[$permalink])) {
                return $subtype;
            }
        }

        return null;
    }

    /**
     * Answers with all the set annotations.
     *
     * @param Entity $entity The post asked about.
     */
    public function all(Entity $entity): array
    {
        return $this->annotations;
    }

    public bool $mayEditPost = true;

    /** @var list<string> */
    public array $removedAsAuthor = [];

    /**
     * Answers with the `mayEditPost` setting.
     *
     * @param Entity $entity The post asked about.
     */
    public function canEdit(Entity $entity): bool
    {
        return $this->mayEditPost;
    }

    /**
     * Records that the author removed the annotation, and says it was removed.
     *
     * @param Entity $entity The post that holds the annotation.
     * @param string $permalink The key the annotation is stored under.
     */
    public function removeAsAuthor(Entity $entity, string $permalink): bool
    {
        $this->removedAsAuthor[] = $permalink;

        return true;
    }

    /**
     * Answers with the `editable` setting, and records the question.
     *
     * @param Entity $entity The post that holds the annotation.
     * @param string $permalink The key the annotation is stored under.
     */
    public function canEditAnnotation(Entity $entity, string $permalink): bool
    {
        $this->calls[] = 'canEditAnnotation:' . $permalink;

        return $this->editable;
    }

    /**
     * Records that the annotation was removed, and says it was.
     *
     * @param Entity $entity The post that holds the annotation.
     * @param string $permalink The key the annotation is stored under.
     */
    public function remove(Entity $entity, string $permalink): bool
    {
        $this->removed[] = $permalink;

        return true;
    }

    /** @var list<array{0: string, 1: string}> */
    public array $annotated = [];

    public int $likes = 0;

    /**
     * Answers with the set entity, whatever the id.
     *
     * @param string $id The record id asked for.
     */
    public function byId(string $id): ?Entity
    {
        return $this->entity;
    }

    /**
     * Records the like or reply that was made.
     *
     * @param Entity $post The post liked or replied to.
     * @param string $type The kind: like or reply.
     * @param string $body The text of a reply.
     */
    public function annotate(Entity $post, string $type, string $body): void
    {
        $this->annotated[] = [$type, $body];
    }

    /**
     * Answers with the set number of likes.
     *
     * @param Entity $post The post asked about.
     */
    public function likeCount(Entity $post): int
    {
        return $this->likes;
    }

    /**
     * Answers with the set template type.
     */
    public function templateType(): string
    {
        return $this->type;
    }

    /**
     * Records the names of the variables taken off the template.
     *
     * @param list<string> $names The names of the variables.
     */
    public function forgetTemplateVariables(array $names): void
    {
        $this->forgotten[] = $names;
    }
}

/**
 * Stands in for the drawing of a page: it records the templates and pages drawn and answers with a marker for each.
 */
final class AnnotationDrawerDouble implements PageDrawer
{
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public array $templates = [];

    /** @var list<array{0: array<string, mixed>, 1: int, 2: string}> */
    public array $pages = [];

    /**
     * The drawing is always in the default template type.
     */
    public function templateType(): string
    {
        return 'default';
    }

    /**
     * The request is never an API request.
     */
    public function isApiRequest(): bool
    {
        return false;
    }

    /**
     * Does nothing: there is no session.
     */
    public function finishSession(): void
    {
    }

    /**
     * Gives no trace.
     *
     * @param array|null $frames The stack frames offered; ignored.
     */
    public function forwardTrace(?array $frames): ?string
    {
        return null;
    }

    /**
     * Answers with a fixed address of the site.
     */
    public function displayUrl(): string
    {
        return 'https://example.com/';
    }

    /**
     * Gives the address back unchanged.
     *
     * @param string $name The query variable that would be set; ignored.
     * @param string $value The value it would be set to; ignored.
     * @param string $url The address.
     * @return string The same address.
     */
    public function urlWithVar(string $name, string $value, string $url): string
    {
        return $url;
    }

    /**
     * Records the template and its variables, and answers with the template's name in angle brackets.
     *
     * @param string $name The template drawn.
     * @param array<string, mixed> $vars The variables it is drawn with.
     */
    public function drawTemplate(string $name, array $vars): string
    {
        $this->templates[] = [$name, $vars];

        return '<' . $name . '>';
    }

    /**
     * Records the variables, the status and the shell, and answers with a page made of the word page.
     *
     * @param array<string, mixed> $vars The variables the page is drawn with.
     * @param int $status The HTTP status of the page.
     * @param string $shell The name of the shell the page is drawn in.
     */
    public function drawPage(array $vars, int $status, string $shell = 'shell'): DrawnPage
    {
        $this->pages[] = [$vars, $status, $shell];

        return new DrawnPage('page', [['Content-type', 'text/html']]);
    }
}
