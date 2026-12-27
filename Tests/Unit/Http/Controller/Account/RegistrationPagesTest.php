<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Account;

use Idno\Entities\User;
use Idno\Http\Controller\Account\NewAccount;
use Idno\Http\Controller\Account\RegistrationAdmission;
use Idno\Http\Controller\Account\RegistrationInvitation;
use Idno\Http\Controller\Account\RegistrationPages;
use Idno\Http\Controller\Account\Registrations;
use Idno\Http\Page\DrawnPage;
use Idno\Http\Page\ExactShellDrawer;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageDrawer;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Tests\Unit\Http\Page\FixedAddresses;
use Tests\Unit\Http\Page\RecordingMessages;

/**
 * The registration page's rules that the tests over HTTP (`Tests\Characterisation\RegistrationTest`) do not show: a handle of `0` and what a refused form's variables hold.
 */
final class RegistrationPagesTest extends TestCase
{
    private RegistrationsDouble $site;

    private RecordingMessages $messages;

    private ExactDrawer $drawer;

    /** Makes the registrations double, the recording messages and the drawer that the page uses. */
    protected function setUp(): void
    {
        $this->site = new RegistrationsDouble();
        $this->messages = new RecordingMessages();
        $this->drawer = new ExactDrawer();
    }

    /** The registration pages, drawn by the test's drawer with an English translation that returns text as given. */
    private function pages(): RegistrationPages
    {
        $translation = new class implements TemplateTranslation {
            /** The English rule, the count alone when no values are given. */
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return vsprintf($count === 1 || $count === -1 ? $singular : $plural, $subs === [] ? [$count] : $subs);
            }

            /** The locale of the stand-in translation: always en_US. */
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

        return new RegistrationPages(new PageRenderer($this->drawer, $translation, $this->drawer), $this->site, $this->messages, new FixedAddresses(), $translation);
    }

    /**
     * A POST of the registration form with the fields, as the page's context.
     *
     * @param array<string, mixed> $fields The form fields the request carries, by name.
     */
    private static function post(array $fields): PageContext
    {
        return new PageContext(Request::create('/account/register', 'POST', $fields), new SitePage('Idno\Pages\Account\Register', accountPage: true, methods: ['GET', 'POST']));
    }

    /** @return array<string, string> The fields of a valid registration, by name. */
    private static function valid(): array
    {
        return ['name' => 'Dana', 'handle' => 'dana', 'email' => 'dana@example.test', 'password' => 'a-long-passphrase', 'password2' => 'a-long-passphrase', 'code' => ''];
    }

    /**
     * Catches: a handle of `0` being accepted. The page has always counted `0` as no handle (PHP's `empty()`), and a profile at `/profile/0` is the 404 page
     * (a missing or `0` handle), so an account made with it could not be reached.
     */
    public function testAHandleOfZeroIsNoHandle(): void
    {
        $answer = $this->pages()->register(self::post(['handle' => '0'] + self::valid()));

        $this->assertSame(400, $answer->getStatusCode());
        $this->assertSame([], $this->site->created);
        $this->assertContains(['Please create a username.', 'alert-danger'], $this->messages->messages);
    }

    /**
     * Catches: the passwords a person typed coming back in the variables of a refused form (a template might print them in a field).
     */
    public function testARefusedFormNeverGivesBackThePasswords(): void
    {
        $this->pages()->register(self::post(['handle' => 'bad handle!'] + self::valid()));

        $this->assertStringNotContainsString('a-long-passphrase', serialize([$this->drawer->pages, $this->drawer->copies]));
    }
}

/** A drawer that records the templates, copies and pages it is asked to draw and draws the exact shell only; the shell is `<html>` around the body. */
final class ExactDrawer implements PageDrawer, ExactShellDrawer
{
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public array $templates = [];

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public array $copies = [];

    /** @var list<array{0: array<string, mixed>, 1: int, 2: string}> */
    public array $pages = [];

    /** The template type: always the web page. */
    public function templateType(): string
    {
        return 'default';
    }

    /** Never an API request. */
    public function isApiRequest(): bool
    {
        return false;
    }

    /** Does nothing: no session is open. */
    public function finishSession(): void
    {
    }

    /** Gives no trace of a forward. */
    public function forwardTrace(?array $frames): ?string
    {
        return null;
    }

    /** The site's address: always `https://example.com/`. */
    public function displayUrl(): string
    {
        return 'https://example.com/';
    }

    /** Returns the address unchanged. */
    public function urlWithVar(string $name, string $value, string $url): string
    {
        return $url;
    }

    /** Records the template and its variables and draws its name in brackets. */
    public function drawTemplate(string $name, array $vars): string
    {
        $this->templates[] = [$name, $vars];

        return '[' . $name . ']';
    }

    /** Refuses: the registration page is drawn in the exact shell. */
    public function drawPage(array $vars, int $status, string $shell = 'shell'): DrawnPage
    {
        throw new \LogicException('The registration page is drawn in the exact shell.');
    }

    /** Records the variables, status and shell it was asked for and draws the page body inside `<html>`. */
    public function drawPageInExactShell(array $vars, int $status, string $shell): DrawnPage
    {
        $this->pages[] = [$vars, $status, $shell];

        return new DrawnPage('<html>' . ($vars['body'] ?? '') . '</html>', []);
    }

    /** Records the template and its variables, as a copy, and draws its name in brackets. */
    public function drawTemplateOnACopy(string $name, array $vars): string
    {
        $this->copies[] = [$name, $vars];

        return '[' . $name . ']';
    }
}

/** A stand-in for the site's registration rules: it records the invitations checked and the accounts created, and says yes or no to each question as its public fields and fixed answers say. */
final class RegistrationsDouble implements Registrations
{
    public bool $hasAccounts = true;

    public bool $open = true;

    public ?RegistrationInvitation $invitation = null;

    /** @var list<array{string, string}> */
    public array $invitationsChecked = [];

    /** @var list<string> */
    public array $created = [];

    /** Whether the site has accounts, as the `hasAccounts` field says. */
    public function siteHasAccounts(): bool
    {
        return $this->hasAccounts;
    }

    /** No one is signed in. */
    public function signedInName(): ?string
    {
        return null;
    }

    /** Whether registration is open, as the `open` field says. */
    public function isOpen(): bool
    {
        return $this->open;
    }

    /** Always yes. */
    public function canAddUsers(): bool
    {
        return true;
    }

    /** Records the email and code checked and answers with the `invitation` field, or the invalid answer when it is null. */
    public function checkInvitation(string $email, string $code): RegistrationAdmission
    {
        $this->invitationsChecked[] = [$email, $code];

        return new RegistrationAdmission($this->invitation, $this->invitation === null ? RegistrationAdmission::INVALID : '');
    }

    /** No address is blocked. */
    public function emailIsBlocked(string $email): bool
    {
        return false;
    }

    /** No account exists for any address. */
    public function accountExistsForEmail(string $email): bool
    {
        return false;
    }

    /** No handle is taken. */
    public function handleIsTaken(string $handle): bool
    {
        return false;
    }

    /** A password is strong when it has seven or more characters. */
    public function passwordIsStrong(string $password): bool
    {
        return strlen($password) >= 7;
    }

    /** Every form validates. */
    public function validates(array $fields): bool
    {
        return true;
    }

    /** Records the handle and reports that the account could not be made. */
    public function create(string $email, string $handle, string $password, string $name, ?RegistrationInvitation $invitation): NewAccount
    {
        $this->created[] = $handle;

        return new NewAccount(NewAccount::FAILED);
    }

    /** Does nothing. */
    public function logOn(User $user): void
    {
    }

}
