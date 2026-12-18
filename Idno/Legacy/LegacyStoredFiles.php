<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Exceptions\TechnicalException;
use Idno\Http\Controller\File\FileCaching;
use Idno\Http\Controller\File\FileLookup;
use Idno\Http\Controller\File\FileOutcome;
use Idno\Http\Controller\File\FileStream;
use Idno\Http\Controller\File\ServedFile;
use Idno\Http\Controller\File\StoredFiles;
use Idno\Storage\Files\FileStoreException;
use League\Flysystem\FilesystemException;

/**
 * Adapts the file page to the legacy application: it looks a stored file up and decides who may be given it, and how long a cache may keep it.
 *
 * A file that carries `restricted` metadata (an export archive, an upload waiting for its import) is for administrators only, whoever has its address. It
 * fails closed: the key being there restricts, whatever it holds, and without an administrator's session the answer is a refusal, before anything of the
 * file is read or sent. A file marked `site_export` restricts the same way. An archive made by an earlier release has no mark: the one the settings
 * record is an archive, and restricted all the same (the setting is the request's own, loaded from the database, not an entity).
 *
 * On a private site (`walled_garden`) a visitor who is not signed in is given no file at all (the outcome of a missing file), before any rule below is asked.
 *
 * A file attached to an entity (`attached_entity_id`, the record's id; a file linked before records were named by id has `attached_entity`, its public id, alone) is for those
 * who may read it (to anyone else it does not exist: the outcome is the one of a missing file): the entity is loaded whether or not the viewer can see it (a lookup that respected access would
 * not find it, and the check would be skipped), and its `canRead()` decides. A file attached to a post that is not public or not published is restricted:
 * no shared cache keeps it. A file that names a post that is no record is missing to everyone but an administrator, who is given it as a restricted file. A file that
 * names no post is served as a file of no post is.
 */
