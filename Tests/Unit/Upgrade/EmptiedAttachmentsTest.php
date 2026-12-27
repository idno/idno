<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use Idno\Upgrade\References\EmptiedAttachments;
use PHPUnit\Framework\TestCase;

/**
 * Finding the photo posts of 1.x whose picture was lost, and the file that was the picture: the one the post's process made just before its
 * first thumbnail.
 */
final class EmptiedAttachmentsTest extends TestCase
{
    private const PHOTO = 'IdnoPlugins\Photo\Photo';

    // The ids of one real upload: the picture, its two thumbnails and the post, made in one second by one process
    private const PICTURE = '580623e2bed7de835208c646';
    private const MEDIUM = '580623e2bed7de835208c648';
    private const SMALL = '580623e2bed7de835208c64a';
    private const POST = '580623e2bed7de835208c64c';

    /**
     * A photo post as 1.x left it when its picture was lost: one empty attachment and the thumbnails' ids.
     *
     * @return array<string, mixed> the stored record
     */
    private function emptiedPost(): array
    {
        return [
            '_id' => self::POST,
            'entity_subtype' => self::PHOTO,
            'attachments' => [[]],
            'thumbnail_medium' => 'http://example.test/file/' . self::MEDIUM . '/thumb.jpg',
            'thumbnail_medium_id' => self::MEDIUM,
            'thumbnail_small_id' => self::SMALL,
        ];
    }

    // Catches: the repair rewriting a photo post that still has its picture (or a post of another kind), which would swap a working picture for another file.
    public function testOnlyAPhotoPostWhoseOneAttachmentNamesNoFileIsEmptied(): void
    {
        self::assertTrue(EmptiedAttachments::isEmptied($this->emptiedPost()));

        $working = ['attachments' => [['_id' => self::PICTURE, 'url' => 'http://example.test/file/' . self::PICTURE]]] + $this->emptiedPost();
        self::assertFalse(EmptiedAttachments::isEmptied($working), 'a post with its picture');
        self::assertFalse(EmptiedAttachments::isEmptied(['attachments' => [['url' => 'https://elsewhere.test/a.jpg']]] + $this->emptiedPost()), 'a picture kept on another site');
        self::assertFalse(EmptiedAttachments::isEmptied(['attachments' => []] + $this->emptiedPost()), 'a post with no attachment at all');
        self::assertFalse(EmptiedAttachments::isEmptied(['attachments' => [[], []]] + $this->emptiedPost()), 'two entries: which picture is which cannot be told');
        self::assertFalse(EmptiedAttachments::isEmptied(['entity_subtype' => 'IdnoPlugins\Media\Media'] + $this->emptiedPost()), 'another kind of post');
    }

    // Catches: an old photo post staying without its picture after the repair, although the picture uploaded just before its thumbnails is still in the store.
    public function testAPostGetsTheNearestFileItsProcessMadeBeforeItsFirstThumbnail(): void
    {
        $anchor = EmptiedAttachments::anchor($this->emptiedPost());
        self::assertSame(['id' => self::MEDIUM, 'kind' => EmptiedAttachments::THUMBNAIL], $anchor, 'the earliest thumbnail, not the small one');

        $earlierUpload = '580623e1bed7de835208c640';
        self::assertSame(self::PICTURE, EmptiedAttachments::pick($anchor, [$earlierUpload, self::PICTURE]), 'the nearest before the thumbnail');
    }

    // Catches: a post given another member's picture, because that picture was uploaded in the same seconds by another request, or long before.
    public function testAFileOfAnotherProcessOrAnotherTimeIsNotThePicture(): void
    {
        $anchor = EmptiedAttachments::anchor($this->emptiedPost());
        $otherProcess = '580623e2aaaaaaaaaa08c647';
        $tooEarly = '580623dfbed7de835208c600';
        $after = '580623e2bed7de835208c649';

        self::assertNull(EmptiedAttachments::pick($anchor, [$otherProcess, $tooEarly, $after, self::MEDIUM, 'not-an-id']));
    }

    // Catches: a post with no thumbnail left without its picture, or given one of two pictures uploaded in the same seconds (a guess).
    public function testAPostWithNoThumbnailGetsTheOnlyFileMadeJustBeforeIt(): void
    {
        $post = ['_id' => self::POST, 'entity_subtype' => self::PHOTO, 'attachments' => [[]], 'thumbnail' => 'http://example.test/gone.jpg'];
        $anchor = EmptiedAttachments::anchor($post);
        self::assertSame(['id' => self::POST, 'kind' => EmptiedAttachments::POST], $anchor);

        self::assertSame(self::PICTURE, EmptiedAttachments::pick($anchor, [self::PICTURE]));
        self::assertNull(EmptiedAttachments::pick($anchor, [self::PICTURE, '580623e0cccccccccc000001']), 'two files: neither is given');
        self::assertNull(EmptiedAttachments::anchor(['_id' => 'a-slug-not-an-id'] + $post), 'nothing tells when the picture was uploaded');
    }

    // Catches: a post given a file that another record uses (a profile picture, a thumbnail named inside an address), so that one file shows in two places.
    public function testEveryFileARecordNamesIsFoundWhereverItIsWritten(): void
    {
        $record = [
            '_id' => self::POST,
            'icon' => 'http://example.test/file/' . self::PICTURE . '/me.jpg',
            'thumbs_large' => ['a.jpg' => ['id' => strtoupper(self::MEDIUM)]],
            'annotations' => ['like' => [['owner_image' => 'https://example.test/file/' . self::SMALL]]],
            'md5' => '3a9a40c52c7d7314e634387c049899fa',
        ];

        $named = EmptiedAttachments::idsNamedIn($record);
        sort($named);
        self::assertSame([self::PICTURE, self::MEDIUM, self::SMALL, self::POST], $named, 'each id once, in small letters; a longer run of hex digits is no id');
    }
}
