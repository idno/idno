<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Service;

use Idno\Common\Entity;
use Idno\Core\Session;
use Idno\Core\UrlValidator;
use Idno\Entities\RemoteUser;
use Idno\Entities\User;
use IdnoPlugins\Moderation\Entities\ModerationCase;
use IdnoPlugins\Moderation\Entities\Record;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * What can be reported: a post, a comment or a member, found as the person now signed in may see it, with the saved copy a case keeps of it.
 */
#[Autoconfigure(public: true)]
final class Targets
{
    /**
     * @param Records $records Reads the plugin's stored cases and the content they are about
     * @param Session $session The session, which says whether the viewer is an administrator
     */
    public function __construct(private readonly Records $records, private readonly Session $session)
    {
    }

    /**
     * Finds the thing a report form names.
     *
     * @param string $type    'post', 'comment' or 'profile'
     * @param string $id      The id of the post, of the comment's post, or of the member
     * @param string $comment For a comment: its id (the key it is stored under, or the end of its address)
     * @return array{type: string, id: string, local: string, key: string, entity: Entity, subject: ?User, subject_id: string, subject_name: string, subject_url: string, snapshot: array<string, mixed>}|null
     *         null if there is no such thing or the viewer may not see it
     */
    public function resolve(string $type, string $id, string $comment = ''): ?array
    {
        if (!Text::isId($id)) {
            return null;
        }
        $entity = Entity::getByID($id);
        if (!($entity instanceof Entity) || $entity instanceof Record) {
            return null;
        }

        if ($type === 'profile') {
            if (!($entity instanceof User) || $entity instanceof RemoteUser) {
                return null;
            }
            if ($entity->isHiddenByBan() && !$this->viewerIsAdministrator()) {
                return null;
            }

            return $this->target('profile', $entity, '', $entity, $this->snapshotOfMember($entity));
        }

        if ($entity instanceof User || !$entity->canRead() || $entity->isModerated() || !$this->isPost($entity)) {
            return null;
        }

        if ($type === 'post') {
            $owner = $entity->getOwner();

            return $this->target('post', $entity, '', $owner instanceof User && !($owner instanceof RemoteUser) ? $owner : null, $this->snapshotOfPost($entity));
        }

        if ($type === 'comment') {
            if (!Text::isId($comment)) {
                return null;
            }
            $key = $entity->annotationKeyFor($comment);
            $annotation = $key === null ? false : $entity->getAnnotation($key);
            if ($key === null || !is_array($annotation)) {
                return null;
            }
            $local = (string) Entity::annotationIdOf($key);
            $author = null;
            if (!empty($annotation['owner_id']) && is_string($annotation['owner_id'])) {
                $author = Members::find($annotation['owner_id']);
            }
            $snapshot = $this->snapshotOfComment($entity, $local, $annotation);
            if ($author !== null) {
                // (a member's comment holds the member's id; their name and address are theirs as they are now)
                $snapshot['author_name'] = Text::clean(strip_tags((string) $author->getTitle()), 200);
                $snapshot['author_url'] = (string) $author->getDisplayURL();
            }
            $target = $this->target('comment', $entity, $local, $author, $snapshot);
            if ($author === null) {
                $target['subject_name'] = Text::clean($annotation['owner_name'] ?? '', 200);
                $target['subject_url'] = UrlValidator::httpUrl((string) ($annotation['owner_url'] ?? ''));
            }

            return $target;
        }

        return null;
    }

    /** Is this entity a post (and not a member, a file, a follower record, a moderation record...)? */
    public function isPost(mixed $entity): bool
    {
        if (!($entity instanceof Entity) || $entity instanceof User || $entity instanceof Record) {
            return false;
        }
        $kind = $entity->getActivityStreamsObjectType();

        return !empty($kind) && $kind !== 'entity';
    }

    /**
     * The hash of the reported thing as it is now; null if it no longer exists
     */
    public function currentHash(ModerationCase $case): ?string
    {
        if ($case->target_type === 'profile') {
            $user = $this->records->subjectOf($case);

            return $user !== null ? $this->snapshotOfMember($user)['hash'] : null;
        }
        $entity = $this->records->targetEntityOf($case);
        if ($entity === null) {
            return null;
        }
        if ($case->target_type === 'post') {
            return $this->snapshotOfPost($entity)['hash'];
        }
        $annotation = $entity->getAnnotation((string) $case->target_local);

        return is_array($annotation) ? $this->snapshotOfComment($entity, (string) $case->target_local, $annotation)['hash'] : null;
    }

