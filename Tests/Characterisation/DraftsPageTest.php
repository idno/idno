<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * The member's drafts page (`/drafts/`) over HTTP: each member is shown their own drafts and nobody else's, an administrator included, in every form it is
 * asked for; a visitor is refused; the drafts are listed a page at a time. How the page reads its offset is held by
 * `Tests\Unit\Http\Controller\Member\MemberPagesControllerTest`, a visitor's refusal and a signed request's welcome by `Tests\Core\GatekeeperTest`.
 *
 * The viewers are `visitor` (nobody), `member` (Carol, who has no draft), `owner` (Bob, who has twenty-six drafts, so that the drafts have a second page)
 * and `admin` (Ada, who has drafts of her own).
 */
final class DraftsPageTest extends PermalinkSiteCase
{
    protected const SHARED_SITE = true;

    /** Words only Bob's newest draft holds, and words only his oldest (the permalink site's, the twenty-sixth) holds. */
    private const NEWEST = 'Bob\'s draft number 25, not yet published.';

    private const OLDEST = 'Bob has a draft he has not';

    private const ADAS = 'Ada\'s second draft, not yet published.';

    /** This class asserts its answers itself and records none (the site case asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException('DraftsPageTest records no answer.');
    }

    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    protected function seedSharedSite(): void
    {
        $this->seedPermalinkContent();
        $seeded = $this->runInSite(<<<'PHP'
        $at = static fn (string $when): int => (int) strtotime($when . ' UTC');
        $id = static fn (int $n): string => '000000000000400080000000' . sprintf('%08x', 0x10000000 + $n);
        $bob = \Idno\Entities\User::getByHandle('bob');
        $ada = \Idno\Entities\User::getByHandle('ada');

        $draft = static function (int $n, $owner, string $text) use ($id, $at): void {
            $entity = new \IdnoPlugins\Status\Status();
            $entity->_id = $id($n);
            $entity->body = $text;
            $entity->setOwner($owner);
            $entity->setAccess('PUBLIC');
            $entity->setPublishStatus('draft');
            $entity->created = $at('2026-04-01 10:00:00') + $n * 3600;
            $entity->setSlugResilient($text);
            if (!$entity->save(true)) {
                throw new \RuntimeException('draft not saved');
            }
        };
        // twenty-five more drafts of Bob's, besides the one the permalink site holds: twenty-six, a second page of one
        for ($n = 1; $n <= 25; $n++) {
            $draft($n, $bob, 'Bob\'s draft number ' . $n . ', not yet published.');
        }
        $draft(100, $ada, 'Ada\'s second draft, not yet published.');

        return true;
        PHP);
        $this->assertTrue($seeded);
    }

    /** Catches: a member's drafts shown to another member or to an administrator, in any form; or the owner's page not listing them, or being cached. */
    public function testEachMemberIsShownTheirOwnDraftsAndNobodyElses(): void
    {
        $viewers = [
            'owner' => [true, false],
            'member' => [false, false],
            'admin' => [false, true],
        ];
        foreach ($viewers as $viewer => [$seesBobs, $seesAdas]) {
            foreach (['html', 'json', 'markdown'] as $form) {
                [$path, $headers] = self::form('/drafts/', $form);
                $answer = $this->site()->request('GET', $path, $this->asViewer($viewer, $headers));
                $why = $viewer . ' as ' . $form;
                $this->assertSame(200, $answer->status, $why);
                $this->assertSame($seesBobs, str_contains(self::text($answer->body), self::NEWEST), $why . ': Bob\'s drafts');
                $this->assertSame($seesAdas, str_contains(self::text($answer->body), self::ADAS), $why . ': Ada\'s drafts');
                $this->assertStringContainsString('no-store', (string) $answer->header('Cache-Control'), $why . ': drafts are not cached');
            }
        }

        // a signed request acts as its member
        $answer = $this->site()->request('GET', '/drafts/', self::signedHeadersFor('bob', $this->bobsKey(), '/drafts/'));
        $this->assertSame(200, $answer->status, 'a signed request');
        $this->assertStringContainsString(self::NEWEST, self::text($answer->body), 'a signed request is shown its member\'s drafts');

        // the address of another member does not choose whose drafts are listed
        $carol = $this->runInSite('return \Idno\Entities\User::getByHandle(\'carol\')->getUUID();');
        $answer = $this->site()->request('GET', '/drafts/?owner=' . rawurlencode((string) $carol), $this->asViewer('admin'));
        $this->assertStringNotContainsString(self::NEWEST, self::text($answer->body), 'owner= is ignored');
        $answer = $this->site()->request('GET', '/drafts/?owner=' . rawurlencode((string) $this->runInSite('return \Idno\Entities\User::getByHandle(\'bob\')->getUUID();')), $this->asViewer('member'));
        $this->assertStringNotContainsString(self::NEWEST, self::text($answer->body), 'another member cannot ask for Bob\'s drafts by his address');
    }

    /** A visitor has no drafts page in any form, and is sent none of anyone's drafts. */
    public function testAVisitorIsRefusedInEveryForm(): void
    {
        foreach (['html', 'json', 'markdown', 'rss'] as $form) {
            [$path, $headers] = self::form('/drafts/', $form);
            $answer = $this->site()->request('GET', $path, $headers);
            $this->assertSame(403, $answer->status, $form);
            $this->assertStringNotContainsString('not yet published', $answer->body, $form);
        }
        $this->assertSame(403, $this->site()->request('GET', '/drafts/?offset=25')->status, 'a later page');
        $this->assertSame(403, $this->site()->request('GET', '/drafts/', ['X-Requested-With' => 'XMLHttpRequest'])->status, 'a script');
    }

    /** Catches: drafts lost between pages, or a page past the end listing the first page again. */
    public function testTheDraftsAreListedTwentyFiveToAPage(): void
    {
        $first = self::text($this->site()->request('GET', '/drafts/', $this->asViewer('owner'))->body);
        $this->assertSame(25, substr_count($first, 'not yet published.'), 'the first page holds twenty-five');
        $this->assertStringContainsString(self::NEWEST, $first, 'newest first');
        $this->assertStringNotContainsString(self::OLDEST, $first, 'the twenty-sixth is on the next page');

        $second = $this->site()->request('GET', '/drafts/?offset=25', $this->asViewer('owner'));
        $this->assertSame(200, $second->status);
        $this->assertStringContainsString(self::OLDEST, self::text($second->body), 'the second page holds the twenty-sixth');
        $this->assertStringNotContainsString(self::NEWEST, self::text($second->body));

        $far = $this->site()->request('GET', '/drafts/?offset=10000', $this->asViewer('owner'));
        $this->assertSame(200, $far->status, 'a page past the end');
        $this->assertStringNotContainsString('not yet published', self::text($far->body), 'a page past the end lists nothing');
    }

    /** The answer's text with the escaping of each form undone, so that a draft's words can be looked for in any of them. */
    private static function text(string $body): string
    {
        return html_entity_decode(str_replace(['\\/', '\\u0027', "\\'"], ['/', "'", "'"], $body), ENT_QUOTES);
    }
}
