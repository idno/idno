<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Webhooks;

use IdnoPlugins\Webhooks\Service\WebhookList;
use PHPUnit\Framework\TestCase;

/**
 * The list of webhooks an admin saves: which addresses are stored, which are named as refused, and how the form's rows become hooks.
 */
final class WebhookListTest extends TestCase
{
    /**
     * Only a web address can be a hook: the site posts to what is stored, so `javascript:`, `ftp:`, a scheme-less `//host` and text that is no address
     * are refused (and named, so the page can say which). Catches: a hook the site can never post to, or an address that is not a web address, being stored.
     */
    public function testOnlyWebAddressesAreStoredAndTheRestAreNamed(): void
    {
        $form = WebhookList::fromForm(['https://hooks.example/a', 'javascript:alert(1)', 'ftp://hooks.example/b', '//hooks.example/c', 'not an address', "https://hooks.example/d e"], []);

        $this->assertSame([['url' => 'https://hooks.example/a', 'title' => 'hooks.example']], $form['hooks']);
        $this->assertSame(['javascript:alert(1)', 'ftp://hooks.example/b', '//hooks.example/c', 'not an address', 'https://hooks.example/d e'], $form['refused']);
    }

    /**
     * A blank row is nothing to say, a title is kept as typed and a row with no title is named for its host. Catches: a blank row being reported as a
     * mistake, and a hook with an empty name in the list of syndication targets.
     */
    public function testBlankRowsAreSkippedAndATitleDefaultsToTheHost(): void
    {
        $form = WebhookList::fromForm(['  ', 'https://hooks.example/a', ' https://other.example/b ', ['https://x.example/']], ['ignored', 'Team chat', '', 'x']);

        $this->assertSame([['url' => 'https://hooks.example/a', 'title' => 'Team chat'], ['url' => 'https://other.example/b', 'title' => 'other.example']], $form['hooks']);
        $this->assertSame([], $form['refused']);
    }

    /**
     * A form field that is not a list, or titles that are not a list, never raise an error. Catches: a hand-made request turning the save into an
     * exception mailed to the administrator.
     */
    public function testAFieldThatIsNotAListIsNoHooks(): void
    {
        $this->assertSame(['hooks' => [], 'refused' => []], WebhookList::fromForm('https://hooks.example/a', null));
        $this->assertSame(['hooks' => [['url' => 'https://hooks.example/a', 'title' => 'hooks.example']], 'refused' => []], WebhookList::fromForm(['https://hooks.example/a'], 'title'));
    }

    /**
     * What the site posts to is judged when it posts, not only when the form is saved: a hook stored before only web addresses were kept (`ftp:`,
     * `javascript:`, `//host`, a non-text value) is skipped. Catches: an old stored hook being posted to until the administrator happens to save again.
     */
    public function testOnlyAWebAddressIsPostedTo(): void
    {
        $this->assertTrue(WebhookList::isPostable('https://hooks.example/a'));
        $this->assertTrue(WebhookList::isPostable('http://hooks.example/a'));
        foreach (['ftp://hooks.example/a', 'javascript:alert(1)', '//hooks.example/a', 'hooks.example', '', null, ['https://hooks.example/a']] as $address) {
            $this->assertFalse(WebhookList::isPostable($address), is_string($address) ? $address : gettype($address));
        }
    }
}
