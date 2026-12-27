<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Common\Entity;
use Idno\Core\Config;
use Idno\Core\Language;
use Idno\Core\Plugins;
use Idno\Core\UrlValidator;
use IdnoPlugins\Atmosphere\Record\FeedRecord;
use IdnoPlugins\Atmosphere\Record\PostRecord;
use IdnoPlugins\Atmosphere\Record\RichText;
use Psr\Log\LoggerInterface;

/**
 * Reads from an entity what `PostRecord::build()`, `FeedRecord::build()` and `EpisodeRecord::episode()` need. Nothing is asked of any server here; what
 * has to be looked up is named ("reply_to", "quote_of", "thumb_url") for `PostSync` to resolve.
 *
 * What an entity becomes is the entity's own to say: this class builds the source every post has (kind "document", with its address, time, tags,
 * title and body), hands it to `Entity::asAtProtoSource()`, and checks what comes back, trusting nothing about its shape. A content type answers with
 * another kind and that kind's values, or null when it is not written at all. The kinds are:
 *
 * - document: a standard.site document (`ATProtoClient::putDocument()`); the source is the generic one
 * - status: text, reply_to
 * - video: title, fallback_title, html, video_url, and optionally provider, quote_of, thumb_url
 * - media: title, fallback_title, html, file (url, type, length), and audio when the file is audio
 * - photo: title, fallback_title, html, and images: up to four of url, type, alt, and optionally file (the stored file's id) and renditions (the ids
 *   of smaller stored files of the same picture, largest first)
 * - record: a record of any lexicon, the content type's own included: collection (the NSID) and record (its fields, as the lexicon names them), and
 *   optionally refs (field => the address of a post of this site, or a strong reference: the field is written as a strong reference to that post's
 *   record) and blobs (field => the id of a picture the post holds: it is uploaded and the field is written as the blob). `RecordSync` writes it.
 *   Any collection may be named but the ones this plugin writes itself and the protocol's own (`com.atproto.*`).
 *
 * An override cannot change where the record points (url) or when the post was made (created), and what a value names is checked again here: a
 * file's address, the Bluesky post a video quotes, and the picture, which is only ever one from the fixed host of a YouTube thumbnail. A photo with no
 * picture that passes is written as a document, like any post the type has nothing better to say about.
 *
 * Only a deliberate null means "not written": it is what takes an earlier write away. An override that throws, answers with something that is not an
 * array, or answers with a kind this plugin does not know has not said anything: `isUnknown()` is true for it, nothing is written for it, and
 * nothing is removed because of it. It is logged once for the entity, with the class of the failure and nothing the failure said.
 *
 * A video is a kind of post only while the Video plugin is enabled (`kind()`): nothing here loads a class of a plugin that may not be there.
 */
final class PostSource
{
    /** The kinds that are written as records of Idno's own lexicons (and as Bluesky posts) */
    private const RECORD_KINDS = ['status', 'video', 'media', 'photo'];

    /** The kinds an entity may ask for: those, and the standard.site document every other post is */
    private const KINDS = ['document', 'status', 'video', 'media', 'photo', 'record'];

    /** The shape of a collection's name (an NSID) */
    public const COLLECTION_PATTERN = '/\A(?=.{1,317}\z)[a-zA-Z][a-zA-Z0-9-]{0,62}(?:\.[a-zA-Z0-9][a-zA-Z0-9-]{0,62}){2,}\z/';

    /** The collections this plugin writes itself: a content type cannot name one as its own */
    public const OWN_COLLECTIONS = [
        PostRecord::COLLECTION, 'site.standard.document', 'site.standard.publication',
        FeedRecord::STATUS, FeedRecord::VIDEO, FeedRecord::AUDIO, FeedRecord::PHOTO,
        'live.voxport.podcast.series', 'live.voxport.podcast.episode',
    ];

    /** The most a record a content type gives may hold, as JSON, and how many references and pictures it may name */
    private const MAX_RECORD_BYTES = 100000;
    private const MAX_NAMED = 8;

    /** The types of picture a photo may name */
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /** How many pictures a photo is written with (what Bluesky shows), and how many smaller files of one picture are kept */
    private const MAX_IMAGES = 4;
    private const MAX_RENDITIONS = 6;

    /** A picture for a video's card is fetched from this host only: the thumbnail of a YouTube video, whose id has the shape of one */
    private const THUMB_PATTERN = '#\Ahttps://i\.ytimg\.com/vi/[A-Za-z0-9_-]{11}/hqdefault\.jpg\z#';

    /** @var \WeakMap<Entity, true> the entities whose content type has been reported for answering badly */
    private \WeakMap $reported;

