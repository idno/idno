<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Tests;

/**
 * Only administrators reach the queue, a case, a member's record and the settings, and only with the form token do they change anything.
 */
final class AdminAccessTest extends ModerationSiteTestCase
{
    /**
     * The pages of the moderation administration.
     *
     * @return list<string> every page of the administration, as paths
     */
    private function pages(string $case, string $member): array
    {
        return ['admin/moderation/', 'admin/moderation/?tab=resolved', 'admin/moderation/?tab=banned', 'admin/moderation/?tab=log', 'admin/moderation/settings',
            'admin/moderation/case/' . $case, 'admin/moderation/member/' . $member];
    }

    // Catches: a member or a visitor reading the queue, a case (with who reported it) or a member's record, or changing a setting.
    public function testNoMemberAndNoVisitorReachesAnAdministrationPageOrAction(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $post = $this->post('alice', 'A reported post');
        $this->report('bob', 'post', $post, 'spam', 'Secret reporter context');
        $case = (string) $this->openCase('post', $post);

        foreach ($this->pages($case, $this->idOf('alice')) as $path) {
            foreach (['bob' => $this->cookie('bob'), 'a visitor' => ''] as $who => $cookie) {
                $response = $this->site()->request('GET', $path, $cookie === '' ? [] : ['Cookie' => $cookie]);
                $this->assertNotSame(200, $response->status, $who . ' was served ' . $path);
                $this->assertStringNotContainsString('Secret reporter context', $response->body);
            }
        }

        // With a valid form token of the member's own session the action is still refused
        foreach ([
            ['admin/moderation/case/' . $case, 'admin/moderation/case/' . $case . '/action', ['action' => 'remove', 'revision' => '1']],
            ['admin/moderation/member/' . $this->idOf('alice'), 'admin/moderation/member/' . $this->idOf('alice'), ['action' => 'ban']],
            ['admin/moderation/settings', 'admin/moderation/settings', ['moderation_contact_email' => 'evil@example.com']],
        ] as [$formPath, $action, $fields]) {
            $token = self::formToken($this->site()->request('GET', 'moderation/report?type=profile&id=' . $this->idOf('admin1'), ['Cookie' => $this->cookie('bob')])->body, 'moderation/report');
            $response = $this->site()->request('POST', $action, ['Cookie' => $this->cookie('bob')], $token + $fields);
            $this->assertNotSame(200, $response->status);
        }
        $this->assertSame('', (string) $this->inPlugin('return \Idno\Common\Entity::getByID(' . $this->literal($post) . ')->getModerationStatus();'));
        $this->assertFalse((bool) $this->inPlugin('return \Idno\Entities\User::getByID(' . $this->literal($this->idOf('alice')) . ')->isBanned();'));
        $this->assertSame('', (string) $this->inPlugin('return $c(\IdnoPlugins\Moderation\Service\Settings::class)->storedContact();'));
    }

    // Catches: an administrator's publishing credential (a signed API request) reading the queue or a case, or changing a setting: the pages are for the person in the browser.
    public function testASignedApiRequestReachesNoAdministrationPage(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $post = $this->post('alice', 'A reported post');
        $this->report('bob', 'post', $post, 'spam', 'Secret reporter context');
        $case = (string) $this->openCase('post', $post);
        $key = $this->apiKeyOf('admin1');

        foreach (['admin/moderation/', 'admin/moderation/case/' . $case, 'admin/moderation/settings'] as $path) {
            $response = $this->site()->request('GET', $path, self::signedHeadersFor('admin1', $key, '/' . $path));
            $this->assertNotSame(200, $response->status, $path);
            $this->assertStringNotContainsString('Secret reporter context', $response->body);
        }
        $remove = 'admin/moderation/case/' . $case . '/action';
        $this->assertNotSame(302, $this->site()->request('POST', $remove, self::signedHeadersFor('admin1', $key, '/' . $remove), ['action' => 'remove', 'revision' => '1'])->status);
        $this->assertSame('', (string) $this->inPlugin('return \Idno\Common\Entity::getByID(' . $this->literal($post) . ')->getModerationStatus();'));
    }

    // Catches: the settings being changed without the form token, by a request an administrator's browser was made to send.
    public function testSettingsAreNotSavedWithoutTheFormToken(): void
    {
        $this->member('admin1', true);
        $response = $this->site()->request('POST', 'admin/moderation/settings', ['Cookie' => $this->cookie('admin1')], ['moderation_contact_email' => 'evil@example.com']);
        $this->assertGreaterThanOrEqual(300, $response->status);
        $this->assertNotSame('evil@example.com', $this->inPlugin('return $c(\IdnoPlugins\Moderation\Service\Settings::class)->storedContact();'));
    }

    // Catches: an administrator's own pages answering no one, or the settings not being kept.
    public function testAdministratorsReachEveryPageAndKeepTheirSettings(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $post = $this->post('alice', 'A reported post');
        $this->report('bob', 'post', $post, 'spam');
        $case = (string) $this->openCase('post', $post);

        foreach ($this->pages($case, $this->idOf('alice')) as $path) {
            $this->assertSame(200, $this->site()->request('GET', $path, ['Cookie' => $this->cookie('admin1')])->status, $path);
        }
        $saved = $this->submit('admin1', 'admin/moderation/settings', 'admin/moderation/settings', ['moderation_contact_email' => 'appeals@example.com']);
        $this->assertSame(302, $saved->status);
        $this->assertSame('appeals@example.com', $this->inPlugin('return $c(\IdnoPlugins\Moderation\Service\Settings::class)->storedContact();'));
        $this->assertFalse((bool) $this->inPlugin('return $c(\IdnoPlugins\Moderation\Service\Settings::class)->notifiesAdmins();'), 'an unticked box is off');
    }

    // Catches: the pages failing on a site that has no reports at all.
    public function testEveryQueuePageWorksWithNoCases(): void
    {
        $this->member('admin1', true);
        foreach (['admin/moderation/', 'admin/moderation/?tab=resolved', 'admin/moderation/?tab=banned', 'admin/moderation/?tab=log', 'admin/moderation/settings'] as $path) {
            $this->assertSame(200, $this->site()->request('GET', $path, ['Cookie' => $this->cookie('admin1')])->status, $path);
        }
    }
}
