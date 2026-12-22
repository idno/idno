<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Idno\Common\ContentType;

/**
 * Test-environment only: a third-party content type that asks for the site's own form and delete (`PageHandler::addContentEditRoute()` and `addContentDeleteRoute()`, under
 * IDNO_TEST_CLAIM_ROUTES=content-pages, at `/optedin/edit/` and `/optedin/delete/<id>`). Its posts are status updates, so that its form has a template.
 */
class OptedInContentType extends ContentType
{
    public $title = 'Opted-in note';

    public $entity_class = 'IdnoPlugins\\Status\\Status';
}