    /**
     * Builds the service from the settings and services it reads.
     *
     * @param Config $config the site's configuration, for the site's address and its attachment addresses
     * @param Language $language the site's language, which the record's `langs` come from
     * @param Plugins $plugins the plugins, asked whether the Video plugin is on
     * @param LoggerInterface $logger the site's logger
     */
    public function __construct(
        private readonly Config $config,
        private readonly Language $language,
        private readonly Plugins $plugins,
        private readonly LoggerInterface $logger,
    )
    {
        $this->reported = new \WeakMap();
    }

    /**
     * Whether the entity's content type has failed to say what the post becomes: it threw, or answered with something that is not a source. That is not
     * the same as saying the post is not written (null), and nothing may be taken away on the strength of it.
     */
    public function isUnknown(mixed $entity): bool
    {
        return $entity instanceof Entity && $this->answer($entity) === false;
    }

    /**
     * What the entity says it becomes, checked, whatever plugins are on: "document", "status", "video", "media" or "photo", and null for a post that is not
     * written to the member's account at all.
     */
    public function sourceKind(mixed $entity): ?string
    {
        $source = $entity instanceof Entity ? $this->source($entity) : null;

        return $source['kind'] ?? null;
    }

    /**
     * What the entity is written as, when it is written as a record at all.
     *
     * @return string|null "status", "video", "media" or "photo"; null for anything that is not written as a record (a document, a post that is not written
     *                     at all, and a video while the Video plugin is off)
     */
    public function kind(mixed $entity): ?string
    {
        $kind = $this->sourceKind($entity);
        if ($kind === null || !in_array($kind, self::RECORD_KINDS, true)) {
            return null;
        }
        // A video post is written only while the plugin that makes and draws them is on
        if ($kind === 'video' && !$this->plugins->get('Video')) {
            return null;
        }

        return $kind;
    }

    /**
     * Whether an entity is a kind that is written as a record when its kind is on (a video is, even while the Video plugin is off, though it is
     * then written as nothing). Decided by what the entity says: nothing of the plugin is asked, and no class of it is loaded.
     */
    public function isRecordKind(mixed $entity): bool
    {
        return in_array($this->sourceKind($entity), self::RECORD_KINDS, true);
    }

    /**
     * The source the entity gives for its record, when it is written as one.
     *
     * @return array<string, mixed>|null The source of the entity's record; null when it is not a kind written as a record (see `kind()`)
     */
    public function fromEntity(Entity $entity): ?array
    {
        return $this->kind($entity) !== null ? $this->source($entity) : null;
    }

    /**
     * When the entity's source will read differently although nobody saves the post (its `changes_at`, a time still to come); null when it will not.
     */
    public function changesAt(mixed $entity): ?int
    {
        $source = $entity instanceof Entity ? $this->source($entity) : null;

        return $source['changes_at'] ?? null;
    }

    /**
     * The source the entity gives, checked and in one shape; null when it is not written to the member's account: it says so, or it has not said
     * (`isUnknown()`), and either way nothing is written for it. Free of side effects: it may be asked as often as needed.
     *
     * @return array<string, mixed>|null the source: its kind, address, times, tags, languages and the values that kind needs; null when nothing is written for the entity
     */
    public function source(Entity $entity): ?array
    {
        $answer = $this->answer($entity);

        return $answer === false ? null : $answer;
    }

    /**
     * Asks the entity's content type how the post is written and checks the answer, or builds the generic document source when it gives none.
     *
     * @return array<string, mixed>|null|false false when the content type did not say
     */
    private function answer(Entity $entity): array|null|false
    {
        // The address of the post is what the record tells other servers: they come to the page it names
        $generic = [
            'kind'           => 'document',
            'url'            => (string) $entity->getURL(),
            'created'        => (int) $entity->created,
            // (the same moment as a record's `createdAt` is written)
            'created_at'     => gmdate('Y-m-d\TH:i:s.000\Z', (int) $entity->created),
            'tags'           => self::tags($entity->tags),
            'langs'          => $this->langs(),
            'title'          => is_string($entity->title) ? $entity->title : '',
            'fallback_title' => (string) $entity->getPublicTitle(),
            'html'           => is_string($entity->body) ? $entity->body : '',
        ];

        try {
            $given = $entity->asAtProtoSource($generic);
        } catch (\Throwable $e) {
            $this->report($entity, 'threw ' . $e::class);

            return false;
        }
        if ($given === null) {
            return null;
        }
        $checked = is_array($given) ? $this->checked($given, $generic) : null;
        if ($checked === null) {
            $this->report($entity, 'answered with something that is not a source');

            return false;
        }

        return $checked;
    }

    /**
     * Logs once for each entity that its content type failed to say how the post is written.
     */
    private function report(Entity $entity, string $what): void
    {
        if (isset($this->reported[$entity])) {
            return;
        }
        $this->reported[$entity] = true;
        $this->logger->warning('Atmosphere: the content type ' . $entity::class . ' ' . $what . ' when asked how a post is written; what the post has on the account is left as it is');
    }

