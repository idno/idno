<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * What the bundled plugins' pages that save something store, and where they send the administrator or member, over HTTP: the Styles page (typed and
 * uploaded) and the stylesheet it serves, the Webhooks page, the static pages' home page, categories, order and pages (from the form and from a page's
 * own address), Like's title lookup, and the IndiePub account's add and revoke addresses. A member who is not an administrator, and a signed request,
 * change none of the site's settings or pages.
 *
 * Held elsewhere: who is let into each page, and a POST with no form token, PluginPagesMatrixTest; the Home page content page HomepageTypesPluginTest; a
 * webhook that is not a web address WebhooksSettingsTest; the static pages' category pages refused to a member, and their order needing the form token,
 * PermalinkWriteAccessTest; deleting a static page PostDeletePagesAccessTest; a static page with a forward address, and a refused save drawn again,
 * StaticPageViewTest; what a static home page serves StaticPagesHomepageTest. Each test starts a site of its own, because the requests change it.
 */
final class PluginWritesTest extends PrivateSiteTestCase
{
    private const PASSWORD = 'plugin-writes-passphrase-7';

    private const FIRST_PAGE = '00000000000040008000000000000051';

    private const SECOND_PAGE = '00000000000040008000000000000052';

    private const ADA_KEY = 'ada-api-key-for-the-plugin-writes';

    private const SEEDED_TOKEN = 'seeded-access-token-for-the-plugin-writes';

    private const BOUNDARY = 'pluginwritesboundary';

    /** @var array<string, string> the session cookie of each member, by handle */
    private array $cookies = [];

    /** @var array<string, string> the form token of each member's session, by handle */
    private array $tokens = [];

