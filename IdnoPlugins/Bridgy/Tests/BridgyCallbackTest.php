<?php

declare(strict_types=1);

namespace IdnoPlugins\Bridgy\Tests;

use Tests\Support\PrivateSiteTestCase;

/**
 * The addresses Bridgy sends a member's browser back to record a connection are GET requests, and a session cookie alone does not
 * protect a GET that another site makes the browser follow. A callback changes the member's Bridgy status only with the one-use
 * `state` the member's own account page gave out; without it a cross-site link or redirect changes nothing.
 */
final class BridgyCallbackTest extends PrivateSiteTestCase
{
    private const ENABLED = 'account/bridgy/enabled/';

    /** @return array{0: string, 1: string} the member's session cookie and the state the account page puts in its callback address */
    private function memberAndState(): array
    {
        $cookie = $this->registerUser('alice');
        $page = $this->site()->request('GET', 'account/bridgy/', ['Cookie' => $cookie]);
        $this->assertSame(200, $page->status, $this->serverLog());
        $this->assertSame(1, preg_match('~account/bridgy/enabled/\?service=twitter&(?:amp;)?state=([0-9a-f]{32})~', $page->body, $found), 'the callback address carries a state');

        return [$cookie, $found[1]];
    }

    /** @return mixed the member's stored Bridgy record for a service */
    private function stored(string $service = 'twitter'): mixed
    {
        return $this->runInSite('$u = \Idno\Entities\User::getByHandle("alice"); return $u->bridgy[' . $this->literal($service) . '] ?? null;');
    }

    private function follow(string $cookie, string $query): int
    {
        $response = $this->site()->request('GET', self::ENABLED . '?' . $query, ['Cookie' => $cookie]);
        $this->assertSame(302, $response->status, 'a callback always ends with the redirect to the account page: ' . $this->serverLog());

        return $response->status;
    }

    public function testACallbackWithoutTheStateChangesNothing(): void
    {
        [$cookie] = $this->memberAndState();

        $this->follow($cookie, 'service=twitter&result=success&user=' . rawurlencode('https://brid.gy/twitter/evil') . '&key=k');
        $this->follow($cookie, 'service=twitter&state=' . str_repeat('0', 32) . '&result=success&user=' . rawurlencode('https://brid.gy/twitter/evil') . '&key=k');
        $this->follow($cookie, 'service[]=twitter&state[]=x&result=success');

        $this->assertNull($this->stored(), 'nothing was recorded');
    }

    public function testACallbackWithTheStateIsRecordedOnceAndTheStateCannotBeUsedAgain(): void
    {
        [$cookie, $state] = $this->memberAndState();
        $user = rawurlencode('https://brid.gy/twitter/alice');

        $this->follow($cookie, 'service=twitter&state=' . $state . '&result=success&user=' . $user . '&key=first');
        $this->assertSame(['status' => 'enabled', 'user' => 'https://brid.gy/twitter/alice', 'key' => 'first'], $this->stored());

        $this->follow($cookie, 'service=twitter&state=' . $state . '&result=success&user=' . $user . '&key=second');
        $this->assertSame('first', $this->stored()['key'], 'the same state is spent');
    }

    public function testAStateIsForOneServiceAndAnAddressThatIsNotHttpIsRefused(): void
    {
        [$cookie, $state] = $this->memberAndState();

        $this->follow($cookie, 'service=facebook&state=' . $state . '&result=success&user=' . rawurlencode('https://brid.gy/facebook/alice') . '&key=k');
        $this->assertNull($this->stored('facebook'), 'the state the page gave for Twitter does not work for another service');

        $this->follow($cookie, 'service=twitter&state=' . $state . '&result=success&user=' . rawurlencode('javascript:alert(1)') . '&key=k');
        $this->assertNull($this->stored(), 'an account address must be an http or https address');
    }
}
