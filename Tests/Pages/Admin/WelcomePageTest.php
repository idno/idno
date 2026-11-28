<?php

declare(strict_types=1);

namespace Tests\Pages\Admin;

use Tests\Support\PrivateSiteTestCase;

/**
 * The page a new administrator lands on does not ask a third party for text, and nothing a third party says is put into an administrator's session
 * or page (a session message is printed as markup).
 *
 * The site is a private one whose outbound requests are refused (the test client allows only the site's own origin) and logged, so the log of the
 * request shows whether the page asked another site for anything.
 */
final class WelcomePageTest extends PrivateSiteTestCase
{
    public function testTheWelcomePageMakesNoRequestToAnotherSiteAndAddsNoMessageFromOne(): void
    {
        $cookie = $this->registerUser('ada');
        $from = $this->logOffset();

        $answer = $this->site()->request('GET', 'admin/welcome/', ['Cookie' => $cookie]);

        $this->assertSame(200, $answer->status, $this->serverLog());
        $this->assertStringContainsString('Your site is ready', $answer->body);
        $this->assertDoesNotMatchRegularExpression('/Webservice request failed|No network in tests/', $this->logSince($from), 'Finishing the installation must not contact any other site.');
        $this->assertMatchesRegularExpression('~<div id="page-messages">\s*</div>~', $answer->body, 'Finishing the installation must not add a message taken from another site.');
    }
}
