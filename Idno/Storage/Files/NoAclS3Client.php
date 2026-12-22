<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

use AsyncAws\S3\Input\CopyObjectRequest;
use AsyncAws\S3\Input\PutObjectRequest;
use AsyncAws\S3\Result\CopyObjectOutput;
use AsyncAws\S3\Result\PutObjectOutput;
use AsyncAws\S3\S3Client;

/**
 * An S3 client that never sends an ACL with an upload or a copy. The Flysystem adapter puts `ACL: private` on
 * every write; a bucket that has ACLs disabled (the default for an AWS bucket created since 2023) refuses
 * that header, and so do some S3-compatible services. A file the site stores is private to the bucket either
 * way; it is never served from the bucket, only through the site's file page.
 */
final class NoAclS3Client extends S3Client
{
    /**
     * @param array<string, mixed>|PutObjectRequest $input
     */
    public function putObject($input): PutObjectOutput
    {
        $request = PutObjectRequest::create($input);
        $request->setAcl(null);

        return parent::putObject($request);
    }

    /**
     * @param array<string, mixed>|CopyObjectRequest $input
     */
    public function copyObject($input): CopyObjectOutput
    {
        $request = CopyObjectRequest::create($input);
        $request->setAcl(null);

        return parent::copyObject($request);
    }
}
