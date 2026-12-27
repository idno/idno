<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use Idno\Upgrade\References\AttachedFiles;
use PHPUnit\Framework\TestCase;

/** Which stored files an upgraded post names: a photo post its image and every thumbnail, and a post of another type only its attachments. */
final class AttachedFilesTest extends TestCase
{
    // Catches: a photo's thumbnails left without their post's access rule after the upgrade, so that a members-only photo is served in a smaller size to anyone.
    public function testAPhotoPostNamesItsImageAndEveryThumbnail(): void
    {
        $image = str_repeat('1', 32);
        $large = str_repeat('2', 32);
        $small = str_repeat('3', 32);
        $old = str_repeat('4', 24);

        $photo = [
            'entity_subtype' => 'IdnoPlugins\Photo\Photo',
            'attachments' => [['_id' => $image, 'url' => 'https://example.test/file/' . $image], ['_id' => $image]],
            'thumbs_large' => ['photo.jpg' => ['id' => $large, 'url' => 'x']],
            'thumbs_small' => [['id' => $small]],
            'thumbnail_id' => $old,
            'thumbnail_medium_id' => $large,
            'thumbnail_large_url' => 'https://example.test/not-an-id',
        ];

        self::assertSame([$image, $large, $small, $old], AttachedFiles::idsOf($photo), 'each file once, the image first');
    }

    // Catches: a post of another type being marked with files it does not own, and a post without files failing.
    public function testAPostOfAnotherTypeNamesItsAttachmentsOnly(): void
    {
        $file = str_repeat('a', 32);

        self::assertSame([$file], AttachedFiles::idsOf(['entity_subtype' => 'IdnoPlugins\Status\Status', 'attachments' => [['_id' => $file]], 'thumbnail_id' => str_repeat('b', 32)]));
        self::assertSame([], AttachedFiles::idsOf(['entity_subtype' => 'IdnoPlugins\Status\Status', 'attachments' => 'none']));
        self::assertSame([], AttachedFiles::idsOf([]));
    }
}
