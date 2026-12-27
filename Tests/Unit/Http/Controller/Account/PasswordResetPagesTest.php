<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Account;

use Idno\Entities\User;
use Idno\Http\Controller\Account\PasswordResetPages;
use Idno\Http\Controller\Account\PasswordResets;
use Idno\Http\Page\DrawnPage;
use Idno\Http\Page\ExactShellDrawer;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageDrawer;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use Idno\Security\LoginAttempts;
use Idno\Security\LoginThrottle;
use Idno\Templating\TemplateTranslation;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Tests\Unit\Http\Page\FixedAddresses;
use Tests\Unit\Http\Page\RecordingMessages;

/**
 * How the password-reset service works on the inside, which the tests over HTTP do not show: the passwords are never looked at while the code is
 * wrong, and the code and address are variables of a body drawn on a copy. (What a visitor sees is held by `Tests\Characterisation\PasswordResetTest`.)
 */
final class PasswordResetPagesTest extends TestCase
{
    private PasswordResetsDouble $site;

    private RecordingMessages $messages;

    private ResetDrawer $drawer;

    private LoginThrottle $throttle;

    /** Makes the doubles and a throttle that never locks. */
    protected function setUp(): void
    {
        $this->site = new PasswordResetsDouble();
        $this->messages = new RecordingMessages();
        $this->drawer = new ResetDrawer();
        $this->throttle = new LoginThrottle(new ArrayAdapter(), static fn (): int => 0);
    }

    /** The password reset pages over the doubles. */
    private function pages(): PasswordResetPages
    {
        $translation = new class implements TemplateTranslation {
            /** The English rule, the count alone when no values are given. */
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return vsprintf($count === 1 || $count === -1 ? $singular : $plural, $subs === [] ? [$count] : $subs);
            }

            /** The locale of the English rule. */
            public function locale(): string
            {
                return 'en_US';
            }

            /** The text itself, untranslated. */
            public function translate(string $text, array $subs = []): string
            {
                return $text;
            }
        };
        $throttle = $this->throttle;

        return new PasswordResetPages(
            new PageRenderer($this->drawer, $translation, $this->drawer),
            $this->site,
            $this->messages,
            new FixedAddresses(),
            new LoginAttempts(static fn (): LoginThrottle => $throttle, static fn () => new NullLogger()),
            $translation
        );
    }

    /**
     * A POST request to the path, as the password page receives it.
     *
     * @param array<string, mixed> $fields the form fields by name
     */
    private static function post(string $path, array $fields): PageContext
    {
        return new PageContext(Request::create($path, 'POST', $fields), new SitePage('Idno\Pages\Account\Password', accountPage: true, publicOnPrivateSite: true, methods: ['GET', 'POST']));
    }

    /**
     * A GET request to the path, as the password page receives it.
     *
     * @param array<string, mixed> $query the query values by name
     */
    private static function get(string $path, array $query = []): PageContext
    {
        return new PageContext(Request::create($path, 'GET', $query), new SitePage('Idno\Pages\Account\Password', accountPage: true, publicOnPrivateSite: true, methods: ['GET', 'POST']));
    }

    /**
     * Catches: a wrong code being told apart from a wrong address or from an expired code, and the passwords being judged before the code, so that
     * whoever has no right code learns what the site's password rule is from the answer. One refusal, to the page that asks for a new link.
     */
    public function testAWrongCodeIsRefusedWithOneAnswerWhateverWasTypedAsPasswords(): void
    {
        $this->site->member = null;
        $pages = $this->pages();

        $weak = $pages->reset(self::post('/account/password/reset', ['email' => 'bob@example.com', 'code' => 'bad', 'password' => 'abc', 'password2' => 'x']));
        $strong = $pages->reset(self::post('/account/password/reset', ['email' => 'bob@example.com', 'code' => 'bad', 'password' => 'long-enough-1', 'password2' => 'long-enough-1']));
        $form = $pages->resetForm(self::get('/account/password/reset', ['email' => 'bob@example.com', 'code' => 'bad']));

        foreach ([$weak, $strong, $form] as $answer) {
            $this->assertSame(302, $answer->getStatusCode());
            $this->assertSame('https://example.com/account/password', $answer->headers->get('Location'));
        }
        $this->assertSame([], $this->site->passwordsChecked, 'the passwords are not looked at');
        $this->assertSame([], $this->site->passwordsChanged);
        $this->assertCount(3, array_filter($this->messages->messages, static fn (array $m): bool => $m[1] === 'alert-danger'));
    }

    /**
     * Catches: the reset link's code and address becoming variables of the page's own template (a JSON request prints every one of them) instead of
     * variables of the body drawn on a copy, and the page saying nothing about a missing mail service.
     */
    public function testTheCodeIsOnlyEverAVariableOfTheBodyDrawnOnACopy(): void
    {
        $this->site->member = self::someone();
        $this->site->mailConfigured = false;
        $pages = $this->pages();
        $pages->resetForm(self::get('/account/password/reset', ['email' => 'bob@example.com', 'code' => 'right']));
        $pages->requestForm(self::get('/account/password'));

        $this->assertStringNotContainsString('right', serialize($this->drawer->pages));
        $this->assertSame(['account/password/reset', ['email' => 'bob@example.com', 'code' => 'right']], $this->drawer->copies[0]);
        $this->assertSame(['account/password', ['mail_configured' => false]], $this->drawer->copies[1]);
    }

    /** A member record made without running its constructor. */
    private static function someone(): User
    {
        return (new \ReflectionClass(User::class))->newInstanceWithoutConstructor();
    }
}

