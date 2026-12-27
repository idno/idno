<?php

declare(strict_types=1);

namespace Idno\Install;

use AsyncAws\S3\S3Client;
use Idno\Exceptions\ConfigurationException;
use Idno\Storage\Files\FilesCheck;
use Idno\Storage\Files\FilesystemFactory;
use Idno\Translation\Message;

/**
 * Keeping the site's uploaded files in object storage (`uploadpath = s3://<bucket>/<prefix>/`) when it is installed: what the path is, whether the
 * store can be used, and what a person who runs the installer is told when it cannot. The storage settings (`aws_*`) are boot settings, never asked
 * for by an installer and never written by it: they come from the environment the installer runs in (or, for the web installer, the environment of the
 * web server), and the site keeps reading them from config.ini or the environment afterwards.
 */
final class ObjectStorageChoice
{
    /**
     * The `s3://` upload path the boot configuration holds, in the form it is written in, or null when the files are in a folder.
     *
     * @param array<string, mixed> $boot The boot configuration, from which `uploadpath` is read
     */
    public static function bootPath(array $boot): ?string
    {
        $path = $boot['uploadpath'] ?? null;
        if (!is_string($path) || !FilesystemFactory::isS3(['uploadpath' => $path])) {
            return null;
        }
        try {
            return self::normalised($path);
        } catch (ConfigurationException) {
            return null;
        }
    }

    /**
     * `s3://<bucket>/<prefix>/`, with one closing slash.
     *
     * @throws ConfigurationException when it names no bucket
     */
    public static function normalised(string $path): string
    {
        $path = trim($path);
        if (preg_match('#\As3://([^/\s]+)(/[^\s]*)?\z#', $path, $parts) !== 1) {
            throw new ConfigurationException('The upload path names no bucket: object storage is s3://bucket/ or s3://bucket/prefix/.');
        }
        $prefix = trim($parts[2] ?? '', '/');

        return 's3://' . $parts[1] . '/' . ($prefix === '' ? '' : $prefix . '/');
    }

    /**
     * Whether the store can be used, by the settings the boot configuration holds (three requests to the service).
     *
     * @param string               $path The `s3://` upload path to check
     * @param array<string, mixed> $boot The boot configuration, which holds the `aws_*` settings the check uses
     * @param S3Client|null        $s3   A client to use instead of one built from the settings
     */
    public static function check(string $path, array $boot, ?S3Client $s3 = null): FilesCheck
    {
        return FilesCheck::of(['uploadpath' => $path] + $boot, $s3);
    }

    /**
     * What the person at the command line is told, in English: the reason, and what to change. It names no value of a setting.
     */
    public static function problem(FilesCheck $check): string
    {
        $where = ' Set the storage settings (aws_key, aws_secret, aws_region and, for a service other than AWS, aws_endpoint and aws_path_style) in the environment of this command, for example IDNO_AWS_KEY, IDNO_AWS_SECRET and IDNO_AWS_ENDPOINT, and run it again.';
        $said  = match ($check->kind) {
            FilesCheck::SETTING => 'The storage settings are wrong: ' . $check->detail,
            FilesCheck::UNREACHABLE => 'The object storage could not be reached from this server.',
            FilesCheck::CREDENTIALS => 'The object storage refused the access key, or no access key was given.',
            FilesCheck::PERMISSION => 'The object storage accepted the access key but does not let it ' . ($check->step === '' ? 'write' : $check->step) . ' files in this bucket.',
            FilesCheck::BUCKET => 'The object storage has no bucket with the name in the upload path.',
            FilesCheck::REGION => 'The bucket is in another region than the one in aws_region.',
            default => 'The object storage answered in a way Idno did not expect.',
        };

        return $said . ($check->kind === FilesCheck::PERMISSION || $check->kind === FilesCheck::OTHER ? '' : $where);
    }

    /**
     * What the web installer says (to whoever reached it: no setting, no address, no reason of the service is in it; the reason is in the log).
     */
    public static function visitorsMessage(): Message
    {
        return Message::of('Idno could not use the object storage that its settings name for the uploaded files. The reason is in the web server\'s error log; php bin/console idno:install says it on the command line.');
    }
}
