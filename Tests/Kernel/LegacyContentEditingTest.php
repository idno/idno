<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\PrivateSiteTestCase;

/**
 * What the content form and delete pages ask the site (`Idno\Legacy\LegacyContentEditing`), each method against the legacy expression it wraps, on a site
 * of the test's own: Bob's status update, his stored reply and his photo, and the status form's addresses as the Status plugin registers them.
 */
final class LegacyContentEditingTest extends PrivateSiteTestCase
{
    private const SEED = <<<'PHP'
    $bob = new \Idno\Entities\User();
    $bob->handle = 'bob';
    $bob->email = 'bob@example.com';
    $bob->setTitle('Bob');
    $bob->setPassword('correct-horse-battery-9');
    $bob->save(true);
    $make = static function (\Idno\Common\Entity $entity, string $id, array $fields, string $status = 'published') use ($bob): \Idno\Common\Entity {
        $entity->_id = $id;
        foreach ($fields as $name => $value) {
            $entity->$name = $value;
        }
        $entity->setOwner($bob);
        $entity->setAccess('PUBLIC');
        $entity->setPublishStatus($status);
        $entity->created = (int) strtotime('2026-03-14 12:00:00 UTC');
        $entity->setSlugResilient((string) ($fields['title'] ?? $fields['body']));
        $entity->save(true);

        return $entity;
    };
    $note = $make(new \IdnoPlugins\Status\Status(), '00000000000040008000000000000041', ['body' => 'Bob writes a note.']);
    $draft = $make(new \IdnoPlugins\Status\Status(), '00000000000040008000000000000042', ['body' => 'Bob has not published this.'], 'draft');
    $reply = $make(new \IdnoPlugins\Status\Reply(), '00000000000040008000000000000061', ['body' => 'Bob replies.', 'inreplyto' => ['https://example.org/post/2']]);
    $photo = $make(new \IdnoPlugins\Photo\Photo(), '00000000000040008000000000000063', ['title' => 'Bob\'s photo', 'body' => 'A caption.']);
    $page = static function (?string $pattern, array $query = []): \Idno\Http\Page\PageContext {
        $request = \Symfony\Component\HttpFoundation\Request::create('/status/edit/', 'GET', $query);
        if ($pattern !== null) {
            $request->attributes->set('_idno_legacy_choice', ['class' => 'Idno\Legacy\Placeholder\ContentEdit', 'pattern' => $pattern, 'arguments' => [], 'markdown' => false, 'path' => '/status/edit/']);
        }

        return new \Idno\Http\Page\PageContext($request, new \Idno\Http\Page\SitePage('Idno\Pages\Entity\Edit', methods: ['GET', 'POST']));
    };
    $editing = new \Idno\Legacy\LegacyContentEditing();
    $status = 'IdnoPlugins\Status\ContentType';
    PHP;

    // Catches: the pages serving an address as the wrong content type, or as one when it was registered for none
    public function testTheContentTypeIsTheOneThePatternTheRouterMatchedWasRegisteredFor(): void
    {
        $answers = $this->runInSite(self::SEED . <<<'PHP'
        $routes = \Idno\Core\Idno::site()->routes();
        $keys = [];
        foreach ($routes as $key => $handler) {
            if (in_array(ltrim((string) $handler, '\\'), ['Idno\Legacy\Placeholder\ContentEdit', 'Idno\Legacy\Placeholder\ContentDelete'], true) && str_contains((string) $key, 'status')) {
                $keys[] = (string) $key;
            }
        }

        return [
            'status' => array_map(static fn (string $key): ?string => $editing->contentTypeFor($page($key)), $keys),
            'legacy' => array_map(static fn (string $key): ?string => $routes->contentTypeForPattern($key), $keys),
            'other' => $editing->contentTypeFor($page('/profile/([^\/]+)/?')),
            'none' => $editing->contentTypeFor($page(null)),
        ];
        PHP);

        $this->assertCount(3, $answers['status'], 'the three status addresses the Status plugin registers: its form, the form of a stored one and its delete');
        $this->assertSame(array_fill(0, 3, 'IdnoPlugins\Status\ContentType'), $answers['status']);
        $this->assertSame($answers['legacy'], $answers['status']);
        $this->assertNull($answers['other']);
        $this->assertNull($answers['none']);
    }

