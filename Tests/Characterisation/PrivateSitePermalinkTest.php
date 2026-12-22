<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * A post's own page on a private site (`walled_garden`): a visitor is refused whatever the post and whatever form of it is asked for, and
 * learns nothing of it; a member is answered as on an open site. The seeded content is `PermalinkSiteCase`'s.
 */
final class PrivateSitePermalinkTest extends PermalinkSiteCase
{
    protected const SHARED_SITE = true;

    /** Every form a post's page can be asked for in. */
    private const FORMS = ['html', 'json', 'jsonp', 'rss', 'kml', 'markdown', 'md', 'query', 'accept-markdown', 'accept-activitypub', 'accept-json'];

    /** The posts of Bob a visitor of an open site could or could not read, and words only the post holds. */
    private const BOBS = [
        'bob-public' => 'Bob publishes a note anyone can read',
        'bob-site' => 'Bob writes a note for the members of the site',
        'bob-owner' => 'Bob keeps a note to himself',
        'bob-draft' => 'Bob has a draft he has not published',
    ];

    /** This class asserts its answers itself and records none (the site case asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException('PrivateSitePermalinkTest records no answer.');
    }

    protected function siteEnvironment(): array
    {
        return ['IDNO_WALLED_GARDEN' => '1'];
    }

    protected function seedSharedSite(): void
    {
        $this->seedPermalinkContent();
    }

    /** A private site that showed a visitor a post, in any form, would not be private. */
    public function testAVisitorIsRefusedEveryPostInEveryFormAndReadsNothingOfIt(): void
    {
        $targets = array_keys(self::BOBS);
        foreach ([...$targets, 'status', 'article', 'view-note-id', 'deleted', 'missing-slug'] as $post) {
            foreach (self::FORMS as $form) {
                [$path, $headers] = self::form($this->target($post), $form);
                $answer = $this->site()->request('GET', $path, $headers);
                $this->assertSame(403, $answer->status, $post . ' as ' . $form);
                foreach (self::BOBS as $words) {
                    $this->assertStringNotContainsString($words, $answer->body, $post . ' as ' . $form);
                }
            }
        }
        $this->assertSame(403, $this->site()->request('HEAD', $this->target('status'))->status, 'a HEAD is refused as a GET is');
    }

    /** A member of a private site reads what a member of an open site reads, and no more: the wall is not a second set of access rules. */
    public function testAMemberReadsWhatTheirAccessAllowsAndTheOwnerAndAnAdministratorReadThePrivatePost(): void
    {
        $readable = ['bob-public' => true, 'bob-site' => true, 'bob-owner' => false, 'bob-draft' => false];
        foreach ($readable as $post => $mayRead) {
            foreach (['html', 'json', 'md'] as $form) {
                [$path, $headers] = self::form($this->target($post), $form);
                $answer = $this->site()->request('GET', $path, $this->asViewer('member', $headers));
                if ($mayRead) {
                    $this->assertSame(200, $answer->status, $post . ' as ' . $form);
                    $this->assertStringContainsString(self::BOBS[$post], $answer->body, $post . ' as ' . $form);
                } else {
                    $this->assertSame(410, $answer->status, $post . ' as ' . $form);
                    $this->assertStringNotContainsString(self::BOBS[$post], $answer->body, $post . ' as ' . $form);
                }
            }
        }
        foreach (['deleted', 'missing-slug'] as $absent) {
            $this->assertSame(410, $this->site()->request('GET', $this->target($absent), $this->asViewer('member'))->status, $absent);
        }
        foreach (['owner', 'admin'] as $viewer) {
            $answer = $this->site()->request('GET', $this->target('bob-owner'), $this->asViewer($viewer));
            $this->assertSame(200, $answer->status, $viewer);
            $this->assertStringContainsString(self::BOBS['bob-owner'], $answer->body, $viewer);
        }
    }
}
