<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Idno\Common\Page;

/**
 * Test-environment only (`/_test/legacy-forward`): a legacy page whose state-changing handlers refuse with `forward()` and then carry on with
 * what a refusal must stop (it echoes `CONTINUED`, standing for the delete or the save that came next). `?exit=0` forwards without ending the
 * page, as a handler that sends the redirect and goes on does.
 */
class LegacyForwardPage extends Page
{
    /** Handles a POST: refuses it. */
    public function postContent()
    {
        $this->refuse();
    }

    /** Handles a PUT: refuses it. */
    public function putContent()
    {
        $this->refuse();
    }

    /** Handles a DELETE: refuses it. */
    public function deleteContent()
    {
        $this->refuse();
    }

    /** Forwards to the site's address, ending the page unless `?exit=0`, then echoes CONTINUED to show the handler went on. */
    private function refuse(): void
    {
        $this->forward('', $this->getInput('exit') !== '0');
        echo 'CONTINUED';
    }
}
