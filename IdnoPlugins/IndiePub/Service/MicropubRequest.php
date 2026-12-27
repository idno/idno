<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Service;

use Idno\Http\Page\PageContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * What a Micropub client asked for, whether it sent a form, a multipart form or a JSON document (`Content-Type: application/json` exactly): the same
 * properties by the same names, so that creating a post does not care how the client sent it. A property a JSON document holds as a list of one is read as
 * its value, as a form field is; a form field that is a list (`category[]=a&category[]=b`) stays one.
 *
 * Only the request's own form fields and, for a JSON document, its `properties` and its top-level `action` and `url` are read, and nothing is read from a
 * cookie. The files a client names by address (`photo`, `video`, `audio`) are a list of addresses however they were sent: one address as text, a list of
 * them, or (in a JSON document) photo objects with a `value`.
 */
final class MicropubRequest
{
    /**
     * Holds what a client asked for; `from()` makes one. `$page` is the request it was read from.
     *
     * @param bool        $json       the properties came from a JSON document
     * @param string      $type       the kind of post: `entry`, `note`, `checkin`, ... (the `mp-type` the client named, else `h` or the document's `type` without its `h-`)
     * @param bool        $annotation a form asked for an annotation (`h=annotation`: a like, reply or RSVP to a post of this site)
     * @param mixed       $action     what the client asked to do (`delete`, ...): null when it did not say
     * @param mixed       $url        the address of the post the action is about
     * @param list<string> $photo     the addresses of the photos, and likewise `$video` and `$audio`
     * @param array<mixed>|null $categories the tags, as a list when a client sent one tag as text
     * @param mixed       $syndication  where the post has been syndicated already: a list when there are any
     * @param array<string, mixed>|null $checkin the `checkin` property of a JSON document (an h-card)
     * @param string|null $created      the time the client gave for the post (`published`)
     */
    private function __construct(
        private readonly PageContext $page,
        public readonly bool $json,
        public readonly string $type,
        public readonly bool $annotation,
        public readonly mixed $action,
        public readonly mixed $url,
        public readonly mixed $content,
        public readonly mixed $name,
        public readonly mixed $inReplyTo,
        public readonly mixed $syndicateTo,
        public readonly mixed $syndication,
        public readonly mixed $bookmarkOf,
        public readonly mixed $likeOf,
        public readonly mixed $repostOf,
        public readonly ?array $categories,
        public readonly mixed $rsvp,
        public readonly array $photo,
        public readonly array $video,
        public readonly array $audio,
        public readonly mixed $visibility,
        public readonly ?array $checkin,
        public readonly mixed $created,
    )
    {
    }

    /**
     * Reads a Micropub request, whether it was sent as a JSON document or as a form, into the one shape the endpoint works with.
     */
    public static function from(PageContext $page): self
    {
        $request = $page->request();
        if (self::isJson($request)) {
            $document = json_decode($request->getContent(), true);

            return self::fromJson($page, is_array($document) ? $document : []);
        }

        return self::fromForm($page);
    }

