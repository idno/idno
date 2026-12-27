<?php

declare(strict_types=1);

namespace Tests\Pages\User;

use Idno\Core\Webservice;
use Tests\IdnoTestCase;

/**
 * The icons of the websites a member's profile links to, as the profile draws them and as the site serves them.
 */
final class LinkIconTest extends IdnoTestCase
{
    /** @var mixed the member's profile before the test */
    private mixed $profile = null;

    /**
     * Puts the member's profile back as it was before the test.
     */
    protected function tearDown(): void
    {
        $member = $this->user();
        $member->profile = $this->profile;
        $member->save(true);
        parent::tearDown();
    }

    /**
     * A profile's web address shows that website's icon, served by the site itself as a picture that cannot run (nosniff, a sandbox), and kept only by the
     * visitor's browser.
     */
    public function testAProfileLinkShowsItsWebsitesIconServedByTheSite(): void
    {
        $member = $this->user();
        $this->profile = $member->profile;
        $base = \Idno\Core\Idno::site()->config()->getDisplayURL();
        $site = (string) parse_url($base, PHP_URL_HOST) . (parse_url($base, PHP_URL_PORT) !== null ? ':' . parse_url($base, PHP_URL_PORT) : '');
        $member->profile = ['url' => [$base, 'mailto:member@example.com']];
        $member->save(true);

        $page = Webservice::get($member->getURL());
        $this->assertSame(200, $page['response']);
        $icon = $member->getURL() . '/link-icon/' . $site;
        $this->assertStringContainsString('src="' . $icon . '"', (string) $page['content'], 'the web address shows its website\'s icon');

        $answer = Webservice::get($icon);
        $this->assertSame(200, $answer['response']);
        // (the site's own address is the one the rig's remote client may reach: its icon is the site's own picture, not the globe)
        $headers = strtolower((string) $answer['header']);
        $this->assertMatchesRegularExpression('~content-type: image/(png|gif|jpeg|webp|vnd\.microsoft\.icon)~', $headers);
        $this->assertStringContainsString('x-content-type-options: nosniff', $headers);
        $this->assertStringContainsString('sandbox', $headers);
        $this->assertMatchesRegularExpression('~cache-control: private, max-age=\d+~', $headers);
    }

    /**
     * The site fetches the icon only of a website the member's profile links to: any other address is the missing page, so the address cannot make the
     * site fetch from a server of a visitor's choosing.
     */
    public function testASiteTheProfileDoesNotLinkToIsNotFetched(): void
    {
        $member = $this->user();
        $this->profile = $member->profile;
        $member->profile = ['url' => ['https://example.org/']];
        $member->save(true);

        $this->assertSame(404, Webservice::get($member->getURL() . '/link-icon/example.net')['response']);
        $this->assertSame(404, Webservice::get(\Idno\Core\Idno::site()->config()->getDisplayURL() . 'profile/nobody-has-this-handle/link-icon/example.org')['response']);
    }
}