final class LegacyStoredFiles implements StoredFiles
{
    /**
     * Finds the file and decides what the visitor is given: the file with how it may be cached, or the reason it is not served (missing, administrators only,
     * or the store cannot be read). The rules are above.
     */
    public function lookUp(string $id): FileLookup
    {
        // A private site gives a visitor (nobody signed in) no stored file: the files are those of the members' posts and the members' pictures, and the
        // site's own images are static files, not stored ones. The answer is the one of a file that is not there, for an archive too, so nothing tells a
        // visitor which files exist. The route stays public so that the page can answer this 404 and not the walled garden's 403. A file attached to
        // no entity (an upload that was never used) is refused the same way.
        if (!Idno::site()->config()->isPublicSite() && !Idno::site()->session()->isLoggedOn()) {
            return new FileLookup(FileOutcome::Missing);
        }

        // (an id of '0' is no id, as the legacy page took it)
        $object = false;
        if (!in_array($id, ['', '0'], true)) {
            $filesystem = Idno::site()->filesystem();
            if ($filesystem instanceof FlysystemFileSystem) {
                // (a store that cannot be read is told apart from a file that is not there: the page answers 503 to one and 404 to the other)
                try {
                    $object = $filesystem->findOneOrThrow(Idno::site()->db()->processID($id));
                } catch (FileStoreException | FilesystemException | \LogicException | TechnicalException $e) {
                    Idno::site()->logging()->error('The files could not be read for the file page: ' . $e::class . ($e->getPrevious() !== null ? ' (' . $e->getPrevious()::class . ')' : ''));

                    return new FileLookup(FileOutcome::Unavailable);
                }
            } else {
                $object = \Idno\Entities\File::getByID($id);
            }
        }
        if (empty($object)) {
            return new FileLookup(FileOutcome::Missing);
        }

        $adminOnly = is_array($object->file) && (array_key_exists('restricted', $object->file) || array_key_exists('site_export', $object->file));
        if (!$adminOnly) {
            $recorded = Idno::site()->config()->config['export_file_id'] ?? null;
            $adminOnly = is_string($recorded) && $recorded !== '' && strcasecmp($recorded, (string) ($object->file['_id'] ?? '')) === 0;
        }
        if ($adminOnly && !Idno::site()->session()->isAdmin()) {
            return new FileLookup(FileOutcome::AdministratorsOnly);
        }

        $restricted = $adminOnly;
        $attachedId = $object->file['attached_entity_id'] ?? null;
        $attached = $object->file['attached_entity'] ?? null;
        if (!empty($attachedId) || !empty($attached)) {
            // Load the entity whether or not the current user can see it: a lookup that
            // respects access would not find it, and the check below would be skipped
            $db = Idno::site()->db();
            $ignoreAccess = $db->setIgnoreAccess(true);
            try {
                if (!empty($attachedId)) {
                    $parentEntity = is_string($attachedId) ? \Idno\Common\Entity::getByID($attachedId) : false;
                } else {
                    // Stays on purpose: a file that has no `attached_entity_id` (the site was upgraded without its files, or they are not converted yet)
                    // names its post only by public id, and without this lookup it would read as attached to nothing and be served to anyone.
                    $parentEntity = is_string($attached) ? \Idno\Common\Entity::getOneFromAll(['uuid' => $attached]) : false;
                }
            } finally {
                $db->setIgnoreAccess($ignoreAccess);
            }
            if ($parentEntity) {
                if (!$parentEntity->canRead()) {
                    // (the file of a post the viewer may not read is a file that is not there: nothing tells them it exists)
                    return new FileLookup(FileOutcome::Missing);
                }
                $publishStatus = $parentEntity->getPublishStatus();
                $restricted = $adminOnly || ($parentEntity->access !== 'PUBLIC') || (!empty($publishStatus) && $publishStatus != 'published');
                // (only an administrator reads what a closed account owns: a shared cache must not keep it for visitors)
                if (!empty($parentEntity->owner) && \Idno\Core\AccountRegistry::isClosed($parentEntity->owner)) {
                    $restricted = true;
                }
            } else {
                // A file that names a post that is no record fails closed: whose it was, and whether that post was private, cannot be known, so only an
                // administrator is given it
                if (!Idno::site()->session()->isAdmin()) {
                    return new FileLookup(FileOutcome::Missing);
                }
                $restricted = true;
            }
        }

        // A site that is not public gives a visitor nothing, so what a member is given is never kept for visitors by a shared cache
        if (!Idno::site()->config()->isPublicSite()) {
            $restricted = true;
        }

        // The time the file last changed: the object's `updated`, else its `created`, else the time its stored bytes were written (a file never changes
        // under its id), else unknown
        if (!empty($object->updated)) {
            $changed = (int) $object->updated;
        } elseif (!empty($object->created)) {
            $changed = (int) $object->created;
        } else {
            $changed = $object instanceof \Idno\Legacy\FlysystemFile ? $object->lastModified : null;
        }
        $mimeType = !empty($object->file['mime_type']) ? $object->file['mime_type'] : 'application/octet-stream';
        $mimeType = (string) preg_replace('/[\r\n]+.*/s', '', (string) $mimeType);

        return new FileLookup(FileOutcome::Served, new ServedFile(
            (int) $object->getSize(),
            $mimeType,
            $changed,
            $adminOnly ? FileCaching::AdministratorsOnly : ($restricted ? FileCaching::Restricted : FileCaching::Public),
            static fn (): mixed => $object->getResource(),
            static function (int $from, int $to) use ($object): mixed {
                if (is_callable([$object, 'getRangeResource'])) {
                    return $object->getRangeResource($from, $to);
                }
                // (a file that cannot read a range is read to the position)
                $stream = $object->getResource();
                if (is_resource($stream)) {
                    FileStream::seekTo($stream, $from);
                }

                return $stream;
            },
            is_callable([$object, 'passThroughBytes']) ? static function () use ($object): void {
                $object->passThroughBytes();
            } : null
        ));
    }

    /**
     * Closes the browser's session for the rest of the request, because a file can take a long time to send.
     */
    public function releaseSession(): void
    {
        // Close the session early: the file may be a long time in the sending
        Idno::site()->session()->finishEarly();
    }
}