    /**
     * What an entity gave, in the shape the builders take: the values of its kind and no others, each of the type it must be.
     *
     * @param array<string, mixed> $given what the entity's content type answered
     * @param array<string, mixed> $generic the document source made from the post's own fields, used for the values the answer leaves out
     *
     * @return array<string, mixed>|null null when what was given is not a source: no kind, or one this plugin does not know
     */
    private function checked(array $given, array $generic): ?array
    {
        $kind = $given['kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
            return null;
        }

        $source = [
            'kind'    => $kind,
            'url'     => $generic['url'],
            'created' => $generic['created'],
            'tags'    => array_key_exists('tags', $given) ? self::tags($given['tags']) : $generic['tags'],
            'langs'   => array_key_exists('langs', $given) ? self::filterLangs($given['langs']) : $generic['langs'],
        ];

        // When what the post gives will read differently with no save (a place kept from visitors for a day): the time it is to be written again
        if (is_int($given['changes_at'] ?? null) && $given['changes_at'] > time()) {
            $source['changes_at'] = $given['changes_at'];
        }

        if ($kind === 'record') {
            $record = self::record($given);

            return $record === null ? null : $source + $record;
        }

        if ($kind === 'status') {
            $source['text'] = is_string($given['text'] ?? null) ? $given['text'] : '';
            $source['reply_to'] = self::addresses($given['reply_to'] ?? []);

            return $source;
        }

        foreach (['title', 'fallback_title', 'html'] as $name) {
            $source[$name] = is_string($given[$name] ?? null) ? $given[$name] : '';
        }

        if ($kind === 'media' && ($file = $this->file($given['file'] ?? null)) !== null) {
            $source['file'] = $file;
            if (str_starts_with($file['type'], 'audio/')) {
                $source['audio'] = $file;
            }
        }

        if ($kind === 'photo') {
            $source['images'] = $this->images($given['images'] ?? null);
            // A photo with no picture that passes is still a post: it is written as the document every other post is
            if ($source['images'] === []) {
                return $generic;
            }
        }

        if ($kind === 'video') {
            $source['video_url'] = is_string($given['video_url'] ?? null) ? UrlValidator::httpUrl($given['video_url']) : '';
            if (is_string($given['provider'] ?? null) && preg_match('/\A[a-z0-9_-]{1,64}\z/', $given['provider']) === 1) {
                $source['provider'] = $given['provider'];
            }
            // The post of Bluesky's own that the video is: what PostSync asks the public API about
            if (
                is_string($given['quote_of'] ?? null)
                && preg_match(PostRecord::AT_URI_PATTERN, $given['quote_of']) === 1
                && str_contains($given['quote_of'], '/' . PostRecord::COLLECTION . '/')
            ) {
                $source['quote_of'] = $given['quote_of'];
            }
            if (is_string($given['thumb_url'] ?? null) && preg_match(self::THUMB_PATTERN, $given['thumb_url']) === 1) {
                $source['thumb_url'] = $given['thumb_url'];
            }
        }

        return $source;
    }

    /**
     * Whether a content type may name a collection as its own: any NSID but the protocol's own and the ones this plugin writes.
     */
    public static function isOpenCollection(mixed $collection): bool
    {
        return is_string($collection) && preg_match(self::COLLECTION_PATTERN, $collection) === 1
            && !str_starts_with(strtolower($collection), 'com.atproto.') && !in_array($collection, self::OWN_COLLECTIONS, true);
    }

    /**
     * The record a content type gives in full: its collection, its fields, and the fields to fill in when it is written.
     *
     * @param array<string, mixed> $given what the entity's content type answered, with its `collection` and `record`
     *
     * @return array{collection: string, record: array<string, mixed>, refs: array<string, mixed>, blobs: array<string, string>}|null null when it is
     *         not a record: no collection a content type may name, or fields that are not an object of JSON of a reasonable size
     */
    private static function record(array $given): ?array
    {
        $record = $given['record'] ?? null;
        if (!self::isOpenCollection($given['collection'] ?? null) || !is_array($record) || $record === [] || array_is_list($record)) {
            return null;
        }
        $json = json_encode($record);
        if ($json === false || strlen($json) > self::MAX_RECORD_BYTES) {
            return null;
        }
        $named = static function (mixed $fields, callable $keep): array {
            $kept = [];
            foreach (is_array($fields) ? $fields : [] as $name => $value) {
                if (is_string($name) && preg_match('/\A[a-zA-Z][a-zA-Z0-9]{0,63}\z/', $name) === 1 && $keep($value)) {
                    $kept[$name] = $value;
                }
            }

            return array_slice($kept, 0, self::MAX_NAMED, true);
        };

        return [
            'collection' => $given['collection'],
            // (as the JSON it will be sent as: what cannot be sent is not there)
            'record'     => (array) json_decode($json, true),
            'refs'       => $named($given['refs'] ?? null, static fn (mixed $ref): bool => (is_string($ref) && $ref !== '') || PostRecord::isStrongRef($ref)),
            'blobs'      => $named($given['blobs'] ?? null, self::isFileId(...)),
        ];
    }