    /**
     * Whether the request's media type is JSON, whatever parameter follows it (`application/json; charset=utf-8`).
     */
    public static function isJson(Request $request): bool
    {
        return strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0])) === 'application/json';
    }

    /**
     * A form field of the request (a POST field over a query field), by its name: null when the request has none; `$default` stands in for none.
     *
     * @param string $name    The name of the field
     * @param mixed  $default What to return when the request has no such field
     *
     * @return mixed The field's value as the request holds it (text or a list), else `$default`
     */
    public function field(string $name, mixed $default = null): mixed
    {
        return $this->page->requestField($name) ?? $default;
    }

    /**
     * Reads the request from a JSON document: the properties come from its `properties` and the action and address from its top level.
     *
     * @param PageContext  $page     The request
     * @param array<mixed> $document The decoded JSON body; empty when the body was not a JSON object
     */
    private static function fromJson(PageContext $page, array $document): self
    {
        $property = static function (string $name, mixed $default = null) use ($document): mixed {
            if ($document === []) {
                return null;
            }
            $properties = $document['properties'] ?? null;
            if (is_array($properties) && !empty($properties[$name])) {
                $value = $properties[$name];

                // A single value, so that it reads as the form's field does
                return is_array($value) && array_key_exists(0, $value) && count($value) === 1 ? $value[0] : $value;
            }

            return $default;
        };

        $type = !empty($document['type'][0]) && is_string($document['type'][0]) ? $document['type'][0] : 'h-entry';
        $type = str_replace('h-', '', $type);

        $content = $property('content', $property('description'));
        $visibility = $property('visibility');
        if (is_array($visibility) && array_key_exists(0, $visibility)) {
            $visibility = $visibility[0];
        }
        // Idno keeps one video and one audio file in a post: the first is used
        $video = $property('video');
        if (is_array($video) && array_key_exists(0, $video)) {
            $video = $video[0];
        }
        $audio = $property('audio');
        if (is_array($audio) && array_key_exists(0, $audio)) {
            $audio = $audio[0];
        }
        $action = $document['action'] ?? null;
        // With no content, the summary is a reasonable fallback
        if (empty($content)) {
            $content = $property('summary');
        }
        $checkin = $property('checkin');
        if ($checkin) {
            $type = 'checkin';
        }

        return self::make(
            $page,
            true,
            $type,
            false,
            $action,
            $document['url'] ?? null,
            $content,
            $property('name', $property('title')),
            $property('in-reply-to'),
            $property('mp-syndicate-to', $property('syndicate-to')),
            $property('syndication'),
            $property('bookmark-of'),
            $property('like-of'),
            $property('repost-of'),
            $property('category', $property('tags')),
            $property('rsvp'),
            $property('photo'),
            $video,
            $audio,
            $visibility,
            is_array($checkin) ? $checkin : null,
            $property('published'),
        );
    }

    /**
     * Reads the request from the form fields, taking the alternative field names some clients use (`description` for `content`, `title` for `name`).
     */
    private static function fromForm(PageContext $page): self
    {
        $field = static fn (string $name, mixed $default = null): mixed => $page->requestField($name) ?? $default;

        $kind = $field('h', 'entry');
        $kind = is_string($kind) ? $kind : '';
        $mpType = $field('mp-type');

        return self::make(
            $page,
            false,
            !empty($mpType) && is_string($mpType) ? $mpType : $kind,
            $kind === 'annotation',
            $field('action'),
            $field('url'),
            $field('content', $field('description')),
            $field('name', $field('title')),
            $field('in-reply-to'),
            $field('mp-syndicate-to', $field('syndicate-to')),
            $field('syndication'),
            $field('bookmark-of'),
            $field('like-of'),
            $field('repost-of'),
            $field('category', $field('tags')),
            $field('rsvp'),
            $field('photo'),
            $field('video'),
            $field('audio'),
            $field('visibility'),
            null,
            null,
        );
    }

    /**
     * Puts the values read from a form or a document into one request: a single syndication address or category becomes a list, the file addresses are
     * reduced to lists of text, and a `published` field of the request itself wins over the document's.
     *
     * @param PageContext $page      The request
     * @param bool        $json      Whether the values came from a JSON document
     * @param string      $type      The kind of post
     * @param bool        $annotation Whether a form asked for an annotation
     * @param mixed       $action     What the client asked to do, or null
     * @param mixed       $url        The address of the post the action is about
     * @param mixed       $content    The body of the post
     * @param mixed       $name       The title of the post
     * @param mixed       $inReplyTo  The address the post replies to
     * @param mixed       $syndicateTo Where the client asked the post to be syndicated
     * @param mixed       $syndication Where the post has been syndicated already: text, or a list
     * @param mixed       $bookmarkOf The address the post bookmarks
     * @param mixed       $likeOf     The address the post likes
     * @param mixed       $repostOf   The address the post reposts
     * @param mixed       $categories The tags: text, or a list; anything else means none
     * @param mixed       $rsvp       The answer to an invitation, for an RSVP
     * @param mixed       $photo      The photos, in any shape addresses() accepts
     * @param mixed       $video      The videos, in any shape addresses() accepts
     * @param mixed       $audio      The audio files, in any shape addresses() accepts
     * @param mixed       $visibility Who may see the post
     * @param array<string, mixed>|null $checkin The `checkin` property of a JSON document (an h-card)
     * @param mixed       $published  The time the document gave for the post
     */
    private static function make(
        PageContext $page,
        bool $json,
        string $type,
        bool $annotation,
        mixed $action,
        mixed $url,
        mixed $content,
        mixed $name,
        mixed $inReplyTo,
        mixed $syndicateTo,
        mixed $syndication,
        mixed $bookmarkOf,
        mixed $likeOf,
        mixed $repostOf,
        mixed $categories,
        mixed $rsvp,
        mixed $photo,
        mixed $video,
        mixed $audio,
        mixed $visibility,
        ?array $checkin,
        mixed $published,
    ): self
    {
        // The request's own `published` field wins over the document's property
        $created = $page->requestField('published');
        if (empty($created)) {
            $created = $published;
        }

        return new self(
            $page,
            $json,
            $type,
            $annotation,
            $action,
            $url,
            $content,
            $name,
            $inReplyTo,
            $syndicateTo,
            is_string($syndication) ? [$syndication] : $syndication,
            $bookmarkOf,
            $likeOf,
            $repostOf,
            is_string($categories) ? [$categories] : (is_array($categories) ? $categories : null),
            $rsvp,
            self::addresses($photo),
            self::addresses($video),
            self::addresses($audio),
            $visibility,
            $checkin,
            $created,
        );
    }

    /**
     * The addresses a client gave for files: one as text, a list of them, or objects with a `value` (a JSON photo with its `alt`). Anything else is none.
     *
     * @param mixed $value What the client sent for a file property
     *
     * @return list<string> The non-empty addresses, in the order given
     */
    private static function addresses(mixed $value): array
    {
        if (is_string($value) || (is_array($value) && array_key_exists('value', $value))) {
            $value = [$value];
        }
        $addresses = [];
        foreach (is_array($value) ? $value : [] as $item) {
            $item = is_array($item) ? ($item['value'] ?? null) : $item;
            if (is_string($item) && $item !== '') {
                $addresses[] = $item;
            }
        }

        return $addresses;
    }
}
