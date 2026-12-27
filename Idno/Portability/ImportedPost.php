<?php

declare(strict_types=1);

namespace Idno\Portability;

/**
 * A post as an importer read it. A value object, not a service.
 */
final class ImportedPost
{
    public const ARTICLE = 'article';

    public const NOTE = 'note';

    /**
     * Holds one post read from another site's export: its kind, title, body, publication time, state and the stored files its body shows.
     *
     * @param self::ARTICLE|self::NOTE $kind    an article has a title; a note does not
     * @param int                      $created the time it was published, as a Unix timestamp
     * @param bool                     $draft   true when the source had not published it
     * @param bool                     $private true when the source showed it only to its author
     * @param list<string>             $fileIds the stored files its body shows, which belong to the post
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $title,
        public readonly string $body,
        public readonly int $created,
        public readonly bool $draft = false,
        public readonly bool $private = false,
        public readonly array $fileIds = [],
    )
    {
    }
}
