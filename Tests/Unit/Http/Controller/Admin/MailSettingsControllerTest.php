<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Admin;

use Idno\Http\Controller\Admin\MailSettings;
use Idno\Http\Controller\MailSettingsController;
use Idno\Http\Controller\Admin\MailTestResult;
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
 * The email settings form and the test mail on a double of what they ask the site: when the stored password is kept, replaced or removed, what a form with
 * a wrong value does, and that what a mail server said is never printed as markup.
 */
final class MailSettingsControllerTest extends TestCase
{
    private MailDouble $site;

    private MailDrawer $drawer;

    private RecordingMessages $messages;

    /** Builds the mail settings page over the doubles of the settings, the drawing and the messages, with an English translation. */
    private function pages(): MailSettingsController
    {
        $this->site = new MailDouble();
        $this->drawer = new MailDrawer();
        $this->messages = new RecordingMessages();
        $translation = new class implements \Idno\Templating\TemplateTranslation {
            /** The English rule, the count alone when no values are given. */
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return vsprintf($count === 1 || $count === -1 ? $singular : $plural, $subs === [] ? [$count] : $subs);
            }

            /** The locale: `en_US`. */
            public function locale(): string
            {
                return 'en_US';
            }

            /** Fills in the values and returns the text otherwise unchanged. */
            public function translate(string $text, array $subs = []): string
            {
                return vsprintf($text, $subs);
            }
        };

