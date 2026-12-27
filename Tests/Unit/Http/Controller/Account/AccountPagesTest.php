<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Account;

use Idno\Entities\User;
use Idno\Http\Controller\Account\AccountPages;
use Idno\Http\Controller\Account\MemberSettings;
use Idno\Http\Page\DrawnPage;
use Idno\Http\Page\ExactShellDrawer;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageDrawer;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use Idno\Security\FormToken;
use Idno\Security\HexTokenGenerator;
use Idno\Security\LoginAttempts;
use Idno\Security\LoginThrottle;
use Idno\Security\SessionTokenStorage;
use Idno\Templating\TemplateTranslation;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\CsrfTokenManager;
use Tests\Unit\Http\Page\FixedAddresses;
use Tests\Unit\Http\Page\RecordingMessages;

/**
 * The rules of the account settings that the tests over HTTP (`Tests\Characterisation\AccountSettingsAndToolsTest`) cannot reach one at a time: a member's account is left exactly as it was
 * whenever the current password is not right or the account is locked, and each other refusal leaves the rest of the form to be saved.
 */
final class AccountPagesTest extends TestCase
{
    private MemberSettingsDouble $site;

    private RecordingMessages $messages;

    private LoginThrottle $throttle;

    private FormToken $formToken;

    /** The page of the last `tools()` call, for what the service asked of it. */
    private ?PageContext $toolsPage = null;

    /** Makes the form token, the member double, the recording messages and a throttle that never locks. */
    protected function setUp(): void
    {
        $storage = new SessionTokenStorage();
        $this->formToken = new FormToken(new CsrfTokenManager(new HexTokenGenerator(), $storage, ''), $storage);
        $this->site = new MemberSettingsDouble();
        $this->messages = new RecordingMessages();
        $this->throttle = new LoginThrottle(new ArrayAdapter(), static fn (): int => 0);
    }

    /** The account pages over the doubles, drawing with the fixed drawer. */
    private function pages(): AccountPages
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

