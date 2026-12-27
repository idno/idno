<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Idno\Common\Page;

/**
 * Test-environment only: the edit page a third-party content type's plugin registers for its own addresses (under IDNO_TEST_CLAIM_ROUTES=content-pages, at
 * `/thirdparty/edit/?`, and for the status form's address after the Status plugin registered it), which the site's own content pages must leave alone.
 */
class ThirdPartyEditPage extends Page
{
    /** Answers a GET with a fixed text that shows this page served it. */
    public function getContent()
    {
        echo 'third-party-edit-page';
    }

    /** Answers a POST with a fixed text that shows this page served it. */
    public function postContent()
    {
        echo 'third-party-edit-page-post';
    }
}
