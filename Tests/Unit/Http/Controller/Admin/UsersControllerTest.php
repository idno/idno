<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Admin;

use Idno\Http\Controller\Admin\Members;
use Idno\Http\Controller\UsersController;
use Idno\Http\Page\DrawnPage;
use Idno\Http\Page\ExactShellDrawer;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageDrawer;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Tests\Unit\Http\Page\FixedAddresses;
use Tests\Unit\Http\Page\RecordingMessages;

/**
 * The administrator's Users page on a double of what it asks the site: which action a form asks for, what the administrator is told, and that the page
 * always goes back to itself.
 */
final class UsersControllerTest extends TestCase
{
    private MembersDouble $members;

    private UsersDrawer $drawer;

    private RecordingMessages $messages;

    private string $acting = 'admin-uuid';

    /** The administrator the firewall says is making the request. */
    private function signedInAs(string $uuid): void
    {
        $this->acting = $uuid;
    }

    /** Builds the Users page controller over fresh doubles of the members, the drawer, the messages and the signed-in administrator. */
    private function pages(): UsersController
    {
        $this->members = new MembersDouble();
        $this->acting = 'admin-uuid';
        $security = $this->createMock(\Symfony\Bundle\SecurityBundle\Security::class);
        $security->method('getUser')->willReturnCallback(fn () => new \Idno\Security\SessionUser($this->acting, 'ada', true));
        $this->drawer = new UsersDrawer();
        $this->messages = new RecordingMessages();
        $translation = new class implements \Idno\Templating\TemplateTranslation {
            /** The English rule, the count alone when no values are given. */
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return vsprintf($count === 1 || $count === -1 ? $singular : $plural, $subs === [] ? [$count] : $subs);
            }

            /** The language the translation answers in. */
            public function locale(): string
            {
                return 'en_US';
            }

            /** Fills the text's placeholders, without translating it. */
            public function translate(string $text, array $subs = []): string
            {
                return vsprintf($text, $subs);
            }
        };

