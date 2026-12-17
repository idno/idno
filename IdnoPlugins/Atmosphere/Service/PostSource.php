<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Common\Entity;
use Idno\Core\Config;
use Idno\Core\Language;
use Idno\Core\Plugins;
use Idno\Core\UrlValidator;
use IdnoPlugins\Atmosphere\Record\PostRecord;

/**
 * Reads from an entity what `PostRecord::build()`, `FeedRecord::build()` and `EpisodeRecord::episode()` need. Nothing is asked of any server here; what
 * has to be looked up is named ("reply_to", "quote_of", "thumb_url") for `PostSync` to resolve.
 *
 * A video is a kind of post only while the Video plugin is enabled: the plugin's classes are never needed to be loadable for the others.
 */
final class PostSource
{
    /** The kinds of entity that are written as records, by the class of the entity */
    private const KINDS = [
        'IdnoPlugins\Status\Status' => 'status',
        'IdnoPlugins\Video\Video'   => 'video',
        'IdnoPlugins\Media\Media'   => 'media',
    ];

    public function __construct(
        private readonly Config $config,
        private readonly Language $language,
        private readonly Plugins $plugins,
    )
    {
    }

    /**
     * @return string|null "status", "video" or "media"; null for anything that is not written as a record
     */
    public function kind(mixed $entity): ?string
    {
        foreach (self::KINDS as $class => $kind) {
            if ($entity instanceof $class) {
                // A video post is written only while the plugin that makes and draws them is on
                if ($kind === 'video' && !$this->plugins->get('Video')) {
                    return null;
                }

                return $kind;
            }
        }

        return null;
    }

    /**
     * Whether an entity is of a class that is written as a record when its kind is on (a video is, even while the Video plugin is off, though it is
     * then written as nothing). Decided by the class alone: the class's file need not be loadable, and nothing of the plugin is asked.
     */
    public function isRecordClass(mixed $entity): bool
    {
        foreach (array_keys(self::KINDS) as $class) {
            if ($entity instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null The source of the entity's record; null when it is not a kind written as a record
     */
    public function fromEntity(Entity $entity): ?array
    {
        $kind = $this->kind($entity);
        if ($kind === null) {
            return null;
        }

        // The address of the post is what the record tells other servers: they come to the page it names
        $source = [
            'kind'    => $kind,
            'url'     => (string) $entity->getURL(),
            'created' => (int) $entity->created,
            'tags'    => self::tags($entity->tags),
            'langs'   => $this->langs(),
        ];

        if ($kind === 'status') {
            $source['text'] = is_string($entity->body) ? $entity->body : '';
            $source['reply_to'] = self::addresses($entity->inreplyto);

            return $source;
        }

        $source['title'] = is_string($entity->title) ? $entity->title : '';
        $source['fallback_title'] = (string) $entity->getPublicTitle();
        $source['html'] = is_string($entity->body) ? $entity->body : '';

        if ($kind === 'media' && ($file = $this->file($entity)) !== null) {
            $source['file'] = $file;
            if (str_starts_with($file['type'], 'audio/')) {
                $source['audio'] = $file;
            }
        }

        if ($kind === 'video') {
            $source['video_url'] = (string) $entity->getVideoAddress();
            if (($video = $entity->getVideo()) !== null) {
                $source['provider'] = $video->getProvider();
                if ($video->getProvider() === 'bluesky' && $video->getDid() !== '') {
                    $source['quote_of'] = 'at://' . $video->getDid() . '/' . PostRecord::COLLECTION . '/' . $video->getId();
                }
                if ($video->getProvider() === 'youtube') {
                    // The id has been checked against the pattern of a YouTube id
                    $source['thumb_url'] = 'https://i.ytimg.com/vi/' . $video->getId() . '/hqdefault.jpg';
                }
            }
        }

        return $source;
    }

    /**
     * The file of a Media post: its address on this site, its type and its size.
     *
     * @return array{url: string, type: string, length: int}|null null when the post has no file
     */
    private function file(Entity $entity): ?array
    {
        $attachment = $entity->getAttachments()[0] ?? null;
        if (!is_array($attachment) || !is_string($attachment['url'] ?? null)) {
            return null;
        }
        $url = (string) preg_replace('/^(https?:\/\/\/)/', $this->config->getDisplayURL(), $attachment['url']);
        $url = UrlValidator::httpUrl((string) $this->config->sanitizeAttachmentURL($url));
        if ($url === '') {
            return null;
        }

        return ['url' => $url, 'type' => is_string($entity->media_type) ? $entity->media_type : '', 'length' => (int) ($attachment['length'] ?? 0)];
    }

    /**
     * The tags an entity was given, without "#".
     *
     * @return list<string>
     */
    private static function tags(mixed $tags): array
    {
        if (is_string($tags)) {
            $tags = preg_split('/[\s,]+/u', $tags, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        if (!is_array($tags)) {
            return [];
        }

        $kept = [];
        foreach ($tags as $tag) {
            if (is_string($tag) && ($tag = ltrim(trim($tag), '#＃')) !== '') {
                $kept[] = $tag;
            }
        }

        return array_values(array_unique($kept));
    }

    /**
     * The addresses a status update is a reply to.
     *
     * @return list<string>
     */
    private static function addresses(mixed $inreplyto): array
    {
        $kept = [];
        foreach ((array) $inreplyto as $address) {
            if (is_string($address) && trim($address) !== '') {
                $kept[] = trim($address);
            }
        }

        return $kept;
    }

    /**
     * The language the site is written in, if it says.
     *
     * @return list<string>
     */
    private function langs(): array
    {
        $language = $this->language->getLanguage();

        return is_string($language) && $language !== '' ? [str_replace('_', '-', $language)] : [];
    }
}
