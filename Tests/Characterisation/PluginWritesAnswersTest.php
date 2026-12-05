<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;
use Tests\Support\RecordedAnswers;

/**
 * What the plugin pages that save something do when they are posted, recorded from the pages as they are over HTTP on a site of the test's own (the
 * requests change it): the Styles page (typed, uploaded, refused to a member) and the stylesheet it serves, the Webhooks page, the Home page content
 * page, the static pages' home page, category and reorder addresses, Like's title callback, the IndiePub account's add and revoke addresses and the
 * ActivityPub page, which saves nothing. For each, the answer (the status, the headers and the `<main>` of the page: `RECORD_MAIN_ONLY`) and what the
 * site stored, read back from the site itself and recorded the same way (`<case>-stored`, a JSON text). Every case name is a literal of the test.
 *
 * Nothing in a recording moves with the clock or the random ids: the site, its members and its static pages are seeded with fixed ids and times, and
 * the one random value, an IndieAuth access token, is replaced by a label in each answer and each stored state that holds it. A capture that is
 * verified runs the whole scenario on a second site of its own.
 */
final class PluginWritesAnswersTest extends PrivateSiteTestCase
{
    use RecordedAnswers;

    protected const GROUP = 'plugin-writes';

    protected const RECORD_MAIN_ONLY = true;

    private const PASSWORD = 'plugin-writes-passphrase-7';

    private const FIRST_PAGE = '00000000000040008000000000000051';

    private const SECOND_PAGE = '00000000000040008000000000000052';

    private const SEEDED_TOKEN = 'seeded-access-token-for-the-plugin-writes';

    private const BOUNDARY = 'pluginwritesboundary';

    /** @var array<string, string> the session cookie of each member, by handle */
    private array $cookies = [];

    /** @var array<string, string> the form token of each member's session, by handle */
    private array $tokens = [];

    /** @var list<string> what each case did not answer as recorded */
    private array $failures = [];

    /** The token the add case issued, which the revoke case revokes. */
    private string $revokeTarget = '';