        return new UsersController(new PageRenderer($this->drawer, $translation, $this->drawer), $this->members, $translation, $this->messages, new FixedAddresses(), $security);
    }

    /**
     * Posts the form fields to the Users page as the signed-in administrator and returns its answer.
     *
     * @param array<string, mixed> $fields The form fields the administrator submits, including the `action`.
     */
    private function act(array $fields): \Symfony\Component\HttpFoundation\Response
    {
        $page = new PageContext(Request::create('/admin/users/', 'POST', $fields), new SitePage('Idno\Pages\Admin\Users', settingsPage: true, methods: ['POST']));

        return $this->pages->act($page);
    }

    private UsersController $pages;

    /** Builds the Users page controller over the doubles. */
    protected function setUp(): void
    {
        $this->pages = $this->pages();
    }

    /**
     * Every action goes back to the Users page, where the message it left is shown; one nobody knows (or one sent as a list) changes nothing. Catches: an
     * unknown action doing something, or the administrator left on a blank page after a save.
     */
    public function testEveryActionGoesBackToThePageAndAnUnknownOneChangesNothing(): void
    {
        foreach ([['action' => 'frobnicate', 'user' => 'u'], ['action' => ['add_rights'], 'user' => 'u'], []] as $fields) {
            $answer = $this->act($fields);

            $this->assertSame(302, $answer->getStatusCode());
            $this->assertSame('https://example.com/admin/users', $answer->headers->get('Location'));
        }
        $this->assertSame([], $this->members->calls);
        $this->assertSame([], $this->messages->messages);
    }

    /**
     * Rights and deletion are asked for the member named, as the administrator who is signed in (the refusal that nobody takes away their own rights is the
     * site's). What a person is called is escaped, and a refused change says nothing here. Catches: a member named `<b>` printing markup to the administrator;
     * rights taken away as nobody, which would let the refusal for oneself be skipped.
     */
    public function testRightsAndDeletionAreAskedAsTheSignedInAdministratorAndTheNameIsEscaped(): void
    {
        $this->members->title = '<b>Eve</b> & Co';
        $this->signedInAs('ada-uuid');

        $this->act(['action' => 'add_rights', 'user' => 'eve-uuid']);
        $this->act(['action' => 'remove_rights', 'user' => 'eve-uuid']);
        $this->act(['action' => 'delete', 'user' => 'eve-uuid']);

        $this->assertSame([['grantAdmin', 'eve-uuid'], ['revokeAdmin', 'eve-uuid', 'ada-uuid'], ['delete', 'eve-uuid', 'ada-uuid']], $this->members->calls);
        $this->assertCount(3, $this->messages->messages);
        foreach ($this->messages->messages as [$html]) {
            $this->assertStringNotContainsString('<b>', $html);
            $this->assertStringContainsString('&lt;b&gt;Eve&lt;/b&gt; &amp; Co', $html);
        }

        $this->members->title = null;
        $this->act(['action' => 'remove_rights', 'user' => 'nobody']);
        $this->assertCount(3, $this->messages->messages, 'no member, or a refusal: no message from the page');
    }

    /**
     * An invitation is named by an id of letters, digits and hyphens; anything else is no invitation and nothing is looked up. A username is trimmed and
     * an empty one is nothing. Catches: odd text reaching the lookup, and a release of the empty username.
     */
    public function testAnInvitationIsNamedByASimpleIdAndAUsernameIsTrimmed(): void
    {
        foreach (['', '../x', 'a b', "a\0b", 'id;drop'] as $id) {
            $this->act(['action' => 'remove_invitation', 'invitation_id' => $id]);
            $this->act(['action' => 'resend_invitation', 'invitation_id' => $id]);
        }
        $this->act(['action' => 'release_handle', 'handle' => '   ']);
        $this->assertSame([], $this->members->calls);

        $this->members->address = 'dana@example.test';
        $this->act(['action' => 'remove_invitation', 'invitation_id' => 'abc-123']);
        $this->act(['action' => 'resend_invitation', 'invitation_id' => 'abc-123']);
        $this->members->released = true;
        $this->act(['action' => 'release_handle', 'handle' => ' carol ']);

        $this->assertSame([['withdrawInvitation', 'abc-123'], ['resendInvitation', 'abc-123'], ['releaseHandle', 'carol']], $this->members->calls);
        $messages = array_column($this->messages->messages, 0);
        $this->assertCount(2, $messages);
        $this->assertStringContainsString('dana@example.test', $messages[0], 'the message names whose invitation it was');
        $this->assertStringContainsString('carol', $messages[1], 'the message names the handle that was released');
    }

    /**
     * An invitation asks for an administrator only with the exact role, and the box ticked is a value that is not empty or "0". Catches: an ordinary form
     * making an administrator invitation, and a ticked box that reads as unticked.
     */
    public function testOnlyTheAdministratorRoleAsksForAnAdministratorInvitation(): void
    {
        $this->act(['action' => 'invite_users', 'invitation_emails' => 'a@example.test', 'invitation_role' => 'admin', 'confirm_admin' => '1']);
        $this->act(['action' => 'invite_users', 'invitation_emails' => 'a@example.test', 'invitation_role' => 'ADMIN', 'confirm_admin' => '1']);
        $this->act(['action' => 'invite_users', 'invitation_emails' => 'a@example.test', 'invitation_role' => ['admin'], 'confirm_admin' => '0']);
        $this->act(['action' => 'invite_users', 'invitation_emails' => ['a@example.test'], 'invitation_role' => 'admin']);

        $this->assertSame([
            ['invite', 'a@example.test', 'admin', true],
            ['invite', 'a@example.test', 'member', true],
            ['invite', 'a@example.test', 'member', false],
            ['invite', '', 'admin', false],
        ], $this->members->calls);
    }

    /** Blocking says how many addresses it found. Catches: the wrong count or no message ("nothing happened") after a block. */
    public function testBlockingAndUnblockingSayHowManyAddressesWereFound(): void
    {
        foreach ([[0, 'No email addresses were found.'], [1, 'The email address was blocked.'], [3, '3 emails were blocked.']] as [$count, $said]) {
            $this->pages = $this->pages();
            $this->members->count = $count;
            $this->act(['action' => 'block_emails', 'blocked_emails' => 'x']);
            $this->assertSame([$said], array_column($this->messages->messages, 0));
        }
        foreach ([[0, 'No email addresses were found.'], [1, 'The email address was unblocked.'], [2, '2 emails were unblocked.']] as [$count, $said]) {
            $this->pages = $this->pages();
            $this->members->count = $count;
            $this->act(['action' => 'unblock_emails', 'blocked_emails' => 'x']);
            $this->assertSame([$said], array_column($this->messages->messages, 0));
        }
    }

    /**
     * The page asks for the members a page at a time (100 unless it is told otherwise with a number above nothing), and for the offsets of its lists
     * from nothing up. Catches: a negative offset or a nonsense limit reaching the lookup, which would list nothing or everything.
     */
    public function testThePageAsksForAPageOfMembersAndNeverANegativeOffset(): void
    {
        $get = fn (array $query): PageContext => new PageContext(Request::create('/admin/users/', 'GET', $query), new SitePage('Idno\Pages\Admin\Users', settingsPage: true));

        $this->pages->list($get([]));
        $this->pages->list($get(['limit' => '-5', 'offset' => '-10', 'reserved_offset' => 'x']));
        $this->pages->list($get(['limit' => '20', 'offset' => '40', 'reserved_offset' => '25']));
        $this->pages->list($get(['limit' => ['1'], 'offset' => ['1']]));
        $this->pages->list($get(['limit' => '1000000']));

        $this->assertSame([['listing', 100, 0, 0], ['listing', 100, 0, 0], ['listing', 20, 40, 25], ['listing', 100, 0, 0], ['listing', 100, 0, 0]], $this->members->calls);
        $this->assertSame('User Management', $this->drawer->pages[0][0]['title']);
        $this->assertSame('admin/users', $this->drawer->templates[0][0]);
        $this->assertSame(['items' => []], $this->drawer->templates[0][1]);
    }

    /**
     * A sort or an order the search does not have is a 400 with a JSON error and asks the site nothing; a value sent as a list is no value. Catches: a bad
     * request answered by a server error that is reported (and mailed) as a failure of the site, or a sort that reaches the lookup.
     */
    public function testASortOrOrderTheSearchDoesNotHaveIsA400AndAsksNothing(): void
    {
        $get = fn (array $query): PageContext => new PageContext(Request::create('/search/users/', 'GET', $query), new SitePage('Idno\Pages\Search\User', settingsPage: true, defaultType: 'json'));

        foreach ([['sort' => 'weird'], ['sort' => ''], ['sort' => ['created']], ['order' => 'sideways'], ['order' => '']] as $query) {
            $answer = $this->pages->search($get($query + ['query' => 'bob']));

            $this->assertSame(400, $answer->getStatusCode(), json_encode($query));
            $this->assertSame('nosniff', $answer->headers->get('X-Content-Type-Options'));
            $this->assertSame('invalid_request', json_decode((string) $answer->getContent(), true)['error']);
        }
        $this->assertSame([], $this->members->calls);
        $long = json_decode((string) $this->pages->search($get(['sort' => str_repeat('x', 90)]))->getContent(), true)['message'];
        $this->assertStringContainsString(str_repeat('x', 40), $long);
        $this->assertStringNotContainsString(str_repeat('x', 41), $long, 'a long value is cut in the answer that repeats it');
    }

    /**
     * The search asks for what was typed trimmed, a page of 100 unless told a number above nothing, the sort and order the page has, and the template the
     * administrator chose; the answer is JSON with `<` left as it is (the type and `nosniff` keep it from being read as markup). Catches: a name with
     * spaces finding nobody, a negative offset reaching the lookup, and the rows' markup arriving escaped twice.
     */
    public function testTheSearchAsksForTrimmedTextAndAPageAndAnswersJson(): void
    {
        $get = fn (array $query): PageContext => new PageContext(Request::create('/search/users/', 'GET', $query), new SitePage('Idno\Pages\Search\User', settingsPage: true, defaultType: 'json'));
        $this->members->found = ['count' => 2, 'rendered' => '<div class="row">x</div>'];

        $answer = $this->pages->search($get(['query' => '  bob  ', 'limit' => '-3', 'offset' => '-9']));
        $this->pages->search($get(['sort' => 'name', 'order' => 'asc', 'limit' => '5', 'offset' => '10', 'template' => 'forms/other', 'query' => ['x']]));

        $this->assertSame([['search', 'bob', 100, 0, 'created', 'desc', 'forms/components/usersearch/user'], ['search', '', 5, 10, 'name', 'asc', 'forms/other']], $this->members->calls);
        $this->assertSame(200, $answer->getStatusCode());
        $this->assertSame('nosniff', $answer->headers->get('X-Content-Type-Options'));
        $this->assertSame('{"count":2,"rendered":"<div class=\"row\">x<\/div>"}', $answer->getContent());
    }

    /**
     * A member whose name is not UTF-8 shows a replacement character in the search and the answer is still JSON. Catches: one such row making the whole
     * search a reported server error.
     */
    public function testAMemberNameThatIsNotUtf8DoesNotFailTheSearch(): void
    {
        $this->members->found = ['count' => 1, 'rendered' => "<div>Bad \xB1 name</div>"];
        $page = new PageContext(Request::create('/search/users/', 'GET', ['query' => 'bad']), new SitePage('Idno\Pages\Search\User', settingsPage: true, defaultType: 'json'));

        $answer = $this->pages->search($page);

        $this->assertSame(200, $answer->getStatusCode());
        $this->assertSame("<div>Bad \u{FFFD} name</div>", json_decode((string) $answer->getContent(), true)['rendered']);
    }
}