            /** The text itself, with the values put in when there are any. */
            public function translate(string $text, array $subs = []): string
            {
                return $subs === [] ? $text : vsprintf($text, $subs);
            }
        };
        $throttle = $this->throttle;
        $drawer = new AccountDrawer();

        return new AccountPages(
            new PageRenderer($drawer, $translation, $drawer),
            $this->site,
            $this->messages,
            new FixedAddresses(),
            new LoginAttempts(static fn (): LoginThrottle => $throttle, static fn () => new NullLogger()),
            $translation,
            $this->formToken
        );
    }

    /**
     * Posts the account settings form with the fields.
     *
     * @param array<string, mixed> $fields the form fields by name
     */
    private function save(array $fields): \Symfony\Component\HttpFoundation\Response
    {
        $page = new PageContext(Request::create('/account/settings/', 'POST', $fields), new SitePage('Idno\Pages\Account\Settings', accountPage: true, methods: ['POST']));

        return $this->pages()->saveSettings($page);
    }

    /** How many error messages the page has shown. */
    private function errors(): int
    {
        return count(array_filter($this->messages->messages, static fn (array $m): bool => $m[1] === 'alert-danger'));
    }

    /**
     * Catches: a new email address or password being stored, the name included, when the current password was wrong: a stolen session alone must not
     * be able to take the account over.
     */
    public function testAWrongCurrentPasswordChangesNothingAtAll(): void
    {
        $answer = $this->save(['name' => 'New Name', 'email' => 'new@example.com', 'password' => 'a-new-password-1', 'current_password' => 'wrong']);

        $this->assertSame(302, $answer->getStatusCode());
        $this->assertSame([], $this->site->applied, 'nothing was assigned');
        $this->assertSame(0, $this->site->saves, 'nothing was stored');
        $this->assertSame(1, $this->errors());
        $this->assertCount(1, $this->messages->messages, 'no "saved" message either');

        // a new password alone, with a wrong current one, is refused just the same
        $this->save(['password' => 'a-new-password-1', 'current_password' => 'wrong']);

        $this->assertSame([], $this->site->applied, 'a new password alone was not assigned either');
        $this->assertSame(0, $this->site->saves);
        $this->assertSame(2, $this->errors());
    }

    /**
     * Catches: a member who types their own address in other letters being asked for their password and then told that someone is already using their
     * own address.
     */
    public function testTheMembersOwnAddressInOtherLettersIsNoChange(): void
    {
        $this->site->taken = ['bob@example.com'];

        $this->save(['name' => 'New Name', 'email' => 'Bob@Example.COM']);

        $this->assertSame(0, $this->site->passwordsChecked, 'no password was asked for');
        $this->assertSame([['name' => 'New Name', 'handle' => '', 'email' => '', 'password' => '', 'timezone' => '']], $this->site->applied);
        $this->assertSame(0, $this->errors(), 'and the member was not told their own address is taken');
    }

    /**
     * Catches: an address that is not an address, or a handle that is taken, being dropped without a word (the member believes the change was made), and
     * "Your details were saved." claiming a refused field when it was the only one asked for.
     */
    public function testARefusedAddressOrHandleIsSaidSoAndNeverCalledSaved(): void
    {
        $this->site->unusableHandles = ['taken'];

        $this->save(['email' => 'not an address', 'handle' => 'taken', 'current_password' => MemberSettingsDouble::PASSWORD]);

        $this->assertSame('', $this->site->applied[0]['email']);
        $this->assertSame('', $this->site->applied[0]['handle']);
        $this->assertSame(2, $this->errors(), 'each refused field has its message');
        $this->assertCount(2, $this->messages->messages, 'and nothing says the details were saved');

        // the other fields still save, and then the member is told so
        $this->save(['name' => 'Kept Name', 'handle' => 'taken']);

        $this->assertSame('Kept Name', $this->site->applied[1]['name']);
        $this->assertSame(3, $this->errors());
        $this->assertCount(4, $this->messages->messages, 'the refused handle is said, and the saved name is too');
    }

    /** Catches: a member who retypes their own handle in capitals being told it is taken. */
    public function testTheMembersOwnHandleInOtherLettersIsNoChangeAndNotTaken(): void
    {
        $this->site->unusableHandles = ['bob'];

        $this->save(['handle' => 'BOB']);

        $this->assertSame('', $this->site->applied[0]['handle']);
        $this->assertSame(0, $this->errors());
    }

    /** Catches: a time zone changed in the same save as a refused field being stored without a word that anything was saved. */
    public function testATimeZoneSavedBesideARefusedFieldIsSaidToBeSaved(): void
    {
        $this->site->unusableHandles = ['taken'];

        $this->save(['handle' => 'taken', 'timezone' => 'Europe/London']);

        $this->assertSame('Europe/London', $this->site->applied[0]['timezone']);
        $this->assertSame(1, $this->errors());
        $this->assertCount(2, $this->messages->messages, 'the refusal and the save are both said');
    }

    /** Catches: a missing current password being accepted as an empty one that happens to match. */
    public function testNoCurrentPasswordAtAllIsRefusedToo(): void
    {
        $this->save(['email' => 'new@example.com']);

        $this->assertSame([], $this->site->applied);
        $this->assertSame(1, $this->errors());
    }

    /**
     * Catches: a locked account being able to change its address by guessing: after five wrong passwords the sixth, even the right one, is refused
     * before the password is looked at.
     */
    public function testAfterFiveWrongPasswordsTheRightOneIsNotEvenChecked(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->save(['email' => 'new@example.com', 'current_password' => 'wrong']);
        }
        $this->assertSame(5, $this->site->passwordsChecked);

        $this->save(['email' => 'new@example.com', 'current_password' => MemberSettingsDouble::PASSWORD]);

        $this->assertSame(5, $this->site->passwordsChecked, 'the sixth is refused for the throttle first');
        $this->assertSame([], $this->site->applied);
        $this->assertSame(0, $this->site->saves);
        $this->assertSame(6, $this->errors());
    }

    /** Catches: a right current password not clearing the count, so that a member who mistyped four times is locked out by their next mistake. */
    public function testTheRightPasswordClearsTheCountOfWrongOnes(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->save(['email' => 'new@example.com', 'current_password' => 'wrong']);
        }
        $this->save(['email' => 'new@example.com', 'current_password' => MemberSettingsDouble::PASSWORD]);
        $this->assertSame('new@example.com', $this->site->applied[0]['email']);

        for ($i = 0; $i < 5; $i++) {
            $this->save(['email' => 'other@example.com', 'current_password' => 'wrong']);
        }

        $this->assertSame(10, $this->site->passwordsChecked, 'all five were looked at: the count started again');
    }

    /** Catches: the name or time zone asking for the current password (the form always posts the stored address), and the stored address counting as a change. */
    public function testTheNameAndTheTimeZoneAloneAskForNoPassword(): void
    {
        $this->save(['name' => 'New Name', 'email' => 'bob@example.com', 'handle' => 'bob', 'timezone' => ' Europe/London ']);

        $this->assertSame(0, $this->site->passwordsChecked);
        $this->assertSame([['name' => 'New Name', 'handle' => '', 'email' => '', 'password' => '', 'timezone' => 'Europe/London']], $this->site->applied);
        $this->assertSame(1, $this->site->saves);
        $this->assertSame(0, $this->errors());
    }

    /**
     * Catches: an address another member has being stored, or its message printing the typed address as markup, or the refusal stopping the rest of the
     * form from being saved.
     */
    public function testATakenAddressIsRefusedAndEscapedAndTheRestIsSaved(): void
    {
        $this->site->taken = ["o'brien@example.com"];

        $this->save(['name' => 'Kept Name', 'email' => "o'brien@example.com", 'current_password' => MemberSettingsDouble::PASSWORD]);

        $this->assertSame('', $this->site->applied[0]['email']);
        $this->assertSame('Kept Name', $this->site->applied[0]['name']);
        $this->assertSame(1, $this->errors());
        $this->assertStringContainsString('o&#039;brien@example.com', $this->messages->messages[0][0]);
        $this->assertStringNotContainsString("o'brien", $this->messages->messages[0][0]);
        $this->assertSame(1, $this->site->saves);
    }

    /** Catches: a password the site refuses being set, or the refusal ending the save (the other fields still apply). */
    public function testAWeakPasswordIsRefusedAndTheRestIsSaved(): void
    {
        $this->site->strong = false;

        $this->save(['name' => 'Kept Name', 'password' => 'abc', 'current_password' => MemberSettingsDouble::PASSWORD]);

        $this->assertSame('', $this->site->applied[0]['password']);
        $this->assertSame('Kept Name', $this->site->applied[0]['name']);
        $this->assertSame(1, $this->errors());
        $this->assertSame(1, $this->site->saves);
    }

    /** Catches: a good new password not being assigned, and the page telling the member it was changed when it was not. */
    public function testAGoodPasswordIsAssignedAndSaid(): void
    {
        $this->save(['password' => ' a-new-password-1 ', 'current_password' => MemberSettingsDouble::PASSWORD]);

        $this->assertSame('a-new-password-1', $this->site->applied[0]['password']);
        $this->assertSame(0, $this->errors());
        $this->assertCount(2, $this->messages->messages, 'the change, then the save');
    }

    /**
     * Catches: a field sent as a list (`password[]=x`) being a server error, or being taken as a password that asks for the current one: it is an empty
     * field. And a value of `0`, which `empty()` has always read as nothing, being stored as a name.
     */
    public function testAFieldSentAsAListIsEmptyAndZeroIsNothing(): void
    {
        $answer = $this->save(['name' => '0', 'password' => ['x'], 'email' => ['y'], 'handle' => ['z'], 'timezone' => ['t']]);

        $this->assertSame(302, $answer->getStatusCode());
        $this->assertSame(0, $this->site->passwordsChecked);
        $this->assertSame([['name' => '', 'handle' => '', 'email' => '', 'password' => '', 'timezone' => '']], $this->site->applied);
    }

    /**
     * Asks the tools page for its content, as a script (an XMLHttpRequest) unless told otherwise.
     *
     * @param array<string, string> $query the query values of the request
     */
    private function tools(array $query, bool $script = true): \Symfony\Component\HttpFoundation\Response
    {
        $server = $script ? ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'] : [];
        $this->toolsPage = new PageContext(Request::create('/account/settings/tools/', 'GET', $query, [], [], $server), new SitePage('Idno\Pages\Account\Settings\Tools', accountPage: true));

        return $this->pages()->tools($this->toolsPage);
    }

    /**
     * Catches: the API key being handed to a script that does not carry the session's form token (another site's page making the member's browser ask),
     * or to a request that is not a script's at all (the page the browser loads must never hold the key).
     */
    public function testTheKeyIsGivenOnlyToAScriptThatCarriesTheFormToken(): void
    {
        foreach ([[], [FormToken::FIELD => str_repeat('0', 64)], [FormToken::FIELD => ['x']], [FormToken::FIELD => 'short']] as $query) {
            $answer = $this->tools($query);

            $this->assertSame(403, $answer->getStatusCode(), json_encode($query));
            $this->assertStringNotContainsString(MemberSettingsDouble::KEY, (string) $answer->getContent());
        }
        $this->assertSame(0, $this->site->keysGiven, 'the key was never even looked up');

        $page = $this->tools([FormToken::FIELD => $this->formToken->value()], script: false);
        $this->assertSame(200, $page->getStatusCode());
        $this->assertStringNotContainsString(MemberSettingsDouble::KEY, (string) $page->getContent(), 'the page the browser loads holds no key');
        $this->assertSame(0, $this->site->keysGiven);
    }

    /** Catches: the key being cached by the browser or a proxy, or read as markup, once a script has been given it. */
    public function testTheKeyIsJsonSentNoStoreAndNosniff(): void
    {
        $answer = $this->tools([FormToken::FIELD => $this->formToken->value()]);

        $this->assertInstanceOf(JsonResponse::class, $answer);
        $this->assertSame(MemberSettingsDouble::KEY, json_decode((string) $answer->getContent(), true));
        $this->assertSame('nosniff', $answer->headers->get('X-Content-Type-Options'));
        $this->assertSame(['Cache-Control' => ['private, no-store']], $this->toolsPage?->cachingLines());
    }

    /** Catches: "revoke" doing nothing, or any other value of the form's `_method` revoking the key. */
    public function testOnlyRevokeRevokesTheKey(): void
    {
        $post = fn (array $fields) => $this->pages()->saveTools(new PageContext(Request::create('/account/settings/tools/', 'POST', $fields), new SitePage('Idno\Pages\Account\Settings\Tools', accountPage: true, methods: ['POST'])));

        $post(['_method' => ['revoke']]);
        $post(['_method' => 'delete']);
        $post([]);
        $this->assertSame(0, $this->site->revoked);

        $answer = $post(['_method' => 'revoke']);
        $this->assertSame(1, $this->site->revoked);
        $this->assertSame(302, $answer->getStatusCode());
        $this->assertSame('https://example.com/', $answer->headers->get('Location'));
    }
}

