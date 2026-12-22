<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * A member whose email address the site blocks, on a site of the test's own (the blocklist is a setting): the session they had before the address
 * was blocked ends. That the right password no longer signs them in is `LoginFlowTest::testBlockedEmailCannotLogIn`.
 */
final class BlockedAddressSignInTest extends SignInSiteCase
{
    /** This class asserts its answers itself and records none (the site case asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException('BlockedAddressSignInTest records no answer.');
    }

    private function blockBobs(bool $blocked): void
    {
        $code = '$c = \\Idno\\Core\\Idno::site()->config(); ' . ($blocked ? '$c->addBlockedEmail("bob@example.com");' : '$c->blocked_emails = [];') . ' $c->save(); return true;';
        $this->assertTrue($this->runInSite($code));
    }

    /** Blocking an address that left the member's open session signed in would block nobody who was already there. */
    public function testBlockingAMembersAddressEndsTheSessionTheyHad(): void
    {
        $this->seedSharedSite();
        $this->clearTheThrottle();
        $before = $this->bobsSession();
        $this->blockBobs(true);
        try {
            $this->assertSame(404, $this->site()->request('GET', '/currentUser?_t=json', ['Cookie' => $before])->status, 'the session is nobody\'s');
            $form = $this->site()->request('GET', '/session/login', ['Cookie' => $before]);
            $this->assertSame(200, $form->status, 'the login page offers the form, as to a visitor, where a member is sent home');
            $this->assertStringContainsString('name="password"', $form->body);
        } finally {
            $this->blockBobs(false);
            $this->clearTheThrottle();
        }
    }
}
