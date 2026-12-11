<?php

namespace Tests\Core {

    use ConsolePlugins\GhostExport\Main;

    class GhostExportTest extends \PHPUnit\Framework\TestCase
    {

        // Catches: the Ghost export marking every post as published and public, drafts and private posts too
        public function testAGhostExportNeverPublishesAPrivatePostOrADraft()
        {
            $published = ['status' => 'published', 'visibility' => 'public'];
            $this->assertSame($published, Main::ghostAudience('PUBLIC', 'published'));
            $this->assertSame($published, Main::ghostAudience('PUBLIC', null));
            $this->assertSame(['status' => 'draft', 'visibility' => 'public'], Main::ghostAudience('PUBLIC', 'draft'));

            // Members only, an access group, and no access recorded at all
            foreach (['SITE', 'https://example.com/view/a-group', null] as $access) {
                foreach (['published', 'draft'] as $status) {
                    $this->assertSame(['status' => 'draft', 'visibility' => 'members'], Main::ghostAudience($access, $status));
                }
            }
        }
    }
}
