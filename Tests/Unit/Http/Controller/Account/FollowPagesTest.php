<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Account;

use Idno\Entities\User;
use Idno\Http\Controller\Account\FollowOutcome;
use Idno\Http\Controller\Account\FollowPages;
use Idno\Http\Controller\Account\Follows;
use Idno\Http\Controller\Account\MemberSettings;
use Idno\Http\Page\DrawnPage;
use Idno\Http\Page\ExactShellDrawer;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageDrawer;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\Unit\Http\Page\RecordingMessages;

/**
 * What a member who uses the follow bookmarklet is told when what they sent cannot be used: each is a message on the following settings page at status 400,
 * with nothing fetched, made or followed that should not be, and never an exception (an exception is the 500 page, reported and mailed to the
 * administrator: a member's request must not make the site report one).
 */
final class FollowPagesTest extends TestCase
{
    private FollowsDouble $follows;

    private FollowDrawer $drawer;

    private RecordingMessages $messages;

    /** Makes the doubles of what the follow pages ask the site, and the drawer and messages that record what they do. */
    protected function setUp(): void
    {
        $this->follows = new FollowsDouble();
        $this->drawer = new FollowDrawer();
        $this->messages = new RecordingMessages();
    }

    /** The follow pages over the doubles, with an English translation. */
    private function pages(): FollowPages
    {
        $translation = new class implements TemplateTranslation {
            /** The English rule, the count alone when no values are given. */
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return vsprintf($count === 1 || $count === -1 ? $singular : $plural, $subs === [] ? [$count] : $subs);
            }

            /** The locale is American English. */
            public function locale(): string
            {
                return 'en_US';
            }

            /** Gives the text back with the values put in, when there are any. */
            public function translate(string $text, array $subs = []): string
            {
                return $subs === [] ? $text : vsprintf($text, $subs);
            }
        };
        $drawer = $this->drawer;