        return new MailSettingsController(new PageRenderer($this->drawer, $translation, $this->drawer), $this->site, $translation, $this->messages, new FixedAddresses());
    }

    /**
     * A POST of the settings form to the path with the fields.
     *
     * @param array<string, mixed> $fields The form fields posted, by name.
     */
    private static function posted(string $path, array $fields): PageContext
    {
        return new PageContext(Request::create($path, 'POST', $fields), new SitePage('Idno\Pages\Admin\Email', settingsPage: true, methods: ['POST']));
    }

    /** @return array<string, string> */
    private static function valid(): array
    {
        return ['from_email' => 'a@example.org', 'smtp_host' => 'smtp.example.org', 'smtp_port' => '587', 'smtp_secure' => 'tls', 'smtp_username' => 'user'];
    }

    /**
     * The password field is "keep what you have" when empty or only spaces, "replace" when typed, and "remove" when asked for or when there is no user name to
     * sign in as. Catches: saving the form to change the From address wiping the SMTP password the administrator cannot see, or a typed password ignored.
     */
    public function testThePasswordIsKeptReplacedOrRemoved(): void
    {
        foreach ([
            'empty' => [self::valid() + ['smtp_password' => ''], ['', false]],
            'spaces' => [self::valid() + ['smtp_password' => '   '], ['', false]],
            'an array' => [self::valid() + ['smtp_password' => ['x']], ['', false]],
            'typed' => [self::valid() + ['smtp_password' => 'new-fake'], ['new-fake', false]],
            'remove' => [self::valid() + ['smtp_password' => '', 'smtp_password_remove' => '1'], ['', true]],
            'a typed one beats remove' => [self::valid() + ['smtp_password' => 'new-fake', 'smtp_password_remove' => '1'], ['new-fake', false]],
            'no user name' => [['smtp_username' => ''] + self::valid(), ['', true]],
        ] as $what => [$fields, $expected]) {
            $pages = $this->pages();
            $answer = $pages->save(self::posted('/admin/email/', $fields));

            $this->assertSame(302, $answer->getStatusCode(), $what);
            $this->assertSame([$expected], array_map(static fn (array $call): array => [$call[1], $call[2]], $this->site->saves), $what);
        }
    }

    /**
     * Catches: the page saying "saved" (and sending the administrator to the test mail) when the database refused the settings.
     */
    public function testASaveTheDatabaseRefusesIsSaidSoAndNeverCalledSaved(): void
    {
        $pages = $this->pages();
        $this->site->saveWorks = false;

        $answer = $pages->save(self::posted('/admin/email/', self::valid()));

        $this->assertSame(302, $answer->getStatusCode());
        $this->assertCount(1, $this->messages->messages);
        $this->assertSame('alert-danger', $this->messages->messages[0][1]);
        $this->assertStringNotContainsString('#test', (string) $answer->headers->get('Location'));
    }

    /**
     * A form with a wrong value stores nothing and is drawn again at 400 with a message for the wrong field. Catches: a bad mail host saved and every mail
     * silently lost afterwards, and a refused form that loses what the administrator typed.
     */
    public function testAFormWithAWrongValueIsNotSavedAndIsDrawnAgain(): void
    {
        $pages = $this->pages();

        $answer = $pages->save(self::posted('/admin/email/', ['smtp_host' => 'https://smtp.example.org', 'smtp_password' => 'typed-fake'] + self::valid()));

        $this->assertSame(400, $answer->getStatusCode());
        $this->assertSame([], $this->site->saves);
        [$name, $vars] = $this->drawer->copies[0];
        $this->assertSame('admin/email', $name);
        $this->assertSame(['smtp_host'], array_keys($vars['errors']));
        $this->assertSame('https://smtp.example.org', $vars['values']['smtp_host'], 'what was typed is drawn again');
        $this->assertStringNotContainsString('typed-fake', serialize([$this->drawer->copies, $this->drawer->pages]), 'the password is drawn nowhere');
    }

    /**
     * The form is drawn on a copy, so the stored user name is no variable of the page. Catches: the page's JSON output printing the mail user name.
     */
    public function testTheFormIsDrawnOnACopyAndNoPageVariableHoldsTheUserName(): void
    {
        $pages = $this->pages();
        $this->site->values['smtp_username'] = 'stored-fake-user';
        $this->site->password = true;

        $pages->form(new PageContext(Request::create('/admin/email/'), new SitePage('Idno\Pages\Admin\Email', settingsPage: true)));

        $this->assertSame(['title', 'body'], array_keys($this->drawer->pages[0][0]), 'the page has no variable but its title and body: the form\'s values are on the copy');
        $this->assertStringNotContainsString('stored-fake-user', serialize($this->drawer->pages));
        $this->assertSame('stored-fake-user', $this->drawer->copies[0][1]['values']['smtp_username']);
        $this->assertTrue($this->drawer->copies[0][1]['has_password']);
    }

    /**
     * What the mail server answered, an address and an exception's text are shown as text, never as markup. Catches: a hostile mail server's reply (or an
     * address that survives validation) becoming HTML in the administrator's page.
     */
    public function testWhatTheTestMailReportsIsEscaped(): void
    {
        $pages = $this->pages();
        $this->site->result = new MailTestResult(false, 'The server said <script>alert(1)</script>');
        $pages->sendTest(self::posted('/admin/emailtest/', ['to_email' => 'admin@example.net']));
        $this->site->result = new MailTestResult(false, '<b>trouble</b>', true);
        $pages->sendTest(self::posted('/admin/emailtest/', ['to_email' => 'admin@example.net']));

        $this->assertCount(2, $this->messages->messages);
        foreach ($this->messages->messages as [$html, $type]) {
            $this->assertSame('alert-danger', $type);
            $this->assertStringNotContainsString('<', $html);
        }
        $this->assertSame('&lt;b&gt;trouble&lt;/b&gt;', $this->messages->messages[1][0]);
    }

    /** Catches: a test mail sent to something that is not an address, or a success that says nothing. */
    public function testTheTestMailNeedsAnAddress(): void
    {
        $pages = $this->pages();

        $pages->sendTest(self::posted('/admin/emailtest/', ['to_email' => ['a@example.net']]));
        $pages->sendTest(self::posted('/admin/emailtest/', ['to_email' => 'nobody']));
        $this->assertSame([], $this->site->sent, 'nothing was sent');
        $this->assertCount(2, $this->messages->messages);

        $this->site->result = new MailTestResult(true, '');
        $answer = $pages->sendTest(self::posted('/admin/emailtest/', ['to_email' => ' admin@example.net ']));
        $this->assertSame(['admin@example.net'], $this->site->sent);
        $this->assertSame('https://example.com/admin/email#test', $answer->headers->get('Location'));
        $this->assertSame('alert-info', $this->messages->messages[2][1]);
    }
}