    // Catches: the form drawn for the wrong post, template or title, or a post of one type served at another type's addresses
    public function testWhatThePagesAskAboutAContentTypeAndAPost(): void
    {
        $answers = $this->runInSite(self::SEED . <<<'PHP'
        $type = \Idno\Common\ContentType::getContentTypeObjectFromClass('IdnoPlugins\Status\Status');
        $new = $editing->newPost($status, $page(null));
        $vars = $editing->formVariables($status, $note, $page(null, ['url' => 'https://example.org/answered', 'body' => 'Bob starts']));
        $legacy = \Idno\Common\Entity::getByID('00000000000040008000000000000041');

        return [
            'new' => [get_class($new), get_class($type->createEntity()), $new->getID()],
            'post' => [$editing->post('00000000000040008000000000000041')?->getUUID(), $legacy->getUUID(), $editing->post('no-such-post')],
            'canRead' => [$editing->canRead($note), (bool) $note->canRead()],
            'canEdit' => [$editing->canEdit($note), (bool) $note->canEdit()],
            'ofType' => [$editing->isOfType($note, $status), $editing->isOfType($reply, $status), $editing->isOfType($photo, $status)],
            'owner' => [$editing->owner($note)?->getUUID(), $note->getOwner()->getUUID()],
            'template' => $editing->formTemplate($status),
            'title' => [$editing->formTitle($status, $new), $type->formTitle($new), $editing->formTitle($status, $note), $type->formTitle($note)],
            'vars' => [$vars['object'] === $note, $vars['url'], $vars['body'], $vars['tags']],
            'wrapper' => [$editing->drawsInEditWrapper($status), $type->drawsFormInEditWrapper()],
            'draft' => [$editing->isDraft($note), $editing->isDraft($draft), $draft->getPublishStatus()],
            'displayUrl' => [$editing->displayUrl($note), $note->getDisplayURL()],
            'own' => [$editing->ownAddresses($note), [$note->getURL(), $note->getEditURL(), $note->getDeleteURL(), $note->getUUID()]],
            'title-of-post' => [$editing->title($note), $note->getTitle()],
        ];
        PHP);

        $this->assertSame(['IdnoPlugins\Status\Status', 'IdnoPlugins\Status\Status', null], $answers['new'], 'a new post of the content type, not stored');
        $this->assertSame($answers['post'][1], $answers['post'][0]);
        $this->assertNull($answers['post'][2]);
        foreach (['canRead', 'canEdit', 'owner', 'wrapper', 'displayUrl', 'own', 'title-of-post'] as $name) {
            $this->assertSame($answers[$name][1], $answers[$name][0], $name);
        }
        $this->assertSame([true, true, false], $answers['ofType'], 'a status update and a stored reply are the status type\'s; a photo is not');
        $this->assertSame('entity/Status/edit', $answers['template']);
        $this->assertSame([$answers['title'][1], $answers['title'][1], $answers['title'][3], $answers['title'][3]], $answers['title']);
        $this->assertNotSame($answers['title'][0], $answers['title'][2], 'a new post\'s form and a stored one\'s have their own titles');
        $this->assertSame([true, 'https://example.org/answered', 'Bob starts', null], $answers['vars'], 'a field the request has not is null, as the legacy page read it');
        $this->assertSame([false, true, 'draft'], $answers['draft']);
    }

    // Catches: a delete that says it deleted a post it did not, or one that leaves it
    public function testADeleteDeletesThePost(): void
    {
        $answers = $this->runInSite(self::SEED . <<<'PHP'
        \Idno\Core\Idno::site()->session()->logUserOn(\Idno\Entities\User::getByHandle('bob'));
        $deleted = $editing->delete($note);

        return [$deleted, \Idno\Common\Entity::getByID('00000000000040008000000000000041') ? 'there' : 'gone'];
        PHP);

        $this->assertSame([true, 'gone'], $answers);
    }

    // Catches: a file being taken off a post through an id that is another post's, and a removal that is not kept when the post is saved
    public function testAnAttachmentIsRemovedOnlyIfItIsOneOfThePostsOwnAndTheSaveKeepsIt(): void
    {
        $answers = $this->runInSite(self::SEED . <<<'PHP'
        \Idno\Core\Idno::site()->session()->logUserOn(\Idno\Entities\User::getByHandle('bob'));
        $photo->attachments = [['_id' => '00000000000040008000000000000013', 'filename' => 'one.jpg'], ['_id' => '00000000000040008000000000000014', 'filename' => 'two.jpg']];
        $photo->save(true);
        $strange = $editing->deleteAttachment($photo, '00000000000040008000000000000099');
        $own = $editing->deleteAttachment($photo, '00000000000040008000000000000013');
        $saved = $editing->save($photo);
        $stored = \Idno\Common\Entity::getByID('00000000000040008000000000000063');

        return [$strange, $own, $saved, array_column($stored->getAttachments(), '_id')];
        PHP);

        $this->assertSame([false, true, true, ['00000000000040008000000000000014']], $answers);
    }
}
