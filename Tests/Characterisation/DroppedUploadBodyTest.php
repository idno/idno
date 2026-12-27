<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Acceptance\Browser;
use Tests\Support\LogsIn;
use Tests\Support\PrivateSiteTestCase;

/**
 * A form posted with more than the server's post_max_size is thrown away whole by PHP, the form token with it. The person must be told the
 * upload was too large and by how much, on a legacy page and on a controller's page, and not "Invalid token.".
 */
final class DroppedUploadBodyTest extends PrivateSiteTestCase
{
    use LogsIn;

    private const LARGE = 6000;
    private const MARKER = 'dropped-body-marker';

    /**
     * Lowers the post size limit to 2K and keeps PHP's warning about the dropped body out of the page.
     */
    protected function siteIni(): array
    {
        // (PHP warns at startup that it dropped the body: a production server does not print that into the page)
        return ['post_max_size' => '2K', 'display_errors' => '0'];
    }

    /**
     * Pages to post to: a legacy page and a controller page, each with the form on it whose token is used.
     *
     * @return array<string, array{0: string, 1: string}> the page, and the form on it whose token is used
     */
    public static function pages(): array
    {
        return [
            'a legacy page' => ['status/edit', 'status/edit'],
            'a controller page' => ['_test/site-page/post', 'status/edit'],
        ];
    }

    /** What the person reads on the next page: the messages the refused post left in the session */
    private function messagesAfter(string $cookie): string
    {
        return Browser::text($this->site()->request('GET', 'account/settings/', ['Cookie' => $cookie])->body);
    }

    /** How many stored records hold the text the refused request carried: what the refused post saved */
    private function savedCount(): int
    {
        return (int) $this->runInSite('$n = 0; foreach (\\Idno\\Core\\Idno::site()->db()->getRecords([], [], 500, 0) ?: [] as $r) { if (strpos(json_encode($r), ' . $this->literal(self::MARKER) . ') !== false) { $n++; } } return $n;');
    }

    /**
     * A form-encoded body larger than the post size limit the site runs with.
     */
    private function large(): string
    {
        return 'body=' . self::MARKER . str_repeat('x', self::LARGE);
    }

    /**
     * A POST larger than the site accepts is answered with a message about its size, not with an invalid token, and saves nothing.
     *
     * @dataProvider pages
     */
    public function testALargePostIsAnsweredWithItsSizeAndNotWithInvalidToken(string $path, string $formAction): void
    {
        $cookie = $this->registerUser('ada');

        $response = $this->site()->request('POST', $path, ['Cookie' => $cookie, 'Content-Type' => 'application/x-www-form-urlencoded'], $this->large());

        $this->assertSame(302, $response->status);
        $text = $this->messagesAfter($cookie);
        $this->assertStringContainsString('larger than this site accepts at once (2 KB)', $text);
        $this->assertStringNotContainsString('Invalid token.', $text);
        $this->assertSame(0, $this->savedCount(), 'nothing was saved');
    }

    /**
     * A token carried in the address must not make a page act on the empty body PHP left.
     *
     * @dataProvider pages
     */
    public function testALargePostWithTheTokenInItsAddressStillChangesNothing(string $path, string $formAction): void
    {
        $cookie = $this->registerUser('ada');
        $form = $this->site()->request('GET', 'status/edit?body=x', ['Cookie' => $cookie]);
        $token = self::formToken($form->body, $formAction . '/')['__bTk'] ?? self::formToken($form->body, $formAction)['__bTk'];

        $response = $this->site()->request('POST', $path . '?__bTk=' . $token, ['Cookie' => $cookie, 'Content-Type' => 'application/x-www-form-urlencoded'], $this->large());

        $this->assertSame(302, $response->status, 'refused, the page was not served');
        $this->assertStringContainsString('larger than this site accepts at once', $this->messagesAfter($cookie));
        $this->assertSame(0, $this->savedCount(), 'nothing was saved');
    }