    public static function tearDownAfterClass(): void
    {
        try {
            self::assertRecordedAnswersComplete();
        } finally {
            parent::tearDownAfterClass();
        }
    }

    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_TEST_REMOTE_STAND_IN' => '93.184.216.34:80'];
    }

    /**
     * Catches: a moved plugin page that stores something other than the legacy page stored (the stylesheet, the webhooks, the home page's content types,
     * the home page, the categories, the order of the pages, the access tokens) or sends the administrator or member somewhere else afterwards.
     */
    public function testWhatThePluginPagesStoreAndWhereTheyGo(): void
    {
        $this->failures = [];
        $this->scenario();
        if (getenv('IDNO_TEST_CAPTURE_GOLDENS') === 'verify') {
            $this->tearDown();
            $this->setUp();
            $this->scenario();
        }
        $this->assertSame([], $this->failures, implode("\n\n", $this->failures));
    }

    private function scenario(): void
    {
        $this->seed();
        $this->stylesCases();
        $this->webhooksCases();
        $this->homepageTypesCases();
        $this->staticPagesCases();
        $this->likeCases();
        $this->indiePubCases();
        $this->activityPubCases();
    }

    private function seed(): void
    {
        $this->runInSite(str_replace(
            ['%PASSWORD%', '%FIRST%', '%SECOND%', '%TOKEN%'],
            [$this->literal(self::PASSWORD), $this->literal(self::FIRST_PAGE), $this->literal(self::SECOND_PAGE), $this->literal(self::SEEDED_TOKEN)],
            <<<'PHP'
        $site = \Idno\Core\Idno::site();
        $config = $site->config();
        $config->title = 'The Plugin Writes Site';
        $config->staticPages = ['categories' => "Docs\nAbout"];
        $config->save();
        $at = static fn (string $when): int => (int) strtotime($when . ' UTC');
        $make = static function (string $id, string $handle, string $name, bool $admin) use ($at): \Idno\Entities\User {
            $user = new \Idno\Entities\User();
            $user->_id = $id;
            $user->uuid = 'https://writes.example/view/' . $id;
            $user->handle = $handle;
            $user->email = $handle . '@example.com';
            $user->setTitle($name);
            $user->setPassword(%PASSWORD%);
            if ($admin) {
                $user->setAdmin(true);
            }
            $user->created = $at('2026-01-02 09:00:00');
            $user->profile = ['description' => ''];
            if (!$user->save(true)) {
                throw new \RuntimeException($handle . ' not saved');
            }

            return $user;
        };
        $ada = $make('00000000000040008000000000000001', 'ada', 'Ada Administrator', true);
        $bob = $make('00000000000040008000000000000002', 'bob', 'Bob Member', false);
        $bob->indieauth_tokens = [%TOKEN% => ['me' => '', 'redirect_uri' => 'https://client.example/callback', 'scope' => 'create media', 'client_id' => 'https://client.example/', 'issued_at' => $at('2026-02-01 10:00:00')]];
        $bob->save(true);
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
            $page->created = $at('2026-03-15 12:00:00');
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

    // ------------------------------------------------------------------ the requests, the recording and the stored state

    /** @param array<string, mixed> $fields */
    private function post(string $handle, string $path, array $fields = [], array $headers = []): SiteResponse
    {
        $response = $this->site()->request('POST', $path, ['Cookie' => $this->cookies[$handle]] + $headers, $fields + $this->tokenFields($handle, $path));

        // the answer to a script carries the time of the request as its `Last-Modified`, which no recording can hold: the header is kept, its time is not
        $clockless = static fn (string $line): string => preg_match('/\Alast-modified:/i', $line) === 1 ? 'Last-Modified: <the time of the request>' : $line;

        return new SiteResponse(
            $response->status,
            array_combine(array_keys($response->headers), array_map(static fn (string $name, string $value): string => strcasecmp($name, 'last-modified') === 0 ? '<the time of the request>' : $value, array_keys($response->headers), $response->headers)),
            $response->body,
            array_map($clockless, $response->lines),
        );
    }

    /** @return array<string, string> */
    private function tokenFields(string $handle, string $path): array
    {
        return ['__bTk' => $this->tokens[$handle], '__bTs' => (string) time(), '__bTa' => $this->baseUrl() . ltrim($path, '/')];
    }

    private function get(string $path, ?string $handle = null): SiteResponse
    {
        return $this->site()->request('GET', $path, $handle === null ? [] : ['Cookie' => $this->cookies[$handle]]);
    }

    /**
     * One case: its request is made by the closure and recorded; a case that does not answer as recorded is named, and the others still run.
     *
     * @param \Closure(): void $case
     */
    private function check(string $name, \Closure $case): void
    {
        try {
            $case();
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            $this->failures[] = $name . ': ' . $e->getMessage();
        }
    }

    /**
     * What the site stored: the settings of the names, read back through the site itself, as a recorded answer.
     *
     * @param list<string> $settings
     */
    private function storedSettings(array $settings): SiteResponse
    {
        $values = $this->runInSite('$config = \Idno\Core\Idno::site()->config(); $out = []; foreach ([' . implode(', ', array_map($this->literal(...), $settings)) . '] as $name) { $out[$name] = $config->$name ?? null; } return $out;');

        return $this->stored($values);
    }

    /** @param array<string, mixed> $values */
    private function stored(array $values): SiteResponse
    {
        return new SiteResponse(200, ['Content-Type' => 'application/json'], json_encode($values, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", ['Content-Type: application/json']);
    }

    /** The answer with each secret replaced by its label, in the body and in every header. */
    private function masked(SiteResponse $response, array $labels): SiteResponse
    {
        return new SiteResponse(
            $response->status,
            array_map(static fn (string $value): string => strtr($value, $labels), $response->headers),
            strtr($response->body, $labels),
            array_map(static fn (string $line): string => strtr($line, $labels), $response->lines),
        );
    }

    /** @return array{array<string, string>, string} */
    private static function multipart(array $fields, string $name, string $file, string $bytes): array
    {
        $body = '';
        foreach ($fields as $field => $value) {
            $body .= '--' . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"" . $field . "\"\r\n\r\n" . $value . "\r\n";
        }
        $body .= '--' . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"" . $name . '"; filename="' . $file . "\"\r\nContent-Type: text/css\r\n\r\n" . $bytes . "\r\n--" . self::BOUNDARY . "--\r\n";

        return [['Content-Type' => 'multipart/form-data; boundary=' . self::BOUNDARY], $body];
    }

    // ------------------------------------------------------------------ the cases

    private function stylesCases(): void
    {
        $this->check('styles-save', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'styles-save', $this->post('ada', '/admin/styles/', ['css' => "  body { color: #445566; }\n<script>alert(1)</script>  "]));
            $this->assertRecordedAnswer('plugin-writes', 'styles-save-stored', $this->storedSettings(['styles']));
            $this->assertRecordedAnswer('plugin-writes', 'styles-save-next', $this->get('/admin/styles/', 'ada'));
            $this->assertRecordedAnswer('plugin-writes', 'styles-site', $this->get('/styles/site/'));
        });
        $this->check('styles-upload', function (): void {
            [$headers, $body] = self::multipart($this->tokenFields('ada', '/admin/styles/') + ['css' => 'typed text the upload replaces'], 'import', 'site.css', ".uploaded { margin: 0; }\n");
            $this->assertRecordedAnswer('plugin-writes', 'styles-upload', $this->site()->request('POST', '/admin/styles/', ['Cookie' => $this->cookies['ada']] + $headers, $body));
            $this->assertRecordedAnswer('plugin-writes', 'styles-upload-stored', $this->storedSettings(['styles']));
            $this->assertRecordedAnswer('plugin-writes', 'styles-upload-site', $this->get('/styles/site/'));
        });
        $this->check('styles-by-member', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'styles-by-member', $this->post('bob', '/admin/styles/', ['css' => 'body { display: none; }']));
            $this->assertRecordedAnswer('plugin-writes', 'styles-by-member-stored', $this->storedSettings(['styles']));
        });
        $this->check('styles-clear', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'styles-clear', $this->post('ada', '/admin/styles/', ['css' => '']));
            $this->assertRecordedAnswer('plugin-writes', 'styles-clear-stored', $this->storedSettings(['styles']));
            $this->assertRecordedAnswer('plugin-writes', 'styles-clear-site', $this->get('/styles/site/'));
        });
    }

    private function webhooksCases(): void
    {
        $this->check('webhooks-save', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'webhooks-save', $this->post('ada', '/admin/webhooks/', [
                'webhooks' => ['https://hooks.example/first', 'not a web address', '   ', 'https://hooks.example/second'],
                'titles' => ['First hook', '', '', ''],
            ]));
            $this->assertRecordedAnswer('plugin-writes', 'webhooks-save-stored', $this->storedSettings(['webhook_syndication']));
            $this->assertRecordedAnswer('plugin-writes', 'webhooks-save-next', $this->get('/admin/webhooks/', 'ada'));
        });
        $this->check('webhooks-by-member', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'webhooks-by-member', $this->post('bob', '/admin/webhooks/', ['webhooks' => ['https://hooks.example/member'], 'titles' => ['']]));
            $this->assertRecordedAnswer('plugin-writes', 'webhooks-by-member-stored', $this->storedSettings(['webhook_syndication']));
        });
        $this->check('webhooks-clear', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'webhooks-clear', $this->post('ada', '/admin/webhooks/'));
            $this->assertRecordedAnswer('plugin-writes', 'webhooks-clear-stored', $this->storedSettings(['webhook_syndication']));
        });
    }

    private function homepageTypesCases(): void
    {
        $this->check('homepage-types-save', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'homepage-types-save', $this->post('ada', '/admin/homepage/', ['default_feed_content' => ['photos', 'no-such-type', 'photos', 'statusupdates']]));
            $this->assertRecordedAnswer('plugin-writes', 'homepage-types-save-stored', $this->storedSettings(['default_feed_content']));
            $this->assertRecordedAnswer('plugin-writes', 'homepage-types-save-next', $this->get('/admin/homepage/', 'ada'));
        });
        $this->check('homepage-types-by-member', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'homepage-types-by-member', $this->post('bob', '/admin/homepage/', ['default_feed_content' => ['posts']]));
            $this->assertRecordedAnswer('plugin-writes', 'homepage-types-by-member-stored', $this->storedSettings(['default_feed_content']));
        });
        $this->check('homepage-types-not-a-list', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'homepage-types-not-a-list', $this->post('ada', '/admin/homepage/', ['default_feed_content' => 'photos']));
            $this->assertRecordedAnswer('plugin-writes', 'homepage-types-not-a-list-stored', $this->storedSettings(['default_feed_content']));
        });
    }

    /** What the static pages' settings and the two pages' order hold, read back from the site. */
    private function storedStaticPages(): SiteResponse
    {
        $values = $this->runInSite(str_replace(['%FIRST%', '%SECOND%'], [$this->literal(self::FIRST_PAGE), $this->literal(self::SECOND_PAGE)], <<<'PHP'
        $config = \Idno\Core\Idno::site()->config();
        $out = ['staticPages' => $config->staticPages ?? null];
        foreach (['first' => %FIRST%, 'second' => %SECOND%] as $name => $id) {
            $page = \IdnoPlugins\StaticPages\StaticPage::getByID($id);
            $out[$name] = $page ? ['priority' => $page->priority, 'category' => $page->category] : null;
        }

        return $out;
        PHP
        ));

        return $this->stored($values);
    }

    private function staticPagesCases(): void
    {
        $first = self::FIRST_PAGE;
        $this->check('staticpages-homepage-set', function () use ($first): void {
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-homepage-set', $this->post('ada', '/staticpage/homepage/set/' . $first . '/'));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-homepage-set-stored', $this->storedStaticPages());
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-homepage-set-next', $this->get('/admin/staticpages/', 'ada'));
        });
        $this->check('staticpages-homepage-set-missing', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-homepage-set-missing', $this->post('ada', '/staticpages/homepage/set/no-such-page/'));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-homepage-set-missing-stored', $this->storedStaticPages());
        });
        $this->check('staticpages-homepage-clear-other', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-homepage-clear-other', $this->post('ada', '/staticpages/homepage/clear/' . self::SECOND_PAGE . '/'));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-homepage-clear-other-stored', $this->storedStaticPages());
        });
        $this->check('staticpages-homepage-set-by-member', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-homepage-set-by-member', $this->post('bob', '/staticpage/homepage/set/' . self::SECOND_PAGE . '/'));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-homepage-set-by-member-stored', $this->storedStaticPages());
        });
        $this->check('staticpages-homepage-clear', function () use ($first): void {
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-homepage-clear', $this->post('ada', '/staticpages/homepage/clear/' . $first . '/'));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-homepage-clear-stored', $this->storedStaticPages());
        });
        $this->check('staticpages-category-add', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-category-add', $this->post('ada', '/admin/staticpages/add/', ['category' => '  Notes  ']));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-category-add-stored', $this->storedStaticPages());
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-category-add-next', $this->get('/admin/staticpages/', 'ada'));
        });
        $this->check('staticpages-category-edit', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-category-edit', $this->post('ada', '/admin/staticpages/edit/', ['category' => 'Notes', 'new_category' => 'Notes and links']));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-category-edit-stored', $this->storedStaticPages());
        });
        // the reorder script of the page sends the form token with the request and asks as a script
        $script = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->check('staticpages-category-reorder', function () use ($script): void {
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-category-reorder', $this->post('ada', '/admin/staticpages/reorder/', ['category' => 'About', 'position' => '0'], $script));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-category-reorder-stored', $this->storedStaticPages());
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-category-reorder-bad-position', $this->post('ada', '/admin/staticpages/reorder/', ['category' => 'About', 'position' => '9'], $script));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-category-reorder-unknown', $this->post('ada', '/admin/staticpages/reorder/', ['category' => 'No such category', 'position' => '0'], $script));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-category-reorder-bad-stored', $this->storedStaticPages());
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-category-reorder-not-a-script', $this->post('ada', '/admin/staticpages/reorder/', ['category' => 'Docs', 'position' => '0']));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-category-reorder-not-a-script-stored', $this->storedStaticPages());
        });
        $this->check('staticpages-page-reorder', function () use ($script): void {
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-page-reorder', $this->post('ada', '/admin/staticpages/reorder/page/', ['page' => self::SECOND_PAGE, 'position' => '0'], $script));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-page-reorder-stored', $this->storedStaticPages());
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-page-reorder-bad-position', $this->post('ada', '/admin/staticpages/reorder/page/', ['page' => self::SECOND_PAGE, 'position' => '9'], $script));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-page-reorder-missing', $this->post('ada', '/admin/staticpages/reorder/page/', ['page' => 'no-such-page', 'position' => '0'], $script));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-page-reorder-bad-stored', $this->storedStaticPages());
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-page-reorder-not-a-script', $this->post('ada', '/admin/staticpages/reorder/page/', ['page' => self::FIRST_PAGE, 'position' => '0']));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-page-reorder-not-a-script-stored', $this->storedStaticPages());
        });
        $this->check('staticpages-reorder-by-member', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-reorder-by-member', $this->post('bob', '/admin/staticpages/reorder/', ['category' => 'Docs', 'position' => '1']));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-reorder-by-member-stored', $this->storedStaticPages());
        });
        $this->check('staticpages-category-delete', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-category-delete', $this->post('ada', '/admin/staticpages/delete/', ['category' => 'Notes and links']));
            $this->assertRecordedAnswer('plugin-writes', 'staticpages-category-delete-stored', $this->storedStaticPages());
        });
    }

    private function likeCases(): void
    {
        $this->check('like-callback', function (): void {
            $own = $this->get('/like/callback/?url=' . rawurlencode($this->baseUrl()), 'ada');
            $this->assertRecordedAnswer('plugin-writes', 'like-callback-own-page', $own);
            $this->assertRecordedAnswer('plugin-writes', 'like-callback-short-title', $this->get('/like/callback/?url=' . rawurlencode('http://93.184.216.34/plugin-writes-short-title'), 'bob'));
            $this->assertRecordedAnswer('plugin-writes', 'like-callback-long-title', $this->get('/like/callback/?url=' . rawurlencode('http://93.184.216.34/plugin-writes-long-title'), 'bob'));
            $this->assertRecordedAnswer('plugin-writes', 'like-callback-no-address', $this->get('/like/callback/', 'bob'));
            $this->assertRecordedAnswer('plugin-writes', 'like-callback-visitor', $this->get('/like/callback/?url=' . rawurlencode('http://93.184.216.34/plugin-writes-short-title')));
        });
    }

    private function indiePubCases(): void
    {
        $this->check('indiepub-add', function (): void {
            $before = array_keys($this->tokensOf('bob'));
            $this->assertRecordedAnswer('plugin-writes', 'indiepub-add', $this->post('bob', '/account/indiepub/add/', ['client_id' => 'https://client.example/app', 'redirect_uri' => 'https://client.example/app/callback']));
            $new = array_values(array_diff(array_keys($this->tokensOf('bob')), $before));
            $this->assertCount(1, $new, 'one access token was issued');
            $labels = [$new[0] => '{new-token}', self::SEEDED_TOKEN => '{seeded-token}'];
            $this->assertRecordedAnswer('plugin-writes', 'indiepub-add-stored', $this->storedTokens('bob', $labels));
            $this->assertRecordedAnswer('plugin-writes', 'indiepub-add-next', $this->masked($this->get('/account/indiepub/', 'bob'), $labels));
            $this->revokeTarget = $new[0];
        });
        $this->check('indiepub-add-blank', function (): void {
            $this->assertRecordedAnswer('plugin-writes', 'indiepub-add-blank', $this->post('bob', '/account/indiepub/add/', ['client_id' => '', 'redirect_uri' => '']));
            $this->assertRecordedAnswer('plugin-writes', 'indiepub-add-blank-next', $this->masked($this->get('/account/indiepub/', 'bob'), [$this->revokeTarget => '{new-token}', self::SEEDED_TOKEN => '{seeded-token}']));
        });
        $this->check('indiepub-revoke', function (): void {
            $labels = [$this->revokeTarget => '{new-token}', self::SEEDED_TOKEN => '{seeded-token}'];
            $this->assertRecordedAnswer('plugin-writes', 'indiepub-revoke-unknown', $this->post('bob', '/account/indiepub/revoke/', ['token' => 'a-token-nobody-holds']));
            $this->assertRecordedAnswer('plugin-writes', 'indiepub-revoke-none', $this->post('bob', '/account/indiepub/revoke/'));
            $this->assertRecordedAnswer('plugin-writes', 'indiepub-revoke-other-members-token', $this->post('ada', '/account/indiepub/revoke/', ['token' => self::SEEDED_TOKEN]));
            $this->assertRecordedAnswer('plugin-writes', 'indiepub-revoke-refused-stored', $this->storedTokens('bob', $labels));
            $this->assertRecordedAnswer('plugin-writes', 'indiepub-revoke', $this->masked($this->post('bob', '/account/indiepub/revoke/', ['token' => $this->revokeTarget]), $labels));
            $this->assertRecordedAnswer('plugin-writes', 'indiepub-revoke-stored', $this->storedTokens('bob', $labels));
        });
    }

    /** @return array<string, array<string, mixed>> */
    private function tokensOf(string $handle): array
    {
        $tokens = $this->runInSite('return \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ')->indieauth_tokens ?: [];');

        return is_array($tokens) ? $tokens : [];
    }

    /** @param array<string, string> $labels */
    private function storedTokens(string $handle, array $labels): SiteResponse
    {
        $tokens = $this->tokensOf($handle);
        $out = [];
        foreach ($tokens as $token => $data) {
            $data['issued_at'] = is_int($data['issued_at'] ?? null) && $data['issued_at'] > 1_700_000_000 ? 'a time' : ($data['issued_at'] ?? null);
            $out[$labels[$token] ?? '{unknown-token}'] = $data;
        }
        ksort($out);

        return $this->stored($out);
    }

    private function activityPubCases(): void
    {
        $this->check('activitypub-admin-post', function (): void {
            $before = $this->siteFingerprint();
            $this->assertRecordedAnswer('plugin-writes', 'activitypub-admin-post', $this->post('ada', '/admin/activitypub/'));
            $this->assertSame($before, $this->siteFingerprint(), 'a POST to the ActivityPub page stores nothing');
            $this->assertRecordedAnswer('plugin-writes', 'activitypub-admin-post-by-member', $this->post('bob', '/admin/activitypub/'));
            $this->assertSame($before, $this->siteFingerprint(), 'a member\'s POST to the ActivityPub page stores nothing');
        });
    }
}