/** A page drawer that records the pages and the copies it was asked to draw, and draws templates as their name in brackets. */
final class ResetDrawer implements PageDrawer, ExactShellDrawer
{
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public array $copies = [];

    /** @var list<array{0: array<string, mixed>, 1: int, 2: string}> */
    public array $pages = [];

    /** The template type of an ordinary page. */
    public function templateType(): string
    {
        return 'default';
    }

    /** Never an API request. */
    public function isApiRequest(): bool
    {
        return false;
    }

    /** Does nothing. */
    public function finishSession(): void
    {
    }

    /** Never has a trace to forward. */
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

    /** The template's name in brackets. */
    public function drawTemplate(string $name, array $vars): string
    {
        return '[' . $name . ']';
    }

    /** Records the page, and answers a bare page holding the body variable. */
    public function drawPage(array $vars, int $status, string $shell = 'shell'): DrawnPage
    {
        $this->pages[] = [$vars, $status, $shell];

        return new DrawnPage('<html>' . ($vars['body'] ?? '') . '</html>', []);
    }

    /** Records the page, and answers a bare page holding the body variable. */
    public function drawPageInExactShell(array $vars, int $status, string $shell): DrawnPage
    {
        $this->pages[] = [$vars, $status, $shell];

        return new DrawnPage('<html>' . ($vars['body'] ?? '') . '</html>', []);
    }

    /** Records the template and its variables, and answers the template's name in brackets. */
    public function drawTemplateOnACopy(string $name, array $vars): string
    {
        $this->copies[] = [$name, $vars];

        return '[' . $name . ']';
    }
}

/** The password reset operations with the account, the member and the mail service the test chose, recording what the pages asked of them. */
final class PasswordResetsDouble implements PasswordResets
{
    public bool $signedIn = false;

    /** The account an address finds (null: nobody, a blocked address and an account being deleted included). */
    public ?User $account = null;

    /** The member a right address and code find. */
    public ?User $member = null;

    public bool $mailConfigured = true;

    public int $codesIssued = 0;

    /** @var list<string> */
    public array $lookedUp = [];

    /** @var list<string> */
    public array $mailed = [];

    /** @var list<string> */
    public array $passwordsChecked = [];

    /** @var list<string> */
    public array $passwordsChanged = [];

    /** Whether the test made the visitor a signed-in member. */
    public function isSignedIn(): bool
    {
        return $this->signedIn;
    }

    /** Records the address and gives the account the test chose. */
    public function accountForRequest(string $email): ?User
    {
        $this->lookedUp[] = $email;

        return $this->account;
    }

    /** Counts the issue and gives a fixed code. */
    public function issueCode(User $account): ?string
    {
        $this->codesIssued++;

        return 'a-code';
    }

    /** Records the code that was mailed. */
    public function mailCode(User $account, string $email, string $code): void
    {
        $this->mailed[] = $code;
    }

    /** The member the test chose, whatever the address and code. */
    public function memberFor(string $email, string $code): ?User
    {
        return $this->member;
    }

    /** A fixed account id for Bob. */
    public function accountId(User $account): string
    {
        return 'uuid-of-bob';
    }

    /** Records the password; strong when it has seven characters or more. */
    public function passwordIsStrong(string $password): bool
    {
        $this->passwordsChecked[] = $password;

        return strlen($password) >= 7;
    }

    /** Records the password the account was given. */
    public function changePassword(User $account, string $password): void
    {
        $this->passwordsChanged[] = $password;
    }

    /** Whether the test made the mail service available. */
    public function mailIsConfigured(): bool
    {
        return $this->mailConfigured;
    }

}