        return new FollowPages(new PageRenderer($drawer, $translation, $drawer), $this->follows, new FollowMemberDouble(), $this->messages, $translation);
    }

    /** The request context of a page of the follow bookmarklet: a GET or a POST with the given fields. */
    private function page(string $method, array $fields): PageContext
    {
        $request = $method === 'POST' ? Request::create('/account/settings/following/bookmarklet/', 'POST', $fields) : Request::create('/account/settings/following/bookmarklet/', 'GET', $fields);

        return new PageContext($request, new SitePage('Idno\Pages\Account\Settings\Following\Bookmarklet', accountPage: true, methods: ['POST']));
    }

    /** Opens the page that lists the profiles found at an address, with the given query. */
    private function profiles(array $query): Response
    {
        return $this->pages()->profiles($this->page('GET', $query));
    }

    /** Submits the follow form with the given fields. */
    private function follow(array $form): Response
    {
        return $this->pages()->follow($this->page('POST', $form));
    }

    /** @return list<string> */
    private function errors(): array
    {
        return array_values(array_map(static fn (array $m): string => $m[0], array_filter($this->messages->messages, static fn (array $m): bool => $m[1] === 'alert-danger')));
    }

    /** Catches: the page with no address answering a server error (reported and mailed) when a member opens the bookmarklet's address by hand. */
    public function testNoAddressIsAMessageAndNothingIsFetched(): void
    {
        $answer = $this->profiles([]);

        $this->assertSame(400, $answer->getStatusCode());
        $this->assertCount(1, $this->errors());
        $this->assertSame([], $this->follows->fetched, 'nothing was fetched');
    }

    /**
     * Catches: the site fetching a `file:`, `ftp:` or `javascript:` address a member typed, or keeping one as a link: only http and https addresses
     * are fetched.
     */
    public function testAnAddressThatIsNotHttpIsNeverFetched(): void
    {
        foreach (['ftp://example.com/x', 'file:///etc/passwd', 'javascript:alert(1)', 'example.com/no-scheme'] as $address) {
            $answer = $this->profiles(['u' => $address]);
            $this->assertSame(400, $answer->getStatusCode(), $address);
        }
        $this->assertSame([], $this->follows->fetched);
    }

    /** Catches: a page that cannot be fetched (unreachable, refused as a private address, empty) being a server error: it is a message at 400. */
    public function testAPageThatCannotBeFetchedIsAMessage(): void
    {
        $this->follows->page = null;

        $answer = $this->profiles(['u' => 'http://10.0.0.5/profile']);

        $this->assertSame(400, $answer->getStatusCode());
        $this->assertCount(1, $this->errors());
        $this->assertStringContainsString('http://10.0.0.5/profile', $this->errors()[0]);
        $this->assertSame(['http://10.0.0.5/profile'], $this->follows->fetched);
    }

    /** Catches: a page's address, which a member typed, becoming markup in the message that repeats it. */
    public function testAnAddressInAMessageIsText(): void
    {
        $this->follows->page = null;

        $this->profiles(['u' => 'http://example.com/<script>x()</script>"']);

        $this->assertStringNotContainsString('<script>', $this->errors()[0]);
        $this->assertStringContainsString('&lt;script&gt;', $this->errors()[0]);
    }

    /** Catches: a page the markup parser cannot read ending the request with an exception. */
    public function testAPageThatCannotBeReadIsAMessage(): void
    {
        $this->follows->page = '<html>';
        $this->follows->items = null;

        $answer = $this->profiles(['u' => 'http://example.com/']);

        $this->assertSame(400, $answer->getStatusCode());
        $this->assertCount(1, $this->errors(), 'one message says the page cannot be read');
    }

    /** Catches: a page that marks up nobody offering the member nothing: the page itself is offered, with a warning, so a person can still be followed. */
    public function testAPageThatDescribesNobodyIsOfferedAsItself(): void
    {
        $this->follows->page = '<html><title>A Plain Page</title>';
        $this->follows->items = [];

        $answer = $this->profiles(['u' => 'http://example.com/plain']);

        $this->assertSame(200, $answer->getStatusCode());
        $this->assertCount(1, $this->errors(), 'the warning');
        $this->assertSame([['account/settings/following/mf2user', ['mf2' => ['properties' => ['name' => ['A Plain Page'], 'photo' => [], 'email' => [], 'nickname' => [], 'url' => ['http://example.com/plain']]]]]], $this->drawer->templates);
    }

    /** Catches: a form being drawn for a person only once: each person the page describes is offered. */
    public function testEachPersonThePageDescribesIsOffered(): void
    {
        $this->follows->page = '<html>';
        $this->follows->items = [
            ['type' => ['h-card'], 'properties' => ['name' => ['One'], 'url' => ['https://one.example/']]],
            ['type' => ['h-card'], 'properties' => ['name' => ['Two'], 'url' => ['https://two.example/']]],
        ];

        $answer = $this->profiles(['u' => 'http://example.com/']);

        $this->assertSame(200, $answer->getStatusCode());
        $this->assertSame([], $this->errors());
        $this->assertCount(2, $this->drawer->templates);
    }

    /** Catches: the form posted with no address being a server error, or following nobody. */
    public function testNoAddressToFollowIsAMessageAndNobodyIsMade(): void
    {
        foreach ([[], ['uuid' => ''], ['uuid' => '0'], ['uuid' => '   ']] as $form) {
            $answer = $this->follow($form + ['name' => 'N']);
            $this->assertSame(400, $answer->getStatusCode());
        }

        $this->assertCount(4, $this->errors(), 'each refusal is a message');
        $this->assertSame([], $this->follows->created);
        $this->assertSame([], $this->follows->followed);
    }

    /**
     * Catches: a person of THIS site being made from a posted address (a second account for a member who does not exist), and a `javascript:` address being
     * stored as a person's profile link.
     */
    public function testAnAddressThatNamesNobodyIsNotMadeIntoAPerson(): void
    {
        $this->follows->onThisSite = ['https://example.com/profile/nobody'];
        foreach (['https://example.com/profile/nobody', 'javascript:alert(1)', 'mailto:a@example.com'] as $address) {
            $answer = $this->follow(['uuid' => $address, 'name' => 'N', 'nickname' => 'n', 'email' => 'n@example.com']);
            $this->assertSame(400, $answer->getStatusCode(), $address);
        }

        $this->assertSame([], $this->follows->created, 'no one was made');
        $this->assertSame([], $this->follows->followed);
        $this->assertCount(3, $this->errors());
    }

    /** Catches: a person of another site who is not followed yet not being made from what the form carries, or being made twice for one follow. */
    public function testAPersonOfAnotherSiteIsMadeAndFollowed(): void
    {
        $answer = $this->follow(['uuid' => 'https://friend.example/', 'name' => 'Remote Friend', 'nickname' => 'rfriend', 'email' => 'f@example.com']);

        $this->assertSame(302, $answer->getStatusCode());
        $this->assertSame([['https://friend.example/', 'Remote Friend', 'rfriend', 'f@example.com']], $this->follows->created);
        $this->assertCount(1, $this->follows->followed);
        $this->assertSame(['alert-info'], array_column($this->messages->messages, 1));
        $this->assertStringContainsString('Remote Friend', $this->messages->messages[0][0]);
    }

    /** Catches: a person the site already knows being made again, so a member follows two copies of one person. */
    public function testAPersonTheSiteKnowsIsFollowedAsTheyAre(): void
    {
        $this->follows->known = ['https://friend.example/' => $this->follows->person('Known Friend')];

        $this->follow(['uuid' => 'https://friend.example/', 'name' => 'Typed Name']);

        $this->assertSame([], $this->follows->created);
        $this->assertCount(1, $this->follows->followed);
        $this->assertSame(['alert-info'], array_column($this->messages->messages, 1));
        $this->assertStringContainsString('Known Friend', $this->messages->messages[0][0]);
    }

    /** Catches: the person who could not be stored being a thrown exception (a server error, mailed) rather than a message. */
    public function testAPersonWhoCannotBeStoredIsAMessage(): void
    {
        $this->follows->canCreate = false;

        $answer = $this->follow(['uuid' => 'https://friend.example/', 'name' => 'N']);

        $this->assertSame(400, $answer->getStatusCode());
        $this->assertCount(1, $this->errors());
        $this->assertSame([], $this->follows->followed);
    }

    /**
     * Catches: a person followed twice, the message naming nobody when the form's name field was empty (it names the stored person), and a name
     * becoming markup in the message that says so.
     */
    public function testFollowingAgainNamesTheStoredPersonAsText(): void
    {
        $this->follows->outcome = FollowOutcome::AlreadyFollowing;
        $this->follows->known = ['https://friend.example/' => $this->follows->person('<b>Bob</b>')];

        $answer = $this->follow(['uuid' => 'https://friend.example/', 'name' => '']);

        $this->assertSame(302, $answer->getStatusCode());
        $this->assertCount(1, $this->errors());
        $this->assertStringContainsString('&lt;b&gt;Bob&lt;/b&gt;', $this->errors()[0]);
        $this->assertStringNotContainsString('<b>', $this->errors()[0]);
    }

    /** Catches: a follow that could not be stored redirecting home in silence, so the member believes they follow someone they do not. */
    public function testAFollowThatCannotBeStoredIsAMessage(): void
    {
        $this->follows->outcome = FollowOutcome::NotSaved;
        $this->follows->known = ['https://friend.example/' => $this->follows->person('Known')];

        $this->follow(['uuid' => 'https://friend.example/', 'name' => 'Known']);

        $this->assertCount(1, $this->errors());
    }
}

