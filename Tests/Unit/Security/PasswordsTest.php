<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use Idno\Security\Passwords;
use PHPUnit\Framework\TestCase;

/**
 * How passwords are hashed and checked: trimmed, hashed at the full cost by default, refused when empty or too long, and old hashes are checked and upgraded as the rules say.
 */
final class PasswordsTest extends TestCase
{
    /**
     * A password hasher at the lowest cost, so tests are quick.
     */
    private function passwords(): Passwords
    {
        return new Passwords(4);
    }

    public function testTrims(): void
    {
        $passwords = $this->passwords();
        $hash = $passwords->hash("  secret-words \n");

        $this->assertTrue($passwords->verify($hash, 'secret-words'));
        $this->assertTrue($passwords->verify($hash, "\tsecret-words  "));
        $this->assertTrue(password_verify('secret-words', $hash), 'the stored hash is of the trimmed password');
    }

    /** A site's new hashes are bcrypt at twelve: only the test environment's configuration asks for less, and a weaker default would weaken every site. */
    public function testANewHashIsMadeAtTheFullCostUnlessAskedOtherwise(): void
    {
        $info = password_get_info((new Passwords())->hash('correct-horse-battery-9'));

        $this->assertSame('2y', $info['algo']);
        $this->assertSame(12, $info['options']['cost']);
    }

    public function testSpendingAVerificationCostsOneBcryptAtTheSitesCostAndSaysNothing(): void
    {
        $passwords = new Passwords();
        $nobody = (new \ReflectionClassConstant(Passwords::class, 'NOBODY'))->getValue();

        $this->assertSame(Passwords::COST, password_get_info($nobody)['options']['cost'], 'as dear as a member\'s hash');
        $this->assertFalse(password_verify('anything', $nobody));
        $this->assertNull($passwords->spendVerification('a password'));
        $this->assertNull($passwords->spendVerification(''), 'an empty password costs nothing, as it does for a member');
    }

    public function testEmptyIsRefused(): void
    {
        $passwords = $this->passwords();
        foreach (['', '   ', "\n"] as $empty) {
            try {
                $passwords->hash($empty);
                $this->fail('an empty password is refused');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
            $this->assertFalse($passwords->verify($passwords->hash('x'), $empty));
        }
    }

    public function testAnOverlongPasswordIsRefusedAsAnInvalidArgument(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->passwords()->hash(str_repeat('a', 4097));
    }

    public function testANewHashOfALongPasswordDistinguishesByte73(): void
    {
        $passwords = $this->passwords();
        $hash = $passwords->hash(str_repeat('a', 72) . 'x');

        $this->assertTrue($passwords->verify($hash, str_repeat('a', 72) . 'x'));
        $this->assertFalse($passwords->verify($hash, str_repeat('a', 72) . 'y'));
        $this->assertFalse($passwords->verify($hash, str_repeat('a', 72)));
        $this->assertSame($hash, $passwords->verifyAndRehash($hash, str_repeat('a', 72) . 'x'), 'a hash it made is fine as it is');
    }

    public function testANewHashOfANulPasswordCountsEveryByte(): void
    {
        $passwords = $this->passwords();
        $hash = $passwords->hash("a\0b");

        $this->assertTrue($passwords->verify($hash, "a\0b"));
        $this->assertFalse($passwords->verify($hash, "a\0c"));
        $this->assertFalse($passwords->verify($hash, 'a'));
    }

    public function testALegacyHashNeedsRehash(): void
    {
        $passwords = $this->passwords();
        $cost10 = password_hash('plain-one', PASSWORD_BCRYPT, ['cost' => 10]);

        $this->assertTrue($passwords->needsRehash($cost10), 'a hash of another cost');
        $upgraded = $passwords->verifyAndRehash($cost10, 'plain-one');
        $this->assertNotNull($upgraded);
        $this->assertNotSame($cost10, $upgraded);
        $this->assertSame($upgraded, $passwords->verifyAndRehash($upgraded, 'plain-one'), 'once is enough');
        $this->assertNull($passwords->verifyAndRehash($cost10, 'plain-two'));

    }

    public function testAnOldHashOfALongPasswordIsNeverReplacedAndNeverTrustsTheTypedTail(): void
    {
        $passwords = $this->passwords();
        $real = str_repeat('a', 72) . 'real-tail';
        $old = password_hash($real, PASSWORD_BCRYPT, ['cost' => 4]);

        $this->assertFalse($passwords->needsRehash($old), 'the hash alone does not tell: it is bcrypt of the right cost');
        $this->assertSame($old, $passwords->verifyAndRehash($old, $real), 'typed correctly: accepted, hash unchanged');
        $this->assertSame($old, $passwords->verifyAndRehash($old, str_repeat('a', 72) . 'a different tail'), 'typed with another tail: accepted as before, hash unchanged');
        $this->assertSame($old, $passwords->verifyAndRehash($old, str_repeat('a', 72) . 'a different tail'), 'and on every later login');
        $this->assertSame($old, $passwords->verifyAndRehash($old, $real), 'the real password still works');
        $this->assertNull($passwords->verifyAndRehash($old, str_repeat('b', 80)), 'a different start is wrong');
    }

    public function testAnOldHashOfANulPasswordIsNeverReplaced(): void
    {
        $passwords = $this->passwords();
        // PHP's password_hash() refuses a NUL byte now; an older one made the hash of the part before it.
        $old = crypt('mid', '$2y$04$' . substr(strtr(base64_encode(random_bytes(16)), '+', '.'), 0, 22));

        $this->assertSame($old, $passwords->verifyAndRehash($old, "mid\0dle"));
        $this->assertSame($old, $passwords->verifyAndRehash($old, "mid\0other tail"), 'bcrypt stopped at the NUL byte');
        $this->assertNull($passwords->verifyAndRehash($old, "mix\0dle"));
    }

    public function testAnOldHashOfAShortPasswordIsUpgradedOnce(): void
    {
        $passwords = $this->passwords();
        $old = password_hash('short-one', PASSWORD_BCRYPT, ['cost' => 5]);

        $new = $passwords->verifyAndRehash($old, 'short-one');
        $this->assertNotNull($new);
        $this->assertNotSame($old, $new);
        $this->assertSame($new, $passwords->verifyAndRehash($new, 'short-one'));
        $this->assertNull($passwords->verifyAndRehash($old, 'short-two'), 'a wrong short password is refused');
    }

    public function testAWrongOrMalformedHashVerifiesNothing(): void
    {
        $passwords = $this->passwords();
        $this->assertNull($passwords->verifyAndRehash('', 'x'));
        $this->assertNull($passwords->verifyAndRehash('not a hash', 'x'));
    }
}
