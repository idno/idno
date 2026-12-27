<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Tests;

/**
 * The mail the plugin sends, to whom, and what it holds.
 */
final class MailTest extends ModerationSiteTestCase
{
    /**
     * The mail sent to one address since the last call.
     *
     * @param string $address The recipient's address
     *
     * @return list<array<string, mixed>> The mail to that address, each as the mail catcher recorded it
     */
    private function mailTo(string $address): array
    {
        return array_values(array_filter($this->mail(), fn (array $m): bool => ($m['to'][0]['address'] ?? '') === $address));
    }

    /** The current revision of a case, which an action must send back to show what it saw. */
    private function revision(string $case): string
    {
        return (string) $this->inPlugin('return $c(\IdnoPlugins\Moderation\Service\Records::class)->load(' . $this->literal($case) . ')->revision;');
    }

    /** The administrator acts on a case, with the revision the case has now. */
    private function act(string $case, string $action): void
    {
        $this->submit('admin1', 'admin/moderation/case/' . $case, 'admin/moderation/case/' . $case . '/action', ['action' => $action, 'revision' => $this->revision($case)]);
    }

    // Catches: a reporter getting no word that the report arrived, and administrators getting no word of a new report (or the reporter's words printed unescaped in it).
    public function testTheReporterAndTheAdministratorsAreToldOfANewReport(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $post = $this->post('alice', 'A post that will be reported');
        $this->mail();

        $this->report('bob', 'post', $post, 'violence', '<b>bold</b> context');
        $mail = $this->mail();
        $toBob = array_values(array_filter($mail, fn (array $m): bool => ($m['to'][0]['address'] ?? '') === 'bob@example.com'));
        $toAdmin = array_values(array_filter($mail, fn (array $m): bool => ($m['to'][0]['address'] ?? '') === 'admin1@example.com'));
        $this->assertCount(1, $toBob);
        $this->assertCount(1, $toAdmin);
        $this->assertStringContainsString($this->baseUrl() . 'admin/moderation/case/', $toAdmin[0]['html'], 'the link is built on the configured address');
        $this->assertStringNotContainsString('<b>bold</b>', $toAdmin[0]['html'], 'the reporter\'s words are escaped');
        $this->assertStringNotContainsString('alice@example.com', $toAdmin[0]['subject']);
        $this->assertStringContainsStringIgnoringCase('urgent', $toAdmin[0]['subject'], 'a report about violence is marked urgent');
    }

    // Catches: the setting that turns off mail to administrators being ignored.
    public function testAdministratorsAreNotMailedWhenTheSettingIsOff(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $this->inPlugin('$c(\IdnoPlugins\Moderation\Service\Settings::class)->save("", false);');
        $post = $this->post('alice', 'A quiet post');
        $this->mail();

        $this->report('bob', 'post', $post, 'spam');
        $mail = $this->mail();
        $this->assertSame([], array_values(array_filter($mail, fn (array $m): bool => ($m['to'][0]['address'] ?? '') === 'admin1@example.com')));
        $this->assertNotSame([], array_values(array_filter($mail, fn (array $m): bool => ($m['to'][0]['address'] ?? '') === 'bob@example.com')), 'the reporter is still told');
    }

    // Catches: reporters told again on every later action, or told which administrator acted.
    public function testAReporterIsToldOnceWhetherActionWasTaken(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $post = $this->post('alice', 'A post that is reviewed twice');
        $this->report('bob', 'post', $post, 'spam');
        $case = (string) $this->openCase('post', $post);
        $this->mail();

        $this->act($case, 'dismiss');
        $first = $this->mailTo('bob@example.com');
        $this->assertCount(1, $first);
        $this->assertStringNotContainsStringIgnoringCase('admin1', $first[0]['text'] . $first[0]['html']);

        $this->act($case, 'reopen');
        $this->act($case, 'dismiss');
        $this->assertSame([], $this->mailTo('bob@example.com'), 'the same answer is not sent twice');
    }

    // Catches: the member whose post was removed or who was banned getting nothing, or the contact address being left out.
    public function testTheMemberIsToldOfARemovalAndOfABanWithTheContactAddress(): void
    {
        $this->member('admin1', true);
        $this->member('alice');
        $this->member('bob');
        $this->inPlugin('$c(\IdnoPlugins\Moderation\Service\Settings::class)->save("appeals@example.com", true);');
        $post = $this->post('alice', 'A post that is removed');
        $this->report('bob', 'post', $post, 'harassment');
        $case = (string) $this->openCase('post', $post);
        $this->mail();

        $this->act($case, 'remove');
        $removed = $this->mailTo('alice@example.com');
        $this->assertCount(1, $removed);
        $this->assertStringContainsString('appeals@example.com', $removed[0]['text']);

        $this->submit('admin1', 'admin/moderation/member/' . $this->idOf('alice'), 'admin/moderation/member/' . $this->idOf('alice'), ['action' => 'ban', 'notify' => '1']);
        $banned = $this->mailTo('alice@example.com');
        $this->assertCount(1, $banned);
        $this->assertStringContainsStringIgnoringCase('banned', $banned[0]['subject']);
    }
}
