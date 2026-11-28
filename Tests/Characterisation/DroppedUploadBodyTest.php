<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Acceptance\Browser;
use Tests\Support\PrivateSiteTestCase;

/**
 * A form posted with more than the server's post_max_size is thrown away whole by PHP, the form token with it. The person must be told the
 * upload was too large and by how much, on a legacy page and on a controller's page, and not "Invalid token.".
 */
final class DroppedUploadBodyTest extends PrivateSiteTestCase
{
    private const LARGE = 6000;

    protected function siteIni(): array
    {
        // (PHP warns at startup that it dropped the body: a production server does not print that into the page)
        return ['post_max_size' => '2K', 'display_errors' => '0'];
    }

    /**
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

    private function large(): string
    {
        return 'body=' . str_repeat('x', self::LARGE);
    }

    /**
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
    }

    /**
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
}