/** A page drawer that stands in for the site's: pages come out as a bare shell holding the body, templates as their name in brackets. */
final class AccountDrawer implements PageDrawer, ExactShellDrawer
{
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

    /** A bare page holding the body variable. */
    public function drawPage(array $vars, int $status, string $shell = 'shell'): DrawnPage
    {
        return new DrawnPage('<html>' . ($vars['body'] ?? '') . '</html>', []);
    }

    /** Draws as drawPage() does. */
    public function drawPageInExactShell(array $vars, int $status, string $shell): DrawnPage
    {
        return $this->drawPage($vars, $status, $shell);
    }

    /** The template's name in brackets. */
    public function drawTemplateOnACopy(string $name, array $vars): string
    {
        return '[' . $name . ']';
    }
}

/** The member's account operations, with a fixed member, a known current password and counters for what the pages asked of it. */
final class MemberSettingsDouble implements MemberSettings
{
    public const PASSWORD = 'the-made-up-current-password';

    public bool $strong = true;

    /** @var list<string> */
    public array $taken = [];

    public int $passwordsChecked = 0;

    public int $saves = 0;

    public const KEY = 'a-made-up-api-key';

    public int $keysGiven = 0;

    public int $revoked = 0;

    /** @var list<array<string, string>> */
    public array $applied = [];