/** The site as the follow pages ask it: records what was fetched, created and followed, and answers from what the test set up. */
final class FollowsDouble implements Follows
{
    public ?string $page = '<html>';

    /** @var list<array<string, mixed>>|null */
    public ?array $items = [];

    /** @var list<string> */
    public array $fetched = [];

    /** @var array<string, User> */
    public array $known = [];

    /** @var list<string> */
    public array $onThisSite = [];

    public bool $canCreate = true;

    /** @var list<array{string, string, string, string}> */
    public array $created = [];

    /** @var list<User> */
    public array $followed = [];

    public FollowOutcome $outcome = FollowOutcome::Followed;

    /** A person with the given name, made without the database. */
    public function person(string $name): User
    {
        $person = (new \ReflectionClass(User::class))->newInstanceWithoutConstructor();
        $person->name = $name;

        return $person;
    }

    /** Records the address and answers with the page the test set, or null when none. */
    public function fetch(string $url): ?string
    {
        $this->fetched[] = $url;

        return $this->page;
    }

    /** The microformats items the test set, whatever the content. */
    public function items(string $content, string $url): ?array
    {
        return $this->items;
    }

    /** The person the test set for the address, or null. */
    public function known(string $address): ?User
    {
        return $this->known[$address] ?? null;
    }

