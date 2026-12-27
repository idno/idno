<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Session;

use Idno\Entities\User;
use Idno\Http\Controller\Session\SessionPages;
use Idno\Http\Controller\Session\SignIn;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Idno\Security\LoginAttempts;
use Idno\Security\LoginThrottle;
use Idno\Security\Passwords;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Tests\Unit\Http\Controller\Discovery\DiscoveryDoubles;
use Tests\Unit\Http\Page\FixedAddresses;
use Tests\Unit\Http\Page\RecordingMessages;

require_once dirname(__DIR__) . '/Discovery/DiscoveryDoubles.php';

/**
 * The sign-in page's rules that the tests over HTTP (`Tests\Characterisation\SignInAndOutTest`) cannot show: what happens while another request is in the middle of its password check, and
 * what a name nobody has costs.
 */
final class SessionPagesTest extends TestCase
{
    /**
     * Builds the sign-in pages over the double, with a throttle held in memory, and with the given function (if any) standing for the
     * verification spent on a name nobody has.
     */
    private function pages(SignInDouble $site, ?\Closure $spend = null): SessionPages
    {
        $throttle = new LoginThrottle(new ArrayAdapter());
        $attempts = new LoginAttempts(static fn (): LoginThrottle => $throttle, static fn (): NullLogger => new NullLogger());

        return new SessionPages(DiscoveryDoubles::renderer(DiscoveryDoubles::drawer()), $site, new RecordingMessages(), new FixedAddresses(), $attempts, new Passwords(4), new class implements \Idno\Templating\TemplateTranslation {
            /** The English rule, the count alone when no values are given. */
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return vsprintf($count === 1 || $count === -1 ? $singular : $plural, $subs === [] ? [$count] : $subs);
            }

            /**
             * Says the language is American English.
             */
            public function locale(): string
            {
                return 'en_US';
            }

            /**
             * Gives the text as it is.
             */
            public function translate(string $text, array $subs = []): string
            {
                return $text;
            }
        }, $spend);
    }

    /**
     * Builds the context of a POST to the login page with the name and a wrong password.
     */
    private static function post(string $name): PageContext
    {
        $request = Request::create('/session/login', 'POST', ['email' => $name, 'password' => 'a wrong password', 'fwd' => '']);

        return new PageContext($request, new SitePage('Idno\Pages\Session\Login', methods: ['GET', 'POST']));
    }

    /**
     * Catches: the throttle being asked AFTER the password is checked. Requests that arrive together would each be in their own check before any of them
     * is counted, so each would get a guess: a password could be tried as many times as requests can be sent at once. Here every check starts another sign-in
     * for the same account while it runs, as parallel requests would, and exactly five checks may happen.
     */
    public function testRequestsInTheMiddleOfAPasswordCheckAreCountedSoOnlyFiveGuessesGetThrough(): void
    {
        $site = new SignInDouble();
        $pages = $this->pages($site);
        $depth = 0;
        $site->whileChecking = function () use ($pages, &$depth): void {
            if (++$depth < 12) {
                $pages->signIn(self::post('bob'));
            }
        };

        $pages->signIn(self::post('bob'));

        $this->assertSame(LoginThrottle::LIMIT, $site->checks, 'a sixth password check began while the first five were still running');
    }

    /**
     * Catches: a login for a name nobody has skipping the verification a wrong password costs, so that the time the page takes tells a visitor which names are
     * members' (the one message for the two is no use if the time differs). A member with a wrong password spends none of its own here: the double's check
     * stands for the real one.
     */
    public function testALoginForANameNobodyHasSpendsAVerificationAndAMemberWithAWrongPasswordDoesNot(): void
    {
        $spent = [];
        $site = new SignInDouble();
        $site->known = false;
        $pages = $this->pages($site, static function (string $password) use (&$spent): void {
            $spent[] = $password;
        });

        $pages->signIn(self::post('nobody-has-this-name'));

        $this->assertSame(['a wrong password'], $spent, 'one verification was spent on the password');
        $this->assertSame(0, $site->checks, 'there is no member whose password could be checked');

        $spent = [];
        $known = new SignInDouble();
        $this->pages($known, static function (string $password) use (&$spent): void {
            $spent[] = $password;
        })->signIn(self::post('bob'));
        $this->assertSame([], $spent, 'a member\'s own check is the cost: nothing more is spent');
        $this->assertSame(1, $known->checks);
    }
}

/**
 * A sign-in site of one member, Bob, who is known unless the test says otherwise; it counts the password checks and lets the test run code
 * during one.
 */
final class SignInDouble implements SignIn
{
    public bool $known = true;

    public int $checks = 0;

    public ?\Closure $whileChecking = null;

    /**
     * Says nobody is signed in.
     */
    public function currentUser(): ?User
    {
        return null;
    }

    /**
     * Says the request is not an API request.
     */
    public function isApiRequest(): bool
    {
        return false;
    }

    /**
     * Gives Bob's account, or none when the test says the name is unknown.
     */
    public function accountFor(string $login): ?User
    {
        if (!$this->known) {
            return null;
        }
        $user = (new \ReflectionClass(User::class))->newInstanceWithoutConstructor();
        $user->uuid = 'https://example.com/view/bob';

        return $user;
    }

    /**
     * Counts the check, runs the code the test set to run during it, and says the password is wrong.
     */
    public function checkPassword(User $user, string $password): bool
    {
        $this->checks++;
        if ($this->whileChecking !== null) {
            ($this->whileChecking)();
        }

        return false;
    }

    /**
     * Says any account may log on.
     */
    public function mayLogOn(User $user): bool
    {
        return true;
    }

    /**
     * Logs nobody on.
     */
    public function logOn(User $user): void
    {
    }

    /**
     * Logs nobody off.
     */
    public function logOff(): void
    {
    }

    /**
     * Gives a fixed API key.
     */
    public function apiKey(User $user): string
    {
        return 'key';
    }

    /**
     * Runs no listeners.
     */
    public function trigger(string $event, array $data): void
    {
    }

    /**
     * Gives the default template type.
     */
    public function templateType(): string
    {
        return 'default';
    }

    /**
     * Gives a fixed site title.
     */
    public function siteTitle(): string
    {
        return 'Example';
    }

    /**
     * Gives a fixed member title.
     */
    public function userTitle(User $user): string
    {
        return 'Member';
    }

    /**
     * Says the request is secure.
     */
    public function isSecure(): bool
    {
        return true;
    }

    /**
     * Gives the forward address as it was given.
     */
    public function decodeForward(string $value): string
    {
        return $value;
    }

    /**
     * Gives the login address with the forward address appended.
     */
    public function loginAddress(string $fwd): string
    {
        return 'https://example.com/session/login/?fwd=' . $fwd;
    }
}