    private User $member;

    /** Makes a member record without running its constructor. */
    public function __construct()
    {
        $this->member = (new \ReflectionClass(User::class))->newInstanceWithoutConstructor();
    }

    /** The one member. */
    public function currentMember(): User
    {
        return $this->member;
    }

    /** A fixed account address for Bob. */
    public function accountId(User $member): string
    {
        return 'https://example.com/view/bob';
    }

    /** Bob's email address. */
    public function emailOf(User $member): string
    {
        return 'bob@example.com';
    }

    /** Bob's handle. */
    public function handleOf(User $member): string
    {
        return 'bob';
    }

    /** Counts the check; true only for the made-up current password. */
    public function checkPassword(User $member, #[\SensitiveParameter] string $password): bool
    {
        $this->passwordsChecked++;

        return $password === self::PASSWORD;
    }

    /** Whether the address is in the list of taken ones. */
    public function emailTaken(string $email): bool
    {
        return in_array($email, $this->taken, true);
    }

    /** @var list<string> */
    public array $unusableHandles = [];

    /** Whether the handle is not in the list of unusable ones. */
    public function handleIsUsable(string $handle): bool
    {
        return !in_array($handle, $this->unusableHandles, true);
    }

    /** The strength the test set. */
    public function passwordIsStrong(#[\SensitiveParameter] string $password): bool
    {
        return $this->strong;
    }

    /** Records the values the page applied to the member. */
    public function apply(User $member, string $name, string $handle, string $email, #[\SensitiveParameter] string $password, string $timezone): void
    {
        $this->applied[] = ['name' => $name, 'handle' => $handle, 'email' => $email, 'password' => $password, 'timezone' => $timezone];
    }

    /** Counts the request and gives the made-up API key. */
    public function apiKeyForToolsPage(User $member): string
    {
        $this->keysGiven++;

        return self::KEY;
    }

    /** Counts the revocation. */
    public function revokeApiKey(User $member): void
    {
        $this->revoked++;
    }

    /** Counts the save and succeeds. */
    public function save(User $member): bool
    {
        $this->saves++;

        return true;
    }
}