/**
 * Stands in for the mail settings: holds the values, records what is saved and which addresses got a test mail, and answers what the test
 * sets.
 */
final class MailDouble implements MailSettings
{
    /** @var array<string, string> */
    public array $values = ['from_email' => '', 'from_name' => '', 'reply_to_email' => '', 'smtp_host' => '', 'smtp_port' => '', 'smtp_secure' => 'tls', 'smtp_username' => ''];

    public bool $password = false;

    /** @var list<array{0: array<string, string>, 1: string, 2: bool}> */
    public array $saves = [];

    /** @var list<string> */
    public array $sent = [];

    public MailTestResult $result;

    /** Starts with a test mail result of success. */
    public function __construct()
    {
        $this->result = new MailTestResult(true, '');
    }

    /** The stored values the test sets. */
    public function storedValues(): array
    {
        return $this->values;
    }

    /** No setting is fixed by the configuration. */
    public function fixedSettings(): array
    {
        return [];
    }

    /** Whether the test says a password is stored. */
    public function hasPassword(): bool
    {
        return $this->password;
    }

    /** Mail is never configured. */
    public function isConfigured(): bool
    {
        return false;
    }

    /** A fixed sender. */
    public function sender(): string
    {
        return 'Site <a@example.org>';
    }

    /** No member email address. */
    public function currentMemberEmail(): string
    {
        return '';
    }

    public bool $saveWorks = true;

    /** Records the call and answers whether the test lets saving work. */
    public function save(array $values, string $password, bool $removePassword): bool
    {
        $this->saves[] = [$values, $password, $removePassword];

        return $this->saveWorks;
    }

    /** Records the address and returns the result the test sets. */
    public function sendTest(string $to): MailTestResult
    {
        $this->sent[] = $to;

        return $this->result;
    }
}

/** Stands in for the site's drawing: records the pages and template copies drawn, and refuses to draw in an exact shell. */
final class MailDrawer implements PageDrawer, ExactShellDrawer
{
    /** @var list<array{0: array<string, mixed>, 1: int, 2: string}> */
    public array $pages = [];

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public array $copies = [];

    /** The template type the page is drawn in: always `default`. */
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

    /** Gives no forward trace. */
    public function forwardTrace(?array $frames): ?string
    {
        return null;
    }

    /** The site's address: `https://example.com/`. */
    public function displayUrl(): string
    {
        return 'https://example.com/';
    }

    /** Returns the address unchanged. */
    public function urlWithVar(string $name, string $value, string $url): string
    {
        return $url;
    }

    /** Returns the template's name in square brackets. */
    public function drawTemplate(string $name, array $vars): string
    {
        return '[' . $name . ']';
    }

    /** Records the variables, status and shell, and returns the body in an html element. */
    public function drawPage(array $vars, int $status, string $shell = 'shell'): DrawnPage
    {
        $this->pages[] = [$vars, $status, $shell];

        return new DrawnPage('<html>' . ($vars['body'] ?? '') . '</html>', []);
    }

    /** Not expected: the settings pages are drawn in the page shell. */
    public function drawPageInExactShell(array $vars, int $status, string $shell): DrawnPage
    {
        throw new \LogicException('The settings pages are drawn in the page shell.');
    }

    /** Records the template and its variables, and returns the template's name in square brackets. */
    public function drawTemplateOnACopy(string $name, array $vars): string
    {
        $this->copies[] = [$name, $vars];

        return '[' . $name . ']';
    }
}
