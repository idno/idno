<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

use AsyncAws\Core\Exception\Http\ClientException;
use AsyncAws\S3\S3Client;
use League\Flysystem\AsyncAwsS3\AsyncAwsS3Adapter;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\PathPrefixer;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;

/**
 * The Flysystem filesystem over an S3 bucket, with the two reads Flysystem has no call for (ObjectReader): a file's size and date in one request,
 * and a range of its bytes.
 */
final class S3Filesystem extends Filesystem implements ObjectReader
{
    private readonly PathPrefixer $prefixer;

    public function __construct(
        AsyncAwsS3Adapter $adapter,
        private readonly S3Client $client,
        private readonly string $bucket,
        string $prefix,
    )
    {
        parent::__construct($adapter);
        $this->prefixer = new PathPrefixer($prefix);
    }

    public function stat(string $path): ?FileAttributes
    {
        try {
            $head = $this->client->headObject(['Bucket' => $this->bucket, 'Key' => $this->prefixer->prefixPath($path)]);
            $head->resolve();
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() === 404) {
                return null;
            }

            throw UnableToRetrieveMetadata::create($path, 'stat', $e->getMessage(), $e);
        } catch (\Throwable $e) {
            throw UnableToRetrieveMetadata::create($path, 'stat', $e->getMessage(), $e);
        }

        return new FileAttributes($path, $head->getContentLength(), null, $head->getLastModified()?->getTimestamp());
    }

    public function readIfExists(string $path): ?string
    {
        try {
            return $this->client->getObject(['Bucket' => $this->bucket, 'Key' => $this->prefixer->prefixPath($path)])->getBody()->getContentAsString();
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() === 404) {
                return null;
            }

            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        } catch (\Throwable $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        }
    }

    public function readRange(string $path, int $from, ?int $to)
    {
        $range = 'bytes=' . $from . '-' . ($to === null ? '' : (string) $to);
        try {
            $object = $this->client->getObject(['Bucket' => $this->bucket, 'Key' => $this->prefixer->prefixPath($path), 'Range' => $range]);
            $body   = $object->getBody()->getContentAsResource();
            // A service that does not do ranges answers 200 with the whole object and no Content-Range: the bytes before the position are then read and
            // dropped here, so that what is returned starts at `$from` whatever the service did. A range that starts elsewhere than asked is an error.
            $given = $object->getContentRange();
            if ($given === null || $given === '') {
                $skipped = 0;
                while ($skipped < $from && !feof($body)) {
                    $piece = fread($body, min(8192, $from - $skipped));
                    if ($piece === false || $piece === '') {
                        break;
                    }
                    $skipped += strlen($piece);
                }
            } elseif (preg_match('/^bytes (\d+)-/', $given, $matches) !== 1 || (int) $matches[1] !== $from) {
                throw new \RuntimeException('The service answered another range than the one asked for.');
            }

            return $body;
        } catch (\Throwable $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        }
    }
}
