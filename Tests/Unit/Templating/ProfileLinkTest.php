<?php

declare(strict_types=1);

namespace Tests\Unit\Templating;

use Idno\Templating\ProfileLink;
use PHPUnit\Framework\TestCase;

/**
 * How a member's profile link is worked out from what was typed: handles become account addresses, and each kind of address gets its icon,
 * class, text to show and site.
 */
final class ProfileLinkTest extends TestCase
{
    public function testAHandleIsTheAddressOfItsAccountAndNothingElseIsChanged(): void
    {
        $this->assertSame('https://twitter.com/ada_l', ProfileLink::expandHandle('@ada_l'));
        $this->assertSame('https://example.org/@ada', ProfileLink::expandHandle('https://example.org/@ada'));
        $this->assertSame('', ProfileLink::expandHandle(''));
        $this->assertSame('@', ProfileLink::expandHandle('@'), 'an @ with no name is not a handle');
    }

    /**
     * Kinds of address a member can type as a link.
     *
     * @return array<string, array{string, string, string, string, string}> Each case: the address typed, the address fixed, the icon, the class and the text shown.
     */
    public static function addresses(): array
    {
        return [
            'a website' => ['https://example.org/ada/', 'https://example.org/ada/', 'fa fa-link', 'u-url', 'example.org/ada'],
            'a host with an icon' => ['https://www.github.com/ada/', 'https://www.github.com/ada/', 'fa fa-github-square', 'u-url', 'ada'],
            'the last matching host wins' => ['https://play.google.com/x', 'https://play.google.com/x', 'fa fa-android', 'u-url', 'play.google.com/x'],
            'a handle, as the account (as typed, it has no path to show)' => ['@ada_l', 'https://twitter.com/ada_l', 'fa fa-twitter', 'u-url', ''],
            'mail' => ['mailto:ada@example.com', 'mailto:ada@example.com', 'fa fa-envelope', 'u-email', 'ada@example.com'],
            'a phone' => ['tel:+15555550100', 'tel:+15555550100', 'fa fa-phone', 'p-tel', '+15555550100'],
            'a sip address' => ['sip:ada@example.com', 'sip:ada@example.com', 'fa fa-phone', 'p-tel', 'ada@example.com'],
            'a text message' => ['sms:+1555', 'sms:+1555', 'fa fa-mobile', 'p-tel', '+1555'],
            'a bitcoin address' => ['bitcoin:abc', 'bitcoin:abc', 'fa fa-bitcoin', 'p-bitcoin', 'abc'],
            'a nano address' => [
                'nano:nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3',
                'nano:nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3',
                'fa fa-money', 'p-nano', 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3',
            ],
            'facetime' => ['facetime:ada@example.com', 'facetime:ada@example.com', 'fa fa-video', 'p-facetime', 'ada@example.com'],
            'a bare host gets a scheme' => ['example.org/bare', 'http://example.org/bare', 'fa fa-link', 'u-url', 'example.org/bare'],
            'a script is a bare word' => ['javascript:alert(1)', 'http://javascript:alert(1)', 'fa fa-link', 'u-url', 'javascript:alert(1)'],
            'tags in the text are removed' => ['https://example.org/<i>x</i>', 'https://example.org/<i>x</i>', 'fa fa-link', 'u-url', 'example.org/x'],
        ];
    }

    /**
     * A typed address is described with the address, icon, class and text to show.
     *
     * @dataProvider addresses
     */
    public function testHowAnAddressIsDrawn(string $typed, string $fixed, string $icon, string $class, string $display): void
    {
        $link = ProfileLink::describe($typed, $fixed);

        unset($link['site']);
        $this->assertSame(['url' => $fixed, 'icon' => $icon, 'class' => $class, 'display' => $display], $link);
    }

    /**
     * The site a web address's icon is asked for by: a member's links show their websites' own icons, and nothing but a plain host can reach the address
     * of the icon (where a crafted address would make the profile ask the site for something else).
     */
    public function testTheSiteOfAWebAddressIsItsPlainHost(): void
    {
        $this->assertSame('werd.io', ProfileLink::describe('https://werd.io/', 'https://werd.io/')['site']);
        $this->assertSame('example.org:8080', ProfileLink::site('http://Example.org:8080/a?b'));
        $this->assertSame('', ProfileLink::site('mailto:ada@example.com'), 'only web addresses have a site');
        $this->assertSame('', ProfileLink::site('https://user:pass@example.org/'), 'nor one with credentials in it');
        $this->assertSame('', ProfileLink::site('https://exa_mple.org/'), 'nor a host that is not plain letters, digits, dots and hyphens');
        $this->assertSame('', ProfileLink::site('ftp://example.org/'));
    }

    public function testAHostOfTheListShowsOnlyTheNameOfTheProfile(): void
    {
        $this->assertSame('ada', ProfileLink::describe('https://twitter.com/ada/', 'https://twitter.com/ada/')['display']);
        $this->assertSame('', ProfileLink::describe('https://twitter.com', 'https://twitter.com')['display'], 'no slash, no name');
        $this->assertSame('notmedium.com/x', ProfileLink::describe('https://notmedium.com/x', 'https://notmedium.com/x')['display'], 'the host must be the host, not part of it');
    }
}
