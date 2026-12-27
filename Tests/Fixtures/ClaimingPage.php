<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Idno\Common\Page;

/**
 * Test-environment only: a legacy page with a handler for each method, at `/_test/legacy-claim`, and the page a "plugin" registers for a path a controller
 * serves (`hijackRoute()` of the login page's address, under IDNO_TEST_CLAIM_ROUTES=login-hijack), which takes it while the Legacy pages plugin is on,
 * and of patterns that match every address (IDNO_TEST_CLAIM_ROUTES=broad), which take only the addresses no controller serves.
 */
class ClaimingPage extends Page
{
    /**
     * Answers a GET with the text `claimed`.
     */
    public function getContent()
    {
        echo 'claimed';
    }

    /**
     * Answers a POST with the text `claimed-post`.
     */
    public function postContent()
    {
        echo 'claimed-post';
    }

    /**
     * Answers a PUT with the text `claimed-put`.
     */
    public function putContent()
    {
        echo 'claimed-put';
    }

    /**
     * Answers a DELETE with the text `claimed-delete`.
     */
    public function deleteContent()
    {
        echo 'claimed-delete';
    }
}
