<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * The site's own form and delete serve a content type's addresses only where its plugin asked for them (`PageHandler::addContentEditRoute()` and `addContentDeleteRoute()`), and a plugin's
 * own page keeps its addresses: on a site with `IDNO_TEST_CLAIM_ROUTES=content-pages` (`Tests\Fixtures\TestEventHooks`), a third-party content type with an
 * edit page of its own (`/thirdparty/edit/`), one that opts in (`/optedin/edit/`, `/optedin/delete/<id>`) and a plugin that registers the status form's own
 * pattern for its page after the Status plugin did. A plugin's own page is an `Idno\Common\Page`, served while the Legacy pages plugin is on, as here.
 */
final class ContentPagesRoutingTest extends PrivateSiteTestCase
{
    /** Adds the setting that makes the test plugin register the content-pages routes to the site's environment. */
    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_TEST_CLAIM_ROUTES' => 'content-pages'];
    }

    /** Turns the Legacy pages plugin on, which serves the plugins' own pages. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue((bool) $this->runInSite('return \Idno\Core\Idno::site()->plugins()->enable("LegacyPages");'));
    }

    /** The session's form token, as the token endpoint gives it to a script. */
    private function tokenOf(string $cookie): string
    {
        $answer = $this->site()->request('GET', '/service/security/csrftoken/', ['Cookie' => $cookie, 'X-Requested-With' => 'XMLHttpRequest']);
        $decoded = json_decode(trim($answer->body), true);

        return is_array($decoded) ? (string) ($decoded['token'] ?? reset($decoded)) : trim($answer->body);
    }

    // Catches: the site's form taking the address of a third-party content type whose plugin serves an edit page of its own
    public function testAThirdPartyContentTypesOwnEditPageServesItsAddress(): void
    {
        $cookie = $this->registerUser('ada');

        $answer = $this->site()->request('GET', '/thirdparty/edit/', ['Cookie' => $cookie]);

        $this->assertSame(200, $answer->status);
        $this->assertSame('third-party-edit-page', trim($answer->body));
    }

    // Catches: a content type that asks for the site's form and delete getting none, or getting them for another type's posts
    public function testAContentTypeThatOptsInGetsTheSitesForm(): void
    {
        $cookie = $this->registerUser('ada');

        $form = $this->site()->request('GET', '/optedin/edit/', ['Cookie' => $cookie]);
        $this->assertSame(200, $form->status, substr($form->body, 0, 500));
        $this->assertStringContainsString('New Opted-in note', $form->body, 'the form of a new post, titled for the content type');
        $this->assertStringContainsString('name="body"', $form->body);

        $saved = $this->site()->request('POST', '/optedin/edit/', ['Cookie' => $cookie], ['__bTk' => $this->tokenOf($cookie), 'body' => 'A note through an opted-in form.', 'access' => 'PUBLIC']);
        $this->assertSame(302, $saved->status, substr($saved->body, 0, 500));
        $id = $this->runInSite('$posts = \IdnoPlugins\Status\Status::getFromX(\'IdnoPlugins\Status\Status\', [], [], 1); return $posts ? $posts[0]->getID() : null;');
        $this->assertIsString($id, 'the post is saved');

        $deleted = $this->site()->request('POST', '/optedin/delete/' . $id, ['Cookie' => $cookie], ['__bTk' => $this->tokenOf($cookie)]);
        $this->assertSame(302, $deleted->status);
        $this->assertNull($this->runInSite('return \Idno\Common\Entity::getByID(' . $this->literal($id) . ') ? "there" : null;'), 'the post is deleted');
    }

    // Catches: the site's form keeping an address a plugin registered its own page for after the content type's plugin did
    public function testAPluginThatRegistersTheSameAddressLaterServesIt(): void
    {
        $cookie = $this->registerUser('ada');

        $answer = $this->site()->request('GET', '/status/edit/', ['Cookie' => $cookie]);

        $this->assertSame(200, $answer->status);
        $this->assertSame('third-party-edit-page', trim($answer->body));
        $this->assertStringContainsString('third-party-edit-page-post', $this->site()->request('POST', '/status/edit/', ['Cookie' => $cookie], ['__bTk' => $this->tokenOf($cookie)])->body);
    }
}
