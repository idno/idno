<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * A reply is a status update with an address it replies to. A site upgraded from 1.9 holds replies stored as their own class
 * (`IdnoPlugins\Status\Reply`); they are listed, shown and federated as the status updates they are, and the addresses and the
 * stored home page choice that named "replies" go on listing them. The site is shared: the tests only read it.
 */
final class RepliesAsStatusUpdatesTest extends PrivateSiteTestCase
{
    protected const SHARED_SITE = true;

    private const REPLY_ID = '00000000000040008000000000000a01';
    private const NOTE_ID = '00000000000040008000000000000a02';
    private const REPLY_TEXT = 'Bob answers a post on another site.';
    private const NOTE_TEXT = 'Bob writes a plain note.';
    private const REPLY_TO = 'https://example.org/post/7';

    /**
     * Creates two members, turns on the home page types plugin, and stores one reply and one plain status update by the second member.
     */
    protected function seedSharedSite(): void
    {
        $this->registerUser('ada');
        $this->addUser('bob');
        $this->runInSite(<<<'PHP'
        $site = \Idno\Core\Idno::site();
        $site->plugins()->enable('HomepageTypes');
        $site->config()->default_feed_content = ['replies'];
        $site->config()->save();
        $bob = \Idno\Entities\User::getByHandle('bob');
        $post = static function (\Idno\Common\Entity $entity, string $id, string $when, array $fields) use ($bob): void {
            $entity->_id = $id;
            foreach ($fields as $name => $value) {
                $entity->$name = $value;
            }
            $entity->setOwner($bob);
            $entity->setAccess('PUBLIC');
            $entity->setPublishStatus('published');
            $entity->created = (int) strtotime($when . ' UTC');
            $entity->setSlugResilient((string) $fields['body']);
            if (!$entity->save(true)) {
                throw new \RuntimeException('not saved: ' . get_class($entity));
            }
        };
        $post(new \IdnoPlugins\Status\Reply(), '00000000000040008000000000000a01', '2026-02-01 12:00:00', ['body' => 'Bob answers a post on another site.', 'inreplyto' => ['https://example.org/post/7']]);
        $post(new \IdnoPlugins\Status\Status(), '00000000000040008000000000000a02', '2026-02-02 12:00:00', ['body' => 'Bob writes a plain note.']);

        return true;
        PHP);
    }

    /**
     * The path of the stored reply on the site, read from its address.
     */
    private function replyPath(): string
    {
        $path = $this->runInSite('$e = \Idno\Common\Entity::getByID(' . $this->literal(self::REPLY_ID) . '); return $e ? substr($e->getURL(), strlen(\Idno\Core\Idno::site()->config()->getURL())) : null;');
        $this->assertIsString($path, 'the stored reply is found');

        return '/' . ltrim($path, '/');
    }

    /** Catches: replies stored before the upgrade vanishing from the home page, the status updates' stream, the profile and the feeds. */
    public function testAStoredReplyIsListedAmongStatusUpdatesEverywhere(): void
    {
        foreach (['/', '/content/statusupdates', '/profile/bob', '/feed.xml', '/?_t=jsonfeed'] as $path) {
            $answer = $this->site()->request('GET', $path);
            $this->assertSame(200, $answer->status, $path);
            $this->assertStringContainsString(self::REPLY_TEXT, $answer->body, $path . ' lists the stored reply');
            $this->assertStringContainsString(self::NOTE_TEXT, $answer->body, $path . ' lists the note');
        }
    }

    /** Catches: an old `/content/replies` link, a profile's `replies` path or a site's stored choice of "replies" going empty. */
    public function testTheRepliesAddressesAndAStoredChoiceOfRepliesListStatusUpdates(): void
    {
        foreach (['/content/replies', '/profile/bob/replies', '/'] as $path) {
            $answer = $this->site()->request('GET', $path);
            $this->assertSame(200, $answer->status, $path);
            $this->assertStringContainsString(self::REPLY_TEXT, $answer->body, $path . ' lists the stored reply');
            $this->assertStringContainsString(self::NOTE_TEXT, $answer->body, $path . ' lists Bob\'s note');
        }
    }

    /** Catches: a stored reply drawn as a post of no content type (no type class on its article, nothing in its feed metadata). */
    public function testAStoredReplyReportsTheStatusUpdateContentType(): void
    {
        $path = $this->replyPath();
        $page = $this->site()->request('GET', $path);
        $this->assertSame(200, $page->status);
        $this->assertMatchesRegularExpression('~<article class="[^"]*\bidno-statusupdates\b~', $page->body, 'the reply is drawn as a status update');

        $title = $this->runInSite('return \Idno\Common\Entity::getByID(' . $this->literal(self::REPLY_ID) . ')->getContentTypeTitle();');
        $note = $this->runInSite('return \Idno\Common\Entity::getByID(' . $this->literal(self::NOTE_ID) . ')->getContentTypeTitle();');
        $this->assertNotSame('', $title);
        $this->assertSame($note, $title, 'a stored reply has the content type of a status update');
    }

    /** Catches: a stored reply sent to other servers without the address it replies to. */
    public function testAStoredReplyFederatesWithItsReplyAddress(): void
    {
        $answer = $this->site()->request('GET', $this->replyPath(), ['Accept' => 'application/activity+json']);
        $this->assertSame(200, $answer->status, $answer->body);
        $object = json_decode($answer->body, true);
        $this->assertIsArray($object);
        $this->assertSame(self::REPLY_TO, $object['inReplyTo'] ?? null);
    }
}