    /** Has the reported thing changed since it was first reported? Null when it no longer exists. */
    public function editedSince(ModerationCase $case): ?bool
    {
        $now = $this->currentHash($case);
        if ($now === null) {
            return null;
        }
        $snapshot = is_array($case->snapshot) ? $case->snapshot : [];

        return $now !== ($snapshot['hash'] ?? '');
    }

    /**
     * Whether the person making the request is an administrator.
     */
    private function viewerIsAdministrator(): bool
    {
        return (bool) $this->session->isAdmin();
    }

    /**
     * Builds the description of a report's target.
     *
     * @param string $type 'post', 'comment' or 'profile'
     * @param Entity $entity The post, the comment's post, or the member
     * @param string $local For a comment: its id; empty otherwise
     * @param User|null $subject The member the report is about; null when the author is not a member of this site
     * @param array<string, mixed> $snapshot The saved copy of the target
     * @return array{type: string, id: string, local: string, key: string, entity: Entity, subject: ?User, subject_id: string, subject_name: string, subject_url: string, snapshot: array<string, mixed>} The same shape `resolve()` returns
     */
    private function target(string $type, Entity $entity, string $local, ?User $subject, array $snapshot): array
    {
        $id = (string) $entity->getID();

        return [
            'type' => $type,
            'id' => $id,
            'local' => $local,
            'key' => ModerationCase::keyFor($type, $id, $local),
            'entity' => $entity,
            'subject' => $subject,
            'subject_id' => $subject !== null ? (string) $subject->getID() : '',
            'subject_name' => $subject !== null ? Text::clean($subject->getTitle(), 200) : '',
            'subject_url' => $subject !== null ? (string) $subject->getDisplayURL() : '',
            'snapshot' => $snapshot,
        ];
    }

    /**
     * The saved copy of a post: its title (left out when it only repeats the start of the text), text, address, author, time and a hash of the title and text.
     *
     * @param Entity $entity The post
     *
     * @return array<string, mixed> The copy's values
     */
    private function snapshotOfPost(Entity $entity): array
    {
        $owner = $entity->getOwner();
        $title = Text::clean((string) $entity->getTitle(), 300);
        $text = Text::plain((string) ($entity->body ?? '') !== '' ? (string) $entity->body : (string) $entity->getDescription());
        // A post with no title of its own has the start of its text for one: don't keep that twice
        $start = (string) preg_replace('/[\s.\x{2026}]+$/u', '', $title);
        if ($start !== '' && mb_strpos($text, $start) === 0) {
            $title = '';
        }

        return [
            'title' => $title,
            'text' => $text,
            'url' => (string) $entity->getDisplayURL(),
            'author_name' => $owner ? Text::clean($owner->getTitle(), 200) : '',
            'author_url' => $owner ? (string) $owner->getDisplayURL() : '',
            'time' => (int) $entity->created,
            'hash' => sha1($title . "\n" . $text),
        ];
    }

    /**
     * The saved copy of a comment: its text, address, author, time and a hash of the text.
     *
     * @param Entity $entity The post the comment is on
     * @param string $local The comment's id
     * @param array<string, mixed> $annotation The stored comment
     * @return array<string, mixed> The copy's values
     */
    private function snapshotOfComment(Entity $entity, string $local, array $annotation): array
    {
        $text = Text::plain((string) ($annotation['content'] ?? ''));

        return [
            'title' => '',
            'text' => $text,
            'url' => $entity->getDisplayURL() . '#' . Entity::annotationAnchor($local),
            'author_name' => Text::clean($annotation['owner_name'] ?? '', 200),
            'author_url' => UrlValidator::httpUrl((string) ($annotation['owner_url'] ?? '')),
            'time' => (int) ($annotation['time'] ?? 0),
            'hash' => sha1("\n" . $text),
        ];
    }

    /**
     * The saved copy of a member's profile: the handle, description, address, time joined and a hash of the name and description.
     *
     * @param User $user The member
     *
     * @return array<string, mixed> The copy's values
     */
    private function snapshotOfMember(User $user): array
    {
        $title = Text::clean($user->getTitle(), 200);
        $text = Text::plain((string) $user->getDescription());

        return [
            'title' => '@' . $user->getHandle(),
            'text' => $text,
            'url' => (string) $user->getDisplayURL(),
            'author_name' => $title,
            'author_url' => (string) $user->getDisplayURL(),
            'time' => (int) $user->created,
            'hash' => sha1($title . "\n" . $text),
        ];
    }
}