    /**
     * The file of a Media post: its address on this site, its type and its size.
     *
     * @param mixed $file what the content type gave for the file: an array with the `url`, `type` and `length`
     * @return array{url: string, type: string, length: int}|null null when the post has no file
     */
    private function file(mixed $file): ?array
    {
        if (!is_array($file) || !is_string($file['url'] ?? null)) {
            return null;
        }
        $url = $this->address($file['url']);
        if ($url === '') {
            return null;
        }

        return [
            'url'    => $url,
            'type'   => is_string($file['type'] ?? null) ? $file['type'] : '',
            'length' => is_numeric($file['length'] ?? null) ? max(0, (int) $file['length']) : 0,
        ];
    }

    /**
     * The address of a file of this site, as a page may show it: an http or https address, or '' when it is not one.
     */
    private function address(string $address): string
    {
        $address = (string) preg_replace('/^(https?:\/\/\/)/', $this->config->getDisplayURL(), $address);

        return UrlValidator::httpUrl((string) $this->config->sanitizeAttachmentURL($address));
    }

    /**
     * The pictures of a photo: those that have an address and a type of picture, with the alt text cleaned and cut to what a record holds, at most four.
     *
     * @param mixed $given what the content type gave as the photo's pictures
     *
     * @return list<array{url: string, type: string, alt: string, file?: string, renditions?: list<string>}> the pictures that passed, each with its address, type and alt text, and the ids of its file and smaller files when it has them
     */
    private function images(mixed $given): array
    {
        $kept = [];
        foreach (is_array($given) ? $given : [] as $image) {
            if (!is_array($image) || !is_string($image['url'] ?? null) || ($url = $this->address($image['url'])) === '') {
                continue;
            }
            $type = is_string($image['type'] ?? null) ? strtolower(trim($image['type'])) : '';
            // (stored types of old uploads, which browsers and phones once sent under these names)
            if ($type === 'image/jpg' || $type === 'image/pjpeg') {
                $type = 'image/jpeg';
            }
            if (!in_array($type, self::IMAGE_TYPES, true)) {
                continue;
            }
            $entry = [
                'url'  => $url,
                'type' => $type,
                'alt'  => is_string($image['alt'] ?? null)
                    ? RichText::truncate(PostRecord::plain($image['alt']), FeedRecord::MAX_ALT_GRAPHEMES, FeedRecord::MAX_ALT_BYTES) : '',
            ];
            if (self::isFileId($image['file'] ?? null)) {
                $entry['file'] = $image['file'];
            }
            $renditions = [];
            foreach (is_array($image['renditions'] ?? null) ? $image['renditions'] : [] as $id) {
                if (self::isFileId($id) && !in_array($id, $renditions, true)) {
                    $renditions[] = $id;
                }
            }
            if ($renditions !== []) {
                $entry['renditions'] = array_slice($renditions, 0, self::MAX_RENDITIONS);
            }
            $kept[] = $entry;
        }

        return array_slice($kept, 0, self::MAX_IMAGES);
    }

    /**
     * Whether the value can be the id of a stored file: a non-empty string of at most 128 characters.
     */
    private static function isFileId(mixed $id): bool
    {
        return is_string($id) && $id !== '' && strlen($id) <= 128;
    }

    /**
     * Language tags an entity gave: the strings among them, as many as the builders keep.
     *
     * @param mixed $langs what the content type gave as language tags
     *
     * @return list<string> the tags that are well formed
     */
    private static function filterLangs(mixed $langs): array
    {
        $kept = [];
        foreach ((array) $langs as $lang) {
            if (is_string($lang) && preg_match('/\A[A-Za-z0-9-]{1,35}\z/', $lang) === 1) {
                $kept[] = $lang;
            }
        }

        return $kept;
    }

    /**
     * The tags an entity was given, without "#".
     *
     * @param mixed $tags the tags as a list, or as one string separated by spaces or commas
     *
     * @return list<string> the distinct, non-empty tags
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
     * @param mixed $inreplyto what the content type gave as the address or addresses replied to
     *
     * @return list<string> the non-empty addresses, trimmed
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
     * @return list<string> the language as a tag such as `en-US`; empty when the site names none
     */
    private function langs(): array
    {
        $language = $this->language->getLanguage();

        return is_string($language) && $language !== '' ? [str_replace('_', '-', $language)] : [];
    }
}
