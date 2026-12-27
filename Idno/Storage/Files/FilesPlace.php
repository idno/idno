<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

/**
 * Where a file store is, as a value that can be compared: a local directory (its real path, followed through links, so that two names for
 * one directory are one place) or a bucket and prefix on one object-storage service (`aws_endpoint`, empty for AWS itself). It is read from the
 * same settings `FilesystemFactory` reads and holds no credential, so it can be printed.
 */
final class FilesPlace
{
    /**
     * @param bool   $objectStorage True for a bucket on an object-storage service, false for a local directory
     * @param string $service       The service address of object storage; empty for AWS itself and for a directory
     * @param string $bucket        The bucket name; empty for a directory
     * @param string $path          The prefix inside the bucket, or the directory's real path
     */
    private function __construct(
        private readonly bool $objectStorage,
        private readonly string $service,
        private readonly string $bucket,
        private readonly string $path,
    )
    {
    }

    /**
     * The place the boot settings name: a bucket for an `s3://` upload path, else a local directory.
     *
     * @param array<string, mixed> $config the boot settings (`uploadpath`, and `aws_endpoint` for object storage)
     */
    public static function fromConfig(array $config): self
    {
        $uploadPath = is_string($config['uploadpath'] ?? null) ? trim($config['uploadpath']) : '';
        if (str_starts_with($uploadPath, 's3://')) {
            $location = substr($uploadPath, strlen('s3://'));
            $slash    = strpos($location, '/');
            $endpoint = is_string($config['aws_endpoint'] ?? null) ? strtolower(rtrim(trim($config['aws_endpoint']), '/')) : '';

            return new self(true, $endpoint, $slash === false ? $location : substr($location, 0, $slash), $slash === false ? '' : trim(substr($location, $slash), '/'));
        }

        return new self(false, '', '', self::resolved(rtrim($uploadPath, '/')));
    }

    /**
     * Whether the place is a bucket on an object-storage service, not a local directory.
     */
    public function isObjectStorage(): bool
    {
        return $this->objectStorage;
    }

    /**
     * Whether both are exactly the same place. Use overlaps() to ask whether one lies inside the other.
     */
    public function sameAs(self $other): bool
    {
        return $this->objectStorage === $other->objectStorage && $this->service === $other->service && $this->bucket === $other->bucket && $this->path === $other->path;
    }

    /**
     * Whether one place is inside the other (or they are the same): a copy from one into the other would read what it writes.
     */
    public function overlaps(self $other): bool
    {
        if ($this->objectStorage !== $other->objectStorage || $this->service !== $other->service || $this->bucket !== $other->bucket) {
            return false;
        }
        $mine   = $this->key();
        $theirs = $other->key();

        return str_starts_with($mine, $theirs) || str_starts_with($theirs, $mine);
    }

    /**
     * What a person is told: `s3://bucket/prefix/` or the directory, with a closing slash. No credential is in it.
     */
    public function describe(): string
    {
        if ($this->objectStorage) {
            return 's3://' . $this->bucket . '/' . ($this->path === '' ? '' : $this->path . '/');
        }

        return rtrim($this->path, '/') . '/';
    }

    /** The service address of object storage (empty for AWS itself, and for a directory). */
    public function service(): string
    {
        return $this->service;
    }

    /**
     * The path inside the service or the disk as a prefix that ends in a slash, so that one is a prefix of another only when it holds it; empty at the root.
     */
    private function key(): string
    {
        return $this->path === '' ? '' : rtrim($this->path, '/') . '/';
    }

    /**
     * The real path of a directory that may not exist yet: the nearest part that exists is resolved (links followed), and the rest is
     * written after it without `.` and `..`.
     */
    private static function resolved(string $path): string
    {
        $rest = [];
        $head = $path;
        while ($head !== '' && $head !== '/' && ($real = realpath($head)) === false) {
            array_unshift($rest, basename($head));
            $next = dirname($head);
            if ($next === $head) {
                break;
            }
            $head = $next;
        }
        $base  = $head === '' ? '' : (realpath($head) !== false ? (string) realpath($head) : $head);
        $parts = $base === '' || $base === '/' ? [] : explode('/', trim($base, '/'));
        foreach ($rest as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }

        return '/' . implode('/', $parts);
    }
}
