<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\Entity;
use Idno\Core\Plugins;
use Idno\Entities\File;
use Idno\Entities\User;
use Idno\Portability\ImportedComment;
use Idno\Portability\ImportedPost;
use Idno\Portability\PostWriter;
use IdnoPlugins\Status\Status;
use IdnoPlugins\Text\Entry;
use Psr\Log\LoggerInterface;

/**
 * Writes posts read from an import as the articles and notes of the Text and Status plugins, saved through `Entity::save()` as the importing member's.
 * Without the Status plugin a note is written as an article with no title.
 */
final class LegacyPostWriter implements PostWriter
{
    /**
     * Takes the plugins service, to see which content plugins are on, and the logger.
     */
    public function __construct(
        private readonly Plugins $plugins,
        private readonly LoggerInterface $logger,
    )
    {
    }

    /**
     * Whether imported posts can be written at all: the Text plugin is on.
     */
    public function available(): bool
    {
        return (bool) $this->plugins->get('Text');
    }

    /**
     * Saves the imported post as the owner's and returns its record id, or null when the owner no longer exists or the save fails. A post the source marked
     * private is private to the owner, and one marked as a draft stays a draft. The files it names are attached.
     */
    public function write(ImportedPost $post, string $ownerId): ?string
    {
        // A note needs the Status plugin; without it the post is an article with no title.
        $note = $post->kind === ImportedPost::NOTE && $this->plugins->get('Status');
        $entity = $note ? new Status() : new Entry();
        if (!$note) {
            $entity->setTitle($post->title);
        }
        $entity->created = $post->created;
        $entity->body = $post->body;

        $owner = User::getByID($ownerId);
        if (!$owner instanceof User) {
            $this->logger->error('The user an import is for no longer exists.');

            return null;
        }
        $entity->setOwner($owner);
        // Public and published unless the source said otherwise: never more public than its source.
        $entity->setAccess($post->private ? $owner->getID() : 'PUBLIC');
        $entity->setPublishStatus($post->draft ? 'draft' : 'published');
        foreach ($post->fileIds as $id) {
            $file = File::getByID($id);
            if ($file) {
                $entity->attachFile($file);
            }
        }

        $id = $entity->save();

        return empty($id) ? null : (string) $entity->getID();
    }

    /**
     * Adds the imported comments to the post as replies and saves it once. Returns how many were added; none when the post is gone.
     */
    public function addComments(string $postId, array $comments): int
    {
        $entity = Entity::getByID($postId);
        if (!$entity instanceof Entity) {
            return 0;
        }
        $added = 0;
        foreach ($comments as $comment) {
            if ($entity->addAnnotation('reply', $comment->author, $comment->url, '', $comment->content, null, $comment->time, null, [], false, true)) {
                $added++;
            }
        }
        if ($added > 0) {
            $entity->save();
        }

        return $added;
    }
}
