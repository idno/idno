<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Idno\Http\Page\HttpDate;

/**
 * The stored files of a private site (`walled_garden`): a visitor is given none of them, and is answered as for a file that is not there, so
 * that nothing says which files exist; a member is given what a member of an open site is given. The seeded files are `FileSiteCase`'s.
 */
final class PrivateSiteFilesTest extends FileSiteCase
{
    protected const SHARED_SITE = true;

    /** This class asserts its answers itself and records none (the site case asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException('PrivateSiteFilesTest records no answer.');
    }

    protected function siteEnvironment(): array
    {
        return ['IDNO_WALLED_GARDEN' => '1'];
    }

    protected function seedSharedSite(): void
    {
        $this->seedFiles();
    }

    /** A picture in a private community's post must not be fetched by anyone who has, or guesses, its address. */
    public function testAVisitorIsGivenNoFileAndIsAnsweredAsForOneThatIsNotThere(): void
    {
        $requests = [
            ['GET', []], ['HEAD', []], ['GET', ['Range' => 'bytes=0-9']],
            ['GET', ['If-Modified-Since' => HttpDate::format(self::WRITTEN + 86400)]], ['GET', ['X-Requested-With' => 'XMLHttpRequest']],
        ];
        foreach ($requests as [$method, $headers]) {
            $absent = $this->site()->request($method, '/file/' . str_repeat('0', 32) . '/x.bin', $headers);
            $this->assertSame(404, $absent->status);
            foreach (['image', 'pdf', 'html', 'attached-public', 'attached-site', 'attached-owner', 'attached-draft', 'restricted', 'site-export', 'recorded'] as $file) {
                $why = $file . ' ' . $method . ' ' . json_encode($headers);
                $answer = $this->site()->request($method, $this->fileAddress($file, '/x.bin'), $headers);
                $this->assertSame(404, $answer->status, $why);
                $this->assertSame($absent->header('Content-Type'), $answer->header('Content-Type'), $why);
                $this->assertSame(strlen($absent->body), strlen($answer->body), $why);
                $this->assertStringNotContainsString(substr(self::bytes(), 0, 10), $answer->body, $why);
                foreach (['Content-Disposition', 'ETag', 'Content-Range', 'Accept-Ranges'] as $header) {
                    $this->assertSame($absent->header($header), $answer->header($header), $why . ' ' . $header);
                }
            }
        }
    }

    /** The wall does not replace a file's own rights: a member is given what they could read on an open site, and an archive only an administrator. */
    public function testAMemberIsGivenWhatTheirAccessAllows(): void
    {
        $given = [
            ['image', 'member', 200], ['attached-public', 'member', 200], ['attached-site', 'member', 200], ['attached-owner', 'member', 404],
            ['attached-owner', 'owner', 200], ['restricted', 'member', 403], ['restricted', 'admin', 200], ['recorded', 'admin', 200],
        ];
        foreach ($given as [$file, $viewer, $status]) {
            $answer = $this->site()->request('GET', $this->fileAddress($file, '/x.bin'), $this->asViewer($viewer));
            $this->assertSame($status, $answer->status, $viewer . ' ' . $file);
            if ($status === 200) {
                $this->assertSame(self::bytes(), $answer->body, $viewer . ' ' . $file);
            } else {
                $this->assertStringNotContainsString(substr(self::bytes(), 0, 10), $answer->body, $viewer . ' ' . $file);
            }
        }
        $this->assertSame(404, $this->site()->request('GET', '/file/' . str_repeat('0', 32), $this->asViewer('member'))->status);
    }
}