    /**
     * Adds to the site's environment the address that stands in for the other site whose pages the tests fetch.
     */
    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_TEST_REMOTE_STAND_IN' => '93.184.216.34:80'];
    }

    /**
     * Seeds the site with an administrator, a member, two static pages and a stored token, and logs both members in.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    /**
     * Catches: CSS stored with the markup typed around it, an upload that does not replace what was typed, a member restyling the site, or the stylesheet
     * not serving what was saved; a webhook kept with a blank address, stored without a title, or set by a member.
     */
    public function testTheStylesAndWebhooksPagesStoreWhatTheAdministratorGives(): void
    {
        $answer = $this->post('ada', '/admin/styles/', ['css' => "  body { color: #445566; }\n<script>alert(1)</script>  "]);
        $this->assertSame([302, $this->baseUrl() . 'admin/styles/'], [$answer->status, $answer->header('Location')]);
        $this->assertSame(['css' => "body { color: #445566; }\nalert(1)"], $this->setting('styles'), 'the CSS is stored without markup or the spaces around it');
        $sheet = $this->site()->request('GET', '/styles/site/');
        $this->assertSame(200, $sheet->status);
        $this->assertStringStartsWith('text/css', (string) $sheet->header('Content-Type'));
        $this->assertSame("body { color: #445566; }\nalert(1)", trim($sheet->body), 'the stylesheet serves what was saved');

        [$headers, $body] = self::multipart($this->tokenFields('ada', '/admin/styles/') + ['css' => 'typed text the upload replaces'], 'import', 'site.css', ".uploaded { margin: 0; }\n");
        $answer = $this->site()->request('POST', '/admin/styles/', ['Cookie' => $this->cookies['ada']] + $headers, $body);
        $this->assertSame(302, $answer->status);
        $this->assertSame(['css' => '.uploaded { margin: 0; }'], $this->setting('styles'), 'an uploaded stylesheet replaces what was typed');
        $this->assertSame('.uploaded { margin: 0; }', trim($this->site()->request('GET', '/styles/site/')->body));

        $this->assertSame(403, $this->post('bob', '/admin/styles/', ['css' => 'body { display: none; }'])->status, 'a member');
        $this->assertSame(['css' => '.uploaded { margin: 0; }'], $this->setting('styles'), 'a member changes no style');

        $this->assertSame(302, $this->post('ada', '/admin/styles/', ['css' => ''])->status);
        $this->assertSame(['css' => ''], $this->setting('styles'), 'the styles are cleared');
        $this->assertSame('', trim($this->site()->request('GET', '/styles/site/')->body));

        $answer = $this->post('ada', '/admin/webhooks/', [
            'webhooks' => ['https://hooks.example/first', 'not a web address', '   ', 'https://hooks.example/second'],
            'titles' => ['First hook', '', '', ''],
        ]);
        $this->assertSame([302, $this->baseUrl() . 'admin/webhooks/'], [$answer->status, $answer->header('Location')]);
        $hooks = [['url' => 'https://hooks.example/first', 'title' => 'First hook'], ['url' => 'https://hooks.example/second', 'title' => 'hooks.example']];
        $this->assertSame($hooks, $this->setting('webhook_syndication'), 'the web addresses are kept, and one with no title is titled by its host');
        $this->assertSame(403, $this->post('bob', '/admin/webhooks/', ['webhooks' => ['https://hooks.example/member'], 'titles' => ['']])->status, 'a member');
        $this->assertSame($hooks, $this->setting('webhook_syndication'), 'a member adds no webhook');
        $this->assertSame(302, $this->post('ada', '/admin/webhooks/')->status);
        $this->assertEmpty($this->setting('webhook_syndication'), 'a form with no webhook clears them');
    }

    /**
     * Catches: a static home page set or cleared by a member, set to a page that is not there, or cleared by naming another page; a category stored with
     * spaces around it, renamed or deleted wrongly; a reorder to a position or of a category or page that is not there changing the order, or a member's
     * reorder changing it.
     */
    public function testTheStaticPagesHomePageCategoriesAndOrderAreTheAdministratorsToSet(): void
    {
        $answer = $this->post('ada', '/staticpage/homepage/set/' . self::FIRST_PAGE . '/');
        $this->assertSame(302, $answer->status);
        $this->assertStringStartsWith($this->baseUrl() . 'admin/staticpages/', (string) $answer->header('Location'));
        $this->assertSame(self::FIRST_PAGE, $this->staticPages()['homepage'] ?? null, 'the page is the home page');
        $this->assertSame(302, $this->post('ada', '/staticpages/homepage/set/no-such-page/')->status);
        $this->assertSame(302, $this->post('ada', '/staticpages/homepage/clear/' . self::SECOND_PAGE . '/')->status);
        $this->assertSame(403, $this->post('bob', '/staticpage/homepage/set/' . self::SECOND_PAGE . '/')->status, 'a member');
        $this->assertSame(self::FIRST_PAGE, $this->staticPages()['homepage'] ?? null, 'a page that is not there, a clear naming another page and a member change no home page');
        $answer = $this->post('ada', '/staticpages/homepage/clear/' . self::FIRST_PAGE . '/');
        $this->assertSame(302, $answer->status);
        $this->assertArrayNotHasKey('homepage', $this->staticPages(), 'the home page is cleared');

        $answer = $this->post('ada', '/admin/staticpages/add/', ['category' => '  Notes  ']);
        $this->assertSame([302, $this->baseUrl() . 'admin/staticpages/'], [$answer->status, $answer->header('Location')]);
        $this->assertSame("Docs\nAbout\nNotes", $this->staticPages()['categories'], 'a category is added without the spaces around it');
        $this->assertSame(302, $this->post('ada', '/admin/staticpages/edit/', ['category' => 'Notes', 'new_category' => 'Notes and links'])->status);
        $this->assertSame("Docs\nAbout\nNotes and links", $this->staticPages()['categories'], 'a category is renamed in its place');

        $script = ['X-Requested-With' => 'XMLHttpRequest'];
        $answer = $this->post('ada', '/admin/staticpages/reorder/', ['category' => 'About', 'position' => '0'], $script);
        $this->assertSame(202, $answer->status);
        $this->assertSame("About\nDocs\nNotes and links", $this->staticPages()['categories'], 'a category is moved');
        $this->assertSame(400, $this->post('ada', '/admin/staticpages/reorder/', ['category' => 'About', 'position' => '9'], $script)->status, 'a position past the end');
        $this->assertSame(400, $this->post('ada', '/admin/staticpages/reorder/', ['category' => 'No such category', 'position' => '0'], $script)->status, 'a category that is not there');
        $this->assertSame("About\nDocs\nNotes and links", $this->staticPages()['categories'], 'a refused reorder changes nothing');
        $this->assertSame(202, $this->post('ada', '/admin/staticpages/reorder/', ['category' => 'Docs', 'position' => '0'])->status, 'a reorder not sent by a script');
        $this->assertSame("Docs\nAbout\nNotes and links", $this->staticPages()['categories']);

        $order = fn (): array => [$this->staticPages()['first'], $this->staticPages()['second']];
        $this->assertSame(202, $this->post('ada', '/admin/staticpages/reorder/page/', ['page' => self::SECOND_PAGE, 'position' => '0'], $script)->status);
        $this->assertGreaterThan($order()[0], $order()[1], 'the second page is moved before the first');
        $moved = $order();
        $this->assertSame(400, $this->post('ada', '/admin/staticpages/reorder/page/', ['page' => self::SECOND_PAGE, 'position' => '9'], $script)->status, 'a position past the end');
        $this->assertSame(404, $this->post('ada', '/admin/staticpages/reorder/page/', ['page' => 'no-such-page', 'position' => '0'], $script)->status, 'a page that is not there');
        $this->assertSame(403, $this->post('bob', '/admin/staticpages/reorder/', ['category' => 'Notes and links', 'position' => '0'])->status, 'a member');
        $this->assertSame(403, $this->post('bob', '/admin/staticpages/reorder/page/', ['page' => self::FIRST_PAGE, 'position' => '0'])->status, 'a member');
        $this->assertSame($moved, $order(), 'a refused reorder of a page changes nothing');
        $this->assertSame("Docs\nAbout\nNotes and links", $this->staticPages()['categories'], 'a member reorders no category');

        $this->assertSame(302, $this->post('ada', '/admin/staticpages/delete/', ['category' => 'Notes and links'])->status);
        $this->assertSame("Docs\nAbout", $this->staticPages()['categories'], 'the category is deleted');
        $this->assertSame($moved, $order(), 'the pages of the other categories stay where they were');
    }

    /**
     * Catches: a static page not saved from its form or its own address, its address changed by a new title, saved in a category the site does not have,
     * or saved by a member; a DELETE to a page's address deleting it; a signed request (an API key) setting the home page, deleting or saving a page.
     */
    public function testAStaticPageIsSavedByAnAdministratorsFormAndNothingElse(): void
    {
        $fields = ['title' => 'A page saved by a form', 'body' => '<p>Saved.</p>', 'category' => 'Docs', 'access' => 'PUBLIC', 'hide_title' => '', 'forward_url' => ''];
        $answer = $this->post('ada', '/staticpage/edit/', $fields);
        $this->assertSame([302, $this->baseUrl() . 'pages/a-page-saved-by-a-form'], [$answer->status, $answer->header('Location')]);
        $this->assertSame(['body' => '<p>Saved.</p>', 'category' => 'Docs', 'access' => 'PUBLIC', 'slug' => 'a-page-saved-by-a-form', 'status' => 'published'], $this->pages()['A page saved by a form'] ?? null, 'a new page is stored as it was typed');

        $before = $this->pages();
        $this->assertSame(400, $this->post('ada', '/staticpages/edit/', ['title' => 'Never saved', 'category' => 'No such category'] + $fields)->status);
        $this->assertSame($before, $this->pages(), 'a page in a category the site does not have is not saved');

        $answer = $this->post('ada', '/staticpages/edit/' . self::SECOND_PAGE . '/', ['title' => 'Another page, edited', 'body' => '<p>Edited.</p>'] + $fields);
        $this->assertSame([302, $this->baseUrl() . 'pages/another-page'], [$answer->status, $answer->header('Location')], 'an edited page keeps its address');
        $this->assertSame(['<p>Edited.</p>', 'another-page'], [$this->pages()['Another page, edited']['body'] ?? null, $this->pages()['Another page, edited']['slug'] ?? null]);

        $answer = $this->post('ada', '/pages/about-this-site/', ['title' => 'About this site, saved from its own address', 'body' => '<p>Saved there.</p>'] + $fields);
        $this->assertSame([302, $this->baseUrl() . 'pages/about-this-site'], [$answer->status, $answer->header('Location')], 'a page saved from its own address');
        $this->assertSame(['<p>Saved there.</p>', 'about-this-site'], [$this->pages()['About this site, saved from its own address']['body'] ?? null, $this->pages()['About this site, saved from its own address']['slug'] ?? null]);
        $answer = $this->post('ada', '/pages/no-such-page/', $fields);
        $this->assertSame([302, $this->baseUrl()], [$answer->status, $answer->header('Location')], 'a page that is not there');

        $before = $this->siteFingerprint();
        $this->assertSame(403, $this->post('bob', '/staticpage/edit/' . self::SECOND_PAGE . '/', ['title' => 'Taken over'] + $fields)->status, 'a member at the form');
        $this->assertSame(403, $this->post('bob', '/pages/about-this-site/', ['title' => 'Taken over'] + $fields)->status, 'a member at the page');
        foreach (['bob', 'ada'] as $handle) {
            $answer = $this->site()->request('DELETE', '/pages/about-this-site/?__bTk=' . $this->tokens[$handle], ['Cookie' => $this->cookies[$handle], 'Referer' => $this->baseUrl()]);
            $this->assertSame(404, $answer->status, $handle . '\'s DELETE to a page\'s address');
        }
        foreach ([['POST', '/staticpage/homepage/set/' . self::FIRST_PAGE . '/', 403], ['POST', '/staticpage/delete/' . self::FIRST_PAGE . '/', 403], ['POST', '/staticpage/edit/', 403], ['DELETE', '/pages/about-this-site/', 404]] as [$method, $path, $status]) {
            $answer = $this->site()->request($method, $path, self::signedHeadersFor('ada', self::ADA_KEY, $path), '');
            $this->assertSame($status, $answer->status, 'a signed ' . $method . ' to ' . $path);
            $this->assertStringStartsWith('application/json', (string) $answer->header('Content-Type'), 'a signed request is refused as data');
        }
        $this->assertSame($before, $this->siteFingerprint(), 'a member, a DELETE and a signed request change nothing');
    }

    /** Catches: the bookmark form's lookup offering an overlong title, fetching the site's own pages, answering a visitor, or erring with no address. */
    public function testTheTitleLookupAnswersAMemberWithThePagesTitle(): void
    {
        $lookup = fn (string $url, ?string $handle = 'bob'): SiteResponse => $this->site()->request('GET', '/like/callback/' . ($url === '' ? '' : '?url=' . rawurlencode($url)), $handle === null ? [] : ['Cookie' => $this->cookies[$handle]]);
        $short = $lookup('http://93.184.216.34/plugin-writes-short-title');
        $this->assertSame(200, $short->status);
        $this->assertStringStartsWith('application/json', (string) $short->header('Content-Type'));
        $this->assertSame('A short title', $short->json()['value'] ?? null);
        $this->assertSame('', $lookup('http://93.184.216.34/plugin-writes-long-title')->json()['value'] ?? null, 'a title over 128 bytes is not offered');
        $this->assertSame('', $lookup($this->baseUrl(), 'ada')->json()['value'] ?? null, 'the site\'s own address is not fetched');
        $none = $lookup('');
        $this->assertSame([200, ''], [$none->status, $none->body], 'no address, no answer');
        $visitor = $lookup('http://93.184.216.34/plugin-writes-short-title', null);
        $this->assertSame(403, $visitor->status, 'a visitor');
        $this->assertStringNotContainsString('A short title', $visitor->body, 'a visitor is not told the title');
    }

    /**
     * Catches: an app added by hand not given a token, given one with blank fields or for a return address the client does not own; a revoke that
     * removes another token than the one named, or another member's.
     */
    public function testAMemberAddsAndRevokesTheirOwnAppTokens(): void
    {
        $before = array_keys($this->tokensOf('bob'));
        $answer = $this->post('bob', '/account/indiepub/add/', ['client_id' => 'https://client.example/app', 'redirect_uri' => 'https://client.example/app/callback']);
        $this->assertSame([302, $this->baseUrl() . 'account/indiepub/'], [$answer->status, $answer->header('Location')]);
        $tokens = $this->tokensOf('bob');
        $new = array_values(array_diff(array_keys($tokens), $before));
        $this->assertCount(1, $new, 'one access token is issued');
        $this->assertSame(['https://client.example/app', 'https://client.example/app/callback', 'create media'], [$tokens[$new[0]]['client_id'] ?? null, $tokens[$new[0]]['redirect_uri'] ?? null, $tokens[$new[0]]['scope'] ?? null]);

        $issued = $this->tokensOf('bob');
        $answer = $this->post('bob', '/account/indiepub/add/', ['client_id' => '', 'redirect_uri' => '']);
        $this->assertSame([302, $this->baseUrl() . 'account/indiepub/'], [$answer->status, $answer->header('Location')], 'a blank form');
        // a return address that is not the client's own issues nothing
        foreach (['https://evil.example/callback', 'https://client.example@evil.example/callback', 'javascript:alert(1)'] as $redirect) {
            $answer = $this->post('bob', '/account/indiepub/add/', ['client_id' => 'https://client.example/app', 'redirect_uri' => $redirect]);
            $this->assertSame(302, $answer->status, $redirect);
            $this->assertStringEndsWith('/account/indiepub/', (string) $answer->header('Location'), $redirect);
        }
        $this->assertSame($issued, $this->tokensOf('bob'), 'no access token is issued for a blank form or a return address the client does not own');

        $this->assertSame(302, $this->post('bob', '/account/indiepub/revoke/', ['token' => 'a-token-nobody-holds'])->status);
        $this->assertSame(302, $this->post('bob', '/account/indiepub/revoke/')->status);
        $this->assertSame(302, $this->post('ada', '/account/indiepub/revoke/', ['token' => self::SEEDED_TOKEN])->status);
        $this->assertSame($issued, $this->tokensOf('bob'), 'a token nobody holds, no token and another member\'s token revoke nothing');
        $answer = $this->post('bob', '/account/indiepub/revoke/', ['token' => $new[0]]);
        $this->assertSame([302, $this->baseUrl() . 'account/indiepub/'], [$answer->status, $answer->header('Location')]);
        $this->assertSame([self::SEEDED_TOKEN], array_keys($this->tokensOf('bob')), 'the token revoked is gone, and only it');
    }

    /**
     * Fills the site with an administrator (Ada), a member (Bob) holding an older-style token, and two static pages; logs both in and keeps their cookies and form tokens. Stores two stand-in pages for the title tests.
     */
    private function seed(): void
    {
        $this->runInSite(str_replace(
            ['%PASSWORD%', '%FIRST%', '%SECOND%', '%TOKEN%', '%ADA_KEY%'],
            [$this->literal(self::PASSWORD), $this->literal(self::FIRST_PAGE), $this->literal(self::SECOND_PAGE), $this->literal(self::SEEDED_TOKEN), $this->literal(self::ADA_KEY)],
            <<<'PHP'
        $site = \Idno\Core\Idno::site();
        $config = $site->config();
        $config->title = 'The Plugin Writes Site';
        $config->staticPages = ['categories' => "Docs\nAbout"];
        $config->save();
        $make = static function (string $id, string $handle, string $name, bool $admin): \Idno\Entities\User {
            $user = new \Idno\Entities\User();
            $user->_id = $id;
            $user->handle = $handle;
            $user->email = $handle . '@example.com';
            $user->setTitle($name);
            $user->setPassword(%PASSWORD%);
            if ($admin) {
                $user->setAdmin(true);
            }
            $user->profile = ['description' => ''];
            if (!$user->save(true)) {
                throw new \RuntimeException($handle . ' not saved');
            }

            return $user;
        };
        $ada = $make('00000000000040008000000000000001', 'ada', 'Ada Administrator', true);
        $ada->apikey = %ADA_KEY%;
        $ada->save(true);
        $bob = $make('00000000000040008000000000000002', 'bob', 'Bob Member', false);
        $bob->indieauth_tokens = [%TOKEN% => ['me' => '', 'redirect_uri' => 'https://client.example/callback', 'scope' => 'create media', 'client_id' => 'https://client.example/', 'issued_at' => time()]];
        $bob->save(true);
        // Bob's token is stored as an earlier version stored it; looking it up once indexes it
        \Idno\Core\Idno::container()->get(\IdnoPlugins\IndiePub\Service\Tokens::class)->ownerOf(%TOKEN%);
        foreach ([[%FIRST%, 'About this site', 5], [%SECOND%, 'Another page', 3]] as [$id, $title, $priority]) {
            $page = new \IdnoPlugins\StaticPages\StaticPage();
            $page->_id = $id;
            $page->title = $title;
            $page->body = '<p>' . $title . '.</p>';
            $page->category = 'Docs';
            $page->priority = $priority;
            $page->setOwner($ada);
            $page->setAccess('PUBLIC');
            $page->setPublishStatus('published');
            $page->setSlugResilient($title);
            if (!$page->save(true)) {
                throw new \RuntimeException('static page not saved');
            }
        }

        return true;
        PHP
        ));
        $this->cookies = ['ada' => $this->loginCookie('ada', self::PASSWORD), 'bob' => $this->loginCookie('bob', self::PASSWORD)];
        foreach ($this->cookies as $handle => $cookie) {
            $page = $this->site()->request('GET', 'account/settings/', ['Cookie' => $cookie]);
            $this->assertSame(1, preg_match('/name="__bTk" value="([0-9a-f]{64})"/', $page->body, $found), $handle . '\'s form carries a token');
            $this->tokens[$handle] = $found[1];
        }
        $this->site()->request('PUT', '/_test/remote/plugin-writes-short-title', [], '<!doctype html><html><head><title>A short title</title></head><body><p>Short.</p></body></html>');
        $this->site()->request('PUT', '/_test/remote/plugin-writes-long-title', [], '<!doctype html><html><head><title>' . str_repeat('A title that goes on and on. ', 6) . '</title></head><body><p>Long.</p></body></html>');
    }

    /**
     * A POST of a member's session with the form token.
     *
     * @param array<string, mixed>  $fields Form fields to send; the token fields are added.
     * @param array<string, string> $headers Request headers to send besides the member's cookie.
     */
    private function post(string $handle, string $path, array $fields = [], array $headers = []): SiteResponse
    {
        return $this->site()->request('POST', $path, ['Cookie' => $this->cookies[$handle]] + $headers, $fields + $this->tokenFields($handle, $path));
    }

    /** @return array<string, string> */
    /**
     * The form token fields of a member's session, for a page address.
     *
     * @return array<string, string> The token, its time and the address it was made for, as the form carries them.
     */
    private function tokenFields(string $handle, string $path): array
    {
        return ['__bTk' => $this->tokens[$handle], '__bTs' => (string) time(), '__bTa' => $this->baseUrl() . ltrim($path, '/')];
    }

    /** A setting as the site stored it. */
    private function setting(string $name): mixed
    {
        return $this->runInSite('return \Idno\Core\Idno::site()->config()->' . $name . ' ?? null;');
    }

    /**
     * The static pages' settings, with the priority of the two seeded pages under `first` and `second`.
     *
     * @return array<string, mixed> The settings, with the two priorities (null for a page that is gone).
     */
    private function staticPages(): array
    {
        $values = $this->runInSite(str_replace(['%FIRST%', '%SECOND%'], [$this->literal(self::FIRST_PAGE), $this->literal(self::SECOND_PAGE)], <<<'PHP'
        $out = (array) (\Idno\Core\Idno::site()->config()->staticPages ?? []);
        foreach (['first' => %FIRST%, 'second' => %SECOND%] as $name => $id) {
            $page = \IdnoPlugins\StaticPages\StaticPage::getByID($id);
            $out[$name] = $page ? (int) $page->priority : null;
        }

        return $out;
        PHP
        ));
        $this->assertIsArray($values);

        return $values;
    }

    /**
     * What every static page holds that a form sets, by title.
     *
     * @return array<string, array<string, mixed>> Each page's body, category, access, slug and publish status, sorted by title.
     */
    private function pages(): array
    {
        $values = $this->runInSite(<<<'PHP'
        $out = [];
        foreach (\IdnoPlugins\StaticPages\StaticPage::get([], [], 100) ?: [] as $page) {
            $out[$page->title] = ['body' => $page->body, 'category' => $page->category, 'access' => $page->access, 'slug' => $page->getSlug(), 'status' => $page->getPublishStatus()];
        }
        ksort($out);

        return $out;
        PHP);
        $this->assertIsArray($values);

        return $values;
    }

    /** @return array<string, array<string, mixed>> */
    /**
     * The IndieAuth tokens stored for a member.
     *
     * @return array<string, array<string, mixed>> Each token's stored details, by token; empty when there are none.
     */
    private function tokensOf(string $handle): array
    {
        $tokens = $this->runInSite('return \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ')->indieauth_tokens ?: [];');

        return is_array($tokens) ? $tokens : [];
    }

    /** @return array{array<string, string>, string} */
    /**
     * A multipart/form-data body with fields and one uploaded file.
     *
     * @param array<string, mixed> $fields The plain fields, by name.
     * @param string $name The field name of the file.
     * @param string $file The file name sent for it.
     * @param string $bytes The file's content.
     * @return array{array<string, string>, string} The header with the content type and boundary, and the body.
     */
    private static function multipart(array $fields, string $name, string $file, string $bytes): array
    {
        $body = '';
        foreach ($fields as $field => $value) {
            $body .= '--' . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"" . $field . "\"\r\n\r\n" . $value . "\r\n";
        }
        $body .= '--' . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"" . $name . '"; filename="' . $file . "\"\r\nContent-Type: text/css\r\n\r\n" . $bytes . "\r\n--" . self::BOUNDARY . "--\r\n";

        return [['Content-Type' => 'multipart/form-data; boundary=' . self::BOUNDARY], $body];
    }
}
