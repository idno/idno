<?php

declare(strict_types=1);

namespace Tests\Pages;

use Tests\Support\PrivateSiteTestCase;

/**
 * The edit page of an existing post has a Delete control, so a draft (reached only through its edit page) can be deleted; after a
 * delete the member does not land on the page of the post that no longer exists. Over HTTP on a site of the test's own, as Bob (the
 * site's first member, so an administrator) and Carol.
 */
final class DeleteFromEditPageTest extends PrivateSiteTestCase
{
    protected const SHARED_SITE = false;

    private string $bob = '';
    private string $carol = '';

    /** Registers Bob (the first member, so an administrator), adds Carol and signs her in. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->bob = $this->registerUser('bob');
        $this->addUser('carol');
        $this->carol = $this->loginCookie('carol', 'correct-horse-battery-9');
    }

    /**
     * Creates a status post as Bob with the body, as a draft or published, and finds it in the database.
     *
     * @return array{0: string, 1: string} the post's id and the address of its edit page
     */
    private function post(string $body, bool $draft): array
    {
        $form = $this->site()->request('GET', 'status/edit?body=x', ['Cookie' => $this->bob]);
        $response = $this->site()->request('POST', 'status/edit/', ['Cookie' => $this->bob], $this->formToken($form->body, 'status/edit/') + ['body' => $body, 'access' => 'PUBLIC'] + ($draft ? ['publish_status' => 'draft'] : []));
        $this->assertSame(302, $response->status, $this->serverLog());
        $id = (string) $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); foreach (\IdnoPlugins\Status\Status::get([], [], 50) ?: [] as $s) { if (str_contains((string) $s->body, ' . $this->literal($body) . ')) { return $s->getID(); } } return "";');
        $this->assertNotSame('', $id);

        return [$id, 'status/edit/' . $id];
    }

    /** Whether a post with the id still exists, whatever its access. */
    private function exists(string $id): bool
    {
        return (bool) $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); return \Idno\Common\Entity::getByID(' . $this->literal($id) . ') !== false;');
    }

    /**
     * Submits the delete form the edit page carries, as the browser does after the confirmation.
     *
     * @return \Tests\Characterisation\SiteResponse The site's answer to the delete form.
     */
    private function deleteFromTheEditPage(string $id, string $edit)
    {
        $page = $this->site()->request('GET', $edit, ['Cookie' => $this->bob]);
        $this->assertSame(200, $page->status, $this->serverLog());
        $this->assertStringContainsString('idno-edit-delete', $page->body, 'the edit page has the control');
        $this->assertSame(1, preg_match('#<form[^>]*action="[^"]*/delete/' . $id . '"[^>]*>(.*?)</form>#s', $page->body, $form), 'and the delete form it submits');
        $this->assertSame(1, preg_match('/name="__bTk" value="([0-9a-f]{64})"/', $form[1], $token));

        return $this->site()->request('POST', 'delete/' . $id, ['Cookie' => $this->bob, 'Referer' => $this->baseUrl() . $edit], ['__bTk' => $token[1]]);
    }

    // A draft had no way to be deleted, and deleting it left the member on the edit page of a post that was gone
    public function testADraftIsDeletedFromItsEditPageAndTheMemberLandsOnTheDrafts(): void
    {
        [$id, $edit] = $this->post('A draft to throw away', true);

        $response = $this->deleteFromTheEditPage($id, $edit);

        $this->assertFalse($this->exists($id), 'the draft is gone');
        $this->assertSame(302, $response->status);
        $this->assertSame('/drafts/', (string) parse_url((string) $response->header('Location'), PHP_URL_PATH), 'the member lands on the drafts, not on the page that no longer exists');
        $drafts = $this->site()->request('GET', 'drafts/', ['Cookie' => $this->bob]);
        $this->assertSame(200, $drafts->status);
        $this->assertStringContainsString('idno-message', $drafts->body, 'the confirmation is shown there');
    }

    // The edit page of a published post gave a 404 or 410 after its delete
    public function testAPublishedPostDeletedFromItsEditPageGoesHome(): void
    {
        [$id, $edit] = $this->post('A post to take back', false);

        $response = $this->deleteFromTheEditPage($id, $edit);

        $this->assertFalse($this->exists($id));
        $this->assertSame('/', (string) parse_url((string) $response->header('Location'), PHP_URL_PATH));
    }

    // A control for a post that cannot be deleted yet, or by this member, is a dead end
    public function testTheDeleteControlIsDrawnOnlyForAStoredPostTheViewerMayEdit(): void
    {
        [$id, $edit] = $this->post('Bob wrote this', false);

        $own = $this->site()->request('GET', $edit, ['Cookie' => $this->bob]);
        $this->assertStringContainsString('idno-edit-delete', $own->body, 'the owner of a stored post is offered it');

        $compose = $this->site()->request('GET', 'status/edit?body=x', ['Cookie' => $this->bob]);
        $this->assertSame(200, $compose->status);
        $this->assertStringNotContainsString('idno-edit-delete', $compose->body, 'a new post has nothing to delete');

        $others = $this->site()->request('GET', $edit, ['Cookie' => $this->carol]);
        $this->assertStringNotContainsString('idno-edit-delete', $others->body, 'another member is not offered it');
        $this->assertStringNotContainsString('/delete/' . $id, $others->body);
    }
}
