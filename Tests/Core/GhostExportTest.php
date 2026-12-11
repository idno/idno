<?php

namespace Tests\Core {

    use ConsolePlugins\GhostExport\Main;

    class GhostExportTest extends \PHPUnit\Framework\TestCase
    {

        // Catches: the Ghost export marking every post as published and public, drafts and private posts too
        public function testAGhostExportNeverPublishesAPrivatePostOrADraft()
        {
            $draft = ['status' => 'draft', 'visibility' => 'public'];
            $held  = ['status' => 'draft', 'visibility' => 'members'];

            $this->assertSame(['status' => 'published', 'visibility' => 'public'], Main::ghostAudience('PUBLIC', 'published', false));
            $this->assertSame(['status' => 'published', 'visibility' => 'public'], Main::ghostAudience('PUBLIC', null, false));
            $this->assertSame($draft, Main::ghostAudience('PUBLIC', 'draft', false));

            // Members only, an access group, and no access recorded at all
            foreach (['SITE', 'https://example.com/view/a-group', null] as $access) {
                foreach (['published', 'draft'] as $status) {
                    $this->assertNull(Main::ghostAudience($access, $status, false));
                    $this->assertSame($held, Main::ghostAudience($access, $status, true));
                }
            }
        }
    }
}