    /**
     * A small POST without a token is still refused as an invalid token, not as too large.
     *
     * @dataProvider pages
     */
    public function testASmallPostWithNoTokenIsStillInvalidToken(string $path, string $formAction): void
    {
        $cookie = $this->registerUser('ada');

        $response = $this->site()->request('POST', $path, ['Cookie' => $cookie, 'Content-Type' => 'application/x-www-form-urlencoded'], 'body=short');

        $this->assertSame(302, $response->status);
        $text = $this->messagesAfter($cookie);
        $this->assertStringContainsString('Invalid token.', $text);
        $this->assertStringNotContainsString('larger than this site accepts', $text);
    }

    // A script's POST gets the refusal an XHR POST gets, not a redirect it cannot follow
    public function testAnXhrLargePostToAControllerPageIsRefused(): void
    {
        $cookie = $this->registerUser('ada');

        $response = $this->site()->request('POST', '_test/site-page/post', ['Cookie' => $cookie, 'X-Requested-With' => 'XMLHttpRequest', 'Content-Type' => 'application/x-www-form-urlencoded'], $this->large());

        $this->assertSame(403, $response->status);
        $this->assertStringContainsString('larger than this site accepts at once', Browser::text($response->body));
    }

    // The browser is sent back to the form it came from, and to the site's address when it names none
    public function testTheBrowserIsSentBackToTheFormItCameFrom(): void
    {
        $cookie = $this->registerUser('ada');
        $headers = ['Cookie' => $cookie, 'Content-Type' => 'application/x-www-form-urlencoded'];

        $back = $this->site()->request('POST', 'status/edit', $headers + ['Referer' => $this->site()->baseUrl() . 'status/edit?body=x'], $this->large());
        $elsewhere = $this->site()->request('POST', 'status/edit', $headers + ['Referer' => 'https://evil.example/form'], $this->large());

        $this->assertSame($this->site()->baseUrl() . 'status/edit?body=x', $back->header('Location'));
        $this->assertSame($this->site()->baseUrl(), $elsewhere->header('Location'), 'never to another site');
    }

    // A script that signs its requests is told, as JSON with the status 413, that it was too large; the page does not run
    public function testASignedLargePostIsRefusedWithA413AndSavesNothing(): void
    {
        $this->registerUser('ada');
        $headers = self::signedHeadersFor('ada', $this->apiKeyOf('ada'), '/status/edit') + ['Content-Type' => 'application/x-www-form-urlencoded'];

        $response = $this->site()->request('POST', 'status/edit', $headers, $this->large());

        $this->assertSame(413, $response->status, substr($response->body, 0, 300));
        $this->assertStringContainsString('larger than this site accepts at once', (string) json_encode($response->json()));
        $this->assertSame(0, $this->savedCount(), 'nothing was saved');
    }

    public function testASignedLargePostToAControllerPageIsRefusedWith413(): void
    {
        $this->registerUser('ada');
        $headers = self::signedHeadersFor('ada', $this->apiKeyOf('ada'), '/_test/site-page/post') + ['Content-Type' => 'application/x-www-form-urlencoded'];

        $response = $this->site()->request('POST', '_test/site-page/post', $headers, $this->large());

        $this->assertSame(413, $response->status, substr($response->body, 0, 300));
        $this->assertStringContainsString('larger than this site accepts at once', (string) json_encode($response->json()));
    }

    // A POST that asks to be served as a PUT cannot skip the rule: it is a POST whose body PHP dropped
    public function testAMethodOverrideCannotSkipTheRule(): void
    {
        $cookie = $this->registerUser('ada');
        $form = $this->site()->request('GET', 'status/edit?body=x', ['Cookie' => $cookie]);
        $token = self::formToken($form->body, 'status/edit/')['__bTk'] ?? self::formToken($form->body, 'status/edit')['__bTk'];

        $response = $this->site()->request('POST', '_test/site-page/post?__bTk=' . $token, ['Cookie' => $cookie, 'X-HTTP-Method-Override' => 'PUT', 'Content-Type' => 'application/x-www-form-urlencoded'], $this->large());

        $this->assertSame(302, $response->status, 'refused, the page was not served');
        $this->assertStringContainsString('larger than this site accepts at once', $this->messagesAfter($cookie));
    }
}