/** A stand-in for what the Users page asks the site about its members: it records each call and answers with what the test set. */
final class MembersDouble implements Members
{
    /** @var list<list<mixed>> */
    public array $calls = [];

    public ?string $title = 'Fake Member';

    public ?string $address = null;

    public bool $released = false;

    public int $count = 0;

    /** @var array{count: int, rendered: string} */
    public array $found = ['count' => 0, 'rendered' => ''];

    /** Records the request for a page of members and answers with no members. */
    public function listing(int $limit, int $offset, int $reservedOffset): array
    {
        $this->calls[] = ['listing', $limit, $offset, $reservedOffset];

        return ['items' => []];
    }

    /** Records the grant of rights and answers with the member's name the test set. */
    public function grantAdmin(string $uuid): ?string
    {
        $this->calls[] = ['grantAdmin', $uuid];

        return $this->title;
    }

    /** Records the removal of rights and answers with the member's name the test set. */
    public function revokeAdmin(string $uuid, string $byUuid): ?string
    {
        $this->calls[] = ['revokeAdmin', $uuid, $byUuid];

        return $this->title;
    }

    /** Records the deletion and answers with the member's name the test set. */
    public function delete(string $uuid, string $byUuid): ?string
    {
        $this->calls[] = ['delete', $uuid, $byUuid];

        return $this->title;
    }

