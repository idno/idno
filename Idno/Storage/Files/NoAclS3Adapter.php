<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

use League\Flysystem\AsyncAwsS3\AsyncAwsS3Adapter;
use League\Flysystem\FileAttributes;
use League\Flysystem\Visibility;

/**
 * The S3 adapter for a bucket whose objects have no ACLs (see NoAclS3Client): their visibility is the bucket's,
 * so asking for it answers private and changing it does nothing, instead of a request the service refuses.
 */
final class NoAclS3Adapter extends AsyncAwsS3Adapter
{
    /**
     * Does nothing: the bucket decides who can read an object.
     */
    public function setVisibility(string $path, string $visibility): void
    {
    }

    /**
     * Always private, because a bucket without ACLs cannot say otherwise.
     */
    public function visibility(string $path): FileAttributes
    {
        return new FileAttributes($path, null, Visibility::PRIVATE);
    }
}