    /** Whether the test listed the address as one of this site's. */
    public function isOnThisSite(string $address): bool
    {
        return in_array($address, $this->onThisSite, true);
    }

    /** Records the person and returns one with the name, or null when the test says it cannot be made. */
    public function createRemote(string $address, string $name, string $nickname, string $email): ?User
    {
        if (!$this->canCreate) {
            return null;
        }
        $this->created[] = [$address, $name, $nickname, $email];

        return $this->person($name);
    }

    /** Records the person and answers with the outcome the test set. */
    public function follow(User $member, User $person): FollowOutcome
    {
        $this->followed[] = $person;

        return $this->outcome;
    }

    /** The name of the person. */
    public function nameOf(User $person): string
    {
        return (string) $person->name;
    }
}

/** The member settings the follow pages are built with, which they never use: a member with no data, and every answer empty or false. */
final class FollowMemberDouble implements MemberSettings
{
    /** A member that is made without the database. */
    public function currentMember(): User
    {
        return (new \ReflectionClass(User::class))->newInstanceWithoutConstructor();
    }

    /** No account id. */
    public function accountId(User $member): string
    {
        return '';
    }

    /** No email address. */
    public function emailOf(User $member): string
    {
        return '';
    }

    /** No handle. */
    public function handleOf(User $member): string
    {
        return '';
    }

    /** No password is ever right. */
    public function checkPassword(User $member, #[\SensitiveParameter] string $password): bool
    {
        return false;
    }

    /** No email address is taken. */
    public function emailTaken(string $email): bool
    {
        return false;
    }

    /** Every handle is usable. */
    public function handleIsUsable(string $handle): bool
    {
        return true;
    }

    /** No password is strong. */
    public function passwordIsStrong(#[\SensitiveParameter] string $password): bool
    {
        return false;
    }

    /** Changes nothing. */
    public function apply(User $member, string $name, string $handle, string $email, #[\SensitiveParameter] string $password, string $timezone): void
    {
    }

    /** No API key. */
    public function apiKeyForToolsPage(User $member): string
    {
        return '';
    }

    /** Revokes nothing. */
    public function revokeApiKey(User $member): void
    {
    }

    /** Saves nothing. */
    public function save(User $member): bool
    {
        return false;
    }
}

/** Draws what the follow pages ask for as plain text in brackets, and records the templates drawn with their variables. */
final class FollowDrawer implements PageDrawer, ExactShellDrawer
{
    /** @var list<array{string, array<string, mixed>}> the templates drawn, with their variables */
    public array $templates = [];

    /** The default template type. */
    public function templateType(): string
    {
        return 'default';
    }

    /** The request is never an API request. */
    public function isApiRequest(): bool
    {
        return false;
    }

    /** Closes no session. */
    public function finishSession(): void
    {
    }

    /** No trace of a forward. */
    public function forwardTrace(?array $frames): ?string
    {
        return null;
    }

    /** A fixed site address. */
    public function displayUrl(): string
    {
        return 'https://example.com/';
    }

    /** The address, unchanged. */
    public function urlWithVar(string $name, string $value, string $url): string
    {
        return $url;
    }

    /** Records the template and its variables, and draws the name in brackets. */
    public function drawTemplate(string $name, array $vars): string
    {
        $this->templates[] = [$name, $vars];

        return '[' . $name . ']';
    }

    /** A page of the body in a bare HTML wrapper, with no headers. */
    public function drawPage(array $vars, int $status, string $shell = 'shell'): DrawnPage
    {
        return new DrawnPage('<html>' . ($vars['body'] ?? '') . '</html>', []);
    }

    /** The same as drawPage(). */
    public function drawPageInExactShell(array $vars, int $status, string $shell): DrawnPage
    {
        return $this->drawPage($vars, $status, $shell);
    }

    /** The name in brackets, as drawTemplate() does, without recording it. */
    public function drawTemplateOnACopy(string $name, array $vars): string
    {
        return '[' . $name . ']';
    }
}