    /** Records the release and answers whether the test says the handle was released. */
    public function releaseHandle(string $handle): bool
    {
        $this->calls[] = ['releaseHandle', $handle];

        return $this->released;
    }

    /** Records the withdrawal and answers with the address the test set. */
    public function withdrawInvitation(string $id): ?string
    {
        $this->calls[] = ['withdrawInvitation', $id];

        return $this->address;
    }

    /** Records the request to send the invitation again. */
    public function resendInvitation(string $id): void
    {
        $this->calls[] = ['resendInvitation', $id];
    }

    /** Records the invitation. */
    public function invite(string $addresses, string $role, bool $confirmed): void
    {
        $this->calls[] = ['invite', $addresses, $role, $confirmed];
    }

    /** Answers with the count the test set. */
    public function blockEmails(string $text): int
    {
        return $this->count;
    }

    /** Answers with the count the test set. */
    public function unblockEmails(string $text): int
    {
        return $this->count;
    }

    /** Records the search and answers with the result the test set. */
    public function search(string $query, int $limit, int $offset, string $sort, string $order, string $template): array
    {
        $this->calls[] = ['search', $query, $limit, $offset, $sort, $order, $template];

        return $this->found;
    }
}

/** A page drawer that records the pages and templates drawn, in place of the site's templates. */
final class UsersDrawer implements PageDrawer, ExactShellDrawer
{
    /** @var list<array{0: array<string, mixed>, 1: int, 2: string}> */
    public array $pages = [];

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public array $templates = [];

    /** The default template type. */
    public function templateType(): string
    {
        return 'default';
    }

    /** Never an API request. */
    public function isApiRequest(): bool
    {
        return false;
    }

    /** Does nothing: there is no session to close. */
    public function finishSession(): void
    {
    }

    /** Never has an exception trace to forward. */
    public function forwardTrace(?array $frames): ?string
    {
        return null;
    }

    /** The site's address for the test. */
    public function displayUrl(): string
    {
        return 'https://example.com/';
    }

    /** Returns the address unchanged. */
    public function urlWithVar(string $name, string $value, string $url): string
    {
        return $url;
    }

    /** Records the template's name and variables, and draws only the name in brackets. */
    public function drawTemplate(string $name, array $vars): string
    {
        $this->templates[] = [$name, $vars];

        return '[' . $name . ']';
    }

    /** Records the page's variables, status and shell, and draws them as a minimal HTML page. */
    public function drawPage(array $vars, int $status, string $shell = 'shell'): DrawnPage
    {
        $this->pages[] = [$vars, $status, $shell];

        return new DrawnPage('<html>' . ($vars['body'] ?? '') . '</html>', []);
    }

    /** Fails: the settings pages are drawn in the page shell. */
    public function drawPageInExactShell(array $vars, int $status, string $shell): DrawnPage
    {
        throw new \LogicException('The settings pages are drawn in the page shell.');
    }

    /** Fails: the Users page draws only on the site's template. */
    public function drawTemplateOnACopy(string $name, array $vars): string
    {
        throw new \LogicException('The Users page draws on the site\'s template.');
    }
}
