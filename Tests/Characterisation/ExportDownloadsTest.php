<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * How the export downloads are served, over HTTP: the member's (`/account/export/`) and the administrator's (`/admin/export/`) RSS and WordPress files.
 * What each holds, who may ask for one, and the full archive are `AdminPortabilityPagesTest`'s and `Tests\Portability\QueuedPortabilityTest`'s.
 */
final class ExportDownloadsTest extends PermalinkSiteCase
{
    protected const SHARED_SITE = true;

    /** This class asserts its answers itself and records none (the site case asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException('ExportDownloadsTest records no answer.');
    }

    protected function seedSharedSite(): void
    {
        $this->seedPermalinkContent();
    }

    /**
     * Every download is an attachment of its own type that a browser is told not to sniff. Catches: an export, which holds a member's posts and markup
     * from them, opened by the browser as a page of the site and its markup run.
     */
    public function testEveryDownloadIsAnAttachmentABrowserIsToldNotToSniff(): void
    {
        foreach ([
            'the member\'s RSS' => ['/account/export/rss/', 'owner', [], 'application/rss+xml', 'user_export.rss'],
            'the member\'s RSS with private posts' => ['/account/export/rss/', 'owner', ['allposts' => '1'], 'application/rss+xml', 'user_export.rss'],
            'the member\'s WordPress file' => ['/account/export/wxr/', 'owner', [], 'application/xml', 'user_export.xml'],
            'the administrator\'s RSS' => ['/admin/export/rss/', 'admin', [], 'application/rss+xml', 'export.rss'],
            'the administrator\'s WordPress file' => ['/admin/export/wxr/', 'admin', [], 'application/xml', 'export.xml'],
        ] as $case => [$path, $viewer, $fields, $type, $filename]) {
            $answer = $this->site()->request('POST', $path, $this->asViewer($viewer), ['__bTk' => $this->tokenOf($viewer)] + $fields);
            $this->assertSame(200, $answer->status, $case);
            $this->assertStringStartsWith($type, (string) $answer->header('Content-Type'), $case);
            $this->assertSame('attachment; filename=' . $filename, $answer->header('Content-Disposition'), $case);
            $this->assertSame('nosniff', $answer->header('X-Content-Type-Options'), $case);
        }
    }
}
