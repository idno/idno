<?php

declare(strict_types=1);

namespace Idno\Portability;

use Idno\Common\Entity;
use Idno\Config\BootConfig;
use Idno\Http\Client\BoundedBody;
use Idno\Storage\CollectionDump;
use Idno\Storage\Criteria;
use Idno\Storage\RecordIndex;
use Idno\Storage\EntityRepository;
use Idno\Storage\Files\FileStore;
use Idno\Storage\RecordStore;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The administrator's complete, restorable copy of the site, as one zip archive:
 *
 *   idno.json          the site's address, title and version (an archive made earlier calls it known.json)
 *   config.json        the stored settings, with every secret removed (never the boot configuration)
 *   entities.json      every entity as JSON, in one list that ends with an empty object
 *   json/<id>.json     each entity's JSON, with its access and publish status
 *   html/<id>.html     each entity as the site draws it
 *   exported_data.sql  the stored records, as they are: the file a restore is made from
 *   files/readable/<id>.<ext>                       every file in the site's file store
 *   files/uploads/<host>/<a>/<b>/<c>/<d>/<id>.file  every file in the site's file store, in the layout of the upload directory
 *                                                   (and its metadata in the .data file beside it)
 *
 * "Every file" is the store itself, listed after the entities: the files that posts attach, a photo's thumbnails, members' profile
 * pictures, uploads no post holds (the Micropub media endpoint's) and the files plugins keep, so that no record in the dump names a file
 * that is not in the archive. Archives the site made earlier and the files of an import in progress are not files of the site and
 * are left out.
 *
 * The records include every account's password hash and the ActivityPub private keys: without them the
 * users and the site's identity cannot be restored. So the archive is stored in the file store with
 * metadata that restricts it to administrators (the file page honours it), and must be kept as carefully
 * as a database backup.
 *
 * Nothing is read whole: the entities are read a few at a time and written to files of a working directory
 * as they come, the attached files are copied as streams, and the zip is built from those files. The
 * working directory is made private (mode 0700, an unpredictable name) and removed again whether the
 * export worked or not.
 */
final class ArchiveExporter
{
    /** The metadata the stored archive carries: the file page serves a file with it to administrators only. */
    public const RESTRICTED_TO = 'admin';

    /** The metadata key that says when an archive was made (the time it was stored, as seconds). */
    public const MADE_AT = 'portability_archive';

    /** How many entities are read at a time. */
    private const BATCH = 10;

    /**
     * Settings that describe the server the site runs on (its database, paths, sessions, outbound proxy) and not
     * the site. They belong to the configuration file or the environment, and `config.json` never holds them,
     * whether or not the boot configuration defines them now: `Config::save()` can leave a copy of some in the
     * stored record.
     */
    public const SERVER_SETTINGS = [
        'database', 'dbname', 'dbuser', 'dbpass', 'dbhost', 'dbport', 'dbstring', 'dbauthsrc',
        'path', 'url', 'host', 'feed', 'uploadpath', 'upload_tmp_dir',
        'session_path', 'session_hash_function', 'sessions_database', 'sessions_storage',
        'cookie_jar', 'proxy_string', 'proxy_type', 'disable_ssl_verify', 'http_allow_private',
        'antiplugins', 'alwaysplugins', 'prerequisiteplugins', 'bypass_fulltext_search',
        'external_plugin_path', 'directloadplugins', 'trusted_proxies', 'previous_addresses',
        'aws_key', 'aws_secret', 'aws_region', 'aws_bucket', 'aws_endpoint', 'aws_path_style', 'aws_acl',
    ];

    /**
     * Keeps the stores, the site's facts, the HTTP clients (the plain one and the closure that gives the remote-safe one), the boot configuration and the logger.
     */
    public function __construct(
        private readonly EntityRepository $entities,
        private readonly FileStore $files,
        private readonly RecordStore $records,
        private readonly CollectionDump $dump,
        private readonly SiteFacts $site,
        private readonly HttpClientInterface $client,
        private readonly \Closure $remoteClient,
        private readonly BootConfig $boot,
        private readonly LoggerInterface $logger,
        private readonly ?\Closure $zipAvailable = null,
    )
    {
    }

    /**
     * Whether the PHP zip extension is there: the archive cannot be made without it.
     */
    public function zipAvailable(): bool
    {
        return $this->zipAvailable !== null ? (bool) ($this->zipAvailable)() : class_exists(\ZipArchive::class);
    }

    /**
     * Makes the archive and stores it.
     *
     * @param ExportReport|null $report told what could not be rendered
     *
     * @return string the id of the stored file
     *
     * @throws \RuntimeException when the user is not an administrator or the archive cannot be made or stored
     */
    public function export(string $requestedById, ?ExportReport $report = null): string
    {
        if (!$this->site->isAdministrator($requestedById)) {
            throw new \RuntimeException('Only an administrator can export the site.');
        }
        $work = $this->makeDirectory($this->site->temporaryDirectory(), 'idno-export-');
        $this->exportedFor = $requestedById;
        try {
            $folder = $this->buildFolder($work, $report ?? new ExportReport());
            $filename = $this->archiveName();
            $zip = $work . '/' . $filename;
            $this->zip($folder, $zip);

            $stream = fopen($zip, 'rb');
            if ($stream === false) {
                throw new \RuntimeException('The archive cannot be read.');
            }
            try {
                return $this->files->store($stream, [
                    'filename' => $filename,
                    'mime_type' => 'application/zip',
                    'restricted' => self::RESTRICTED_TO,
                    'purpose' => 'export',
                    self::MADE_AT => time(),
                ]);
            } finally {
                fclose($stream);
            }
        } finally {
            $this->exportedFor = null;
            self::removeTree($work);
        }
    }

    /// The administrator an archive is being made for on the site's pages; null for the archive the operator makes at the command line, which holds every record
    private ?string $exportedFor = null;

    /**
     * Whether a record is left out of the archive being made: a kind of record that some administrators must not find in theirs
     * (see ExportRestricted: the moderation records about the administrator) is, for the administrator it is hidden from.
     *
     * @param array<string, mixed> $record The stored record of the entity, as the record store holds it (its `entity_subtype` names the class)
     */
    private function isHiddenFromExporter(array $record): bool
    {
        $class = $record['entity_subtype'] ?? null;
        if ($this->exportedFor === null || !is_string($class) || !is_subclass_of($class, ExportRestricted::class)) {
            return false;
        }
        $entity = $this->entities->hydrate($record);

        return $entity instanceof ExportRestricted && $entity->isHiddenFromExportBy($this->exportedFor);
    }

    /**
     * Writes the archive's contents to a new folder (named by 32 hex digits) in $parent, or in the
     * temporary directory.
     *
     * @return string|false the folder, or false (and a log line) when it could not be made; what was
     *                      written is then removed
     */
    public function exportToFolder(?string $parent = null, ?ExportReport $report = null): string|false
    {
        $parent = rtrim($parent ?? $this->site->temporaryDirectory(), '/\\ ');
        try {
            return $this->buildFolder($parent, $report ?? new ExportReport());
        } catch (\Throwable $e) {
            $this->logger->error('The export folder could not be made: ' . $e::class);

            return false;
        }
    }

    /**
     * Builds the zip archive of an export folder at $zipPath, replacing a file already there.
     *
     * @throws \RuntimeException
     */
    public function zip(string $folder, string $zipPath): void
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('The PHP zip extension is needed to make the archive.');
        }
        $folder = rtrim($folder, '/\\ ');
        if (!is_dir($folder) || !(is_file($folder . '/idno.json') || is_file($folder . '/known.json'))) {
            throw new \RuntimeException('That is not an export folder.');
        }
        if (file_exists($zipPath) && !@unlink($zipPath)) {
            throw new \RuntimeException('The old archive cannot be replaced.');
        }

        $archive = new \ZipArchive();
        if ($archive->open($zipPath, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new \RuntimeException('The archive cannot be made.');
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $path => $info) {
            $name = substr((string) $path, strlen($folder) + 1);
            if ($info->isDir()) {
                $archive->addEmptyDir($name);
            } else {
                $archive->addFile((string) $path, $name);
            }
        }
        // The files are read as the archive is closed, one at a time.
        if (!$archive->close()) {
            @unlink($zipPath);
            throw new \RuntimeException('The archive cannot be written.');
        }
        @chmod($zipPath, 0600);
    }

    /** The archive's file name: the host, with dots as underscores. */
    public function archiveName(): string
    {
        $name = str_replace('.', '_', $this->site->host());

        return ($name === '' ? 'export' : $name) . '.zip';
    }

    /**
     * Writes the whole archive into a new working folder under $parent (site details, settings, entities, stored files, records) and returns its path. A failure removes the folder.
     */
    private function buildFolder(string $parent, ExportReport $report): string
    {
        $folder = $this->makeDirectory($parent, '');
        try {
            $this->site->prepareToDraw();
            foreach (['json', 'html', 'files', 'files/readable', 'files/uploads'] as $directory) {
                $this->makeDirectory($folder . '/' . $directory, null);
            }

            $this->write($folder . '/idno.json', json_encode([
                'url' => $this->site->url(),
                'title' => $this->site->title(),
                // Version information, in case the export format changes
                'version' => $this->site->version(),
                'build' => $this->site->build(),
            ], JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));

            // The stored settings, never the boot configuration (database password, site secret, cloud keys),
            // and none of the values that look like secrets.
            // Settings the boot configuration defines (and Config::save() copied into the stored ones) are not
            // the stored settings' own: dropped, whatever they are.
            $stored = array_diff_key($this->records->findLatest('config') ?? [], $this->boot->all(), array_flip(self::SERVER_SETTINGS));
            $this->write($folder . '/config.json', json_encode(['config' => SettingsRedactor::redact($stored, null)], JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE));

            $copied = $this->writeEntities($folder, $report);
            $this->writeStoredFiles($folder, $copied, $report);
            $this->writeRecords($folder);

            return $folder;
        } catch (\Throwable $e) {
            self::removeTree($folder);

            throw $e;
        }
    }

    /**
     * Writes `entities.json` and, for each entity, its JSON and HTML files and the files it attaches; an entity that fails is counted in the report and skipped.
     *
     * @return array<string, string> the ids of the files copied for the entities, with the path of the copy
     */
    private function writeEntities(string $folder, ExportReport $report): array
    {
        $list = fopen($folder . '/entities.json', 'wb');
        if ($list === false) {
            throw new \RuntimeException('entities.json cannot be written.');
        }
        @chmod($folder . '/entities.json', 0600);
        $copied = [];
        try {
            fwrite($list, '[');
            // Paged by keyset on the store's own order (created, then id, newest first), not by offset: a post
            // published or deleted meanwhile neither repeats nor skips one, and a late page costs what the first did.
            $after = null;
            while (true) {
                $records = $this->nextRecords($after);
                if ($records === []) {
                    break;
                }
                foreach ($records as $record) {
                    if ($this->isHiddenFromExporter($record)) {
                        continue;
                    }
                    $entity = $this->entities->hydrate($record);
                    if ($entity === null) {
                        continue;
                    }
                    try {
                        $this->writeEntity($folder, $entity, $list, $copied, $report);
                    } catch (\Throwable $e) {
                        // One entity must not end the export: it is still in the records of exported_data.sql.
                        $report->unrendered++;
                        $this->logger->warning('An entity could not be exported as JSON (' . $e::class . '): ' . self::printable((string) ($record['uuid'] ?? '')));
                    }
                }
                $last = end($records);
                $after = [RecordIndex::created($last), (string) ($last['_id'] ?? '')];
                gc_collect_cycles();
                if (count($records) < self::BATCH) {
                    break;
                }
            }
            fwrite($list, '{}]'); // So that the list can be written without knowing which entity is the last
        } finally {
            fclose($list);
        }

        return $copied;
    }

    /**
     * Copies every file of the file store the entities did not already bring (a member's picture, a photo's thumbnails, an upload no post
     * holds), as streams, one at a time. A store that cannot be listed, or a file it cannot read, is counted as unread: the archive is then not complete.
     *
     * @param array<string, string> $copied The ids of the files already copied for the entities, with the path of each copy
     */
    private function writeStoredFiles(string $folder, array $copied, ExportReport $report): void
    {
        try {
            foreach ($this->files->ids() as $id) {
                if (isset($copied[$id])) {
                    continue;
                }
                try {
                    $stored = $this->files->find($id);
                } catch (\Throwable $e) {
                    $this->logger->warning('A stored file could not be read for the export: ' . $e::class);
                    $report->fileUnread($id);
                    continue;
                }
                if ($stored === null || self::isArchiveOrStagedUpload($stored->metadata)) {
                    continue;
                }
                $mime = $stored->metadata['mime_type'] ?? $stored->metadata['mime-type'] ?? null;
                $this->archiveAttachment($folder, [
                    '_id' => $id,
                    'url' => is_string($stored->metadata['filename'] ?? null) ? $stored->metadata['filename'] : '',
                    'mime-type' => is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream',
                ], $copied, $report);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('The file store could not be listed for the export: ' . $e::class);
            $report->fileUnread('file-store-listing');
        }
    }

    /**
     * Whether a stored file is an earlier archive or another file of the export and import pages: not content of the site, and an archive
     * inside the next would make each one the size of all before it.
     *
     * @param array<string, mixed> $metadata The stored file's metadata (when it was made as an archive, who it is restricted to, what it is for)
     */
    private static function isArchiveOrStagedUpload(array $metadata): bool
    {
        return isset($metadata[self::MADE_AT])
            || ($metadata['restricted'] ?? null) === self::RESTRICTED_TO
            || in_array($metadata['purpose'] ?? null, ['export', 'import'], true);
    }

    /**
     * The next page of records, newest first, after the last one of the previous page.
     *
     * @param array{0: int, 1: string}|null $after its `created` and `_id`
     *
     * @return list<array<string, mixed>> Up to one batch of stored records, newest first; empty when there are no more
     */
    private function nextRecords(?array $after): array
    {
        $zone = date_default_timezone_get();
        // A `created` operand is a date read in PHP's time zone: UTC, which has no hour that happens twice.
        date_default_timezone_set('UTC');
        try {
            if ($after === null) {
                return array_values($this->records->find('entities', Criteria::all(), self::BATCH, 0));
            }
            $time = gmdate('Y-m-d H:i:s', $after[0]);
            // The rest of the second the last record was made in (by `_id`, descending: the store's own order),
            // then the seconds before it. Two queries, because a search array cannot say "and" inside an "or".
            $page = array_values($this->records->find('entities', Criteria::fromLegacyArray(['created' => $time, '_id' => ['$lt' => $after[1]]]), self::BATCH, 0));
            if (count($page) < self::BATCH) {
                $older = $this->records->find('entities', Criteria::fromLegacyArray(['created' => ['$lt' => $time]]), self::BATCH - count($page), 0);
                $page = [...$page, ...array_values($older)];
            }

            return $page;
        } finally {
            date_default_timezone_set($zone);
        }
    }

    /**
     * What a post's `access` says in the archive's JSON: `PUBLIC`, `SITE`, or `PRIVATE` for a post limited to a member or group. The record id of a member or
     * group means nothing to whoever reads the files elsewhere; the SQL dump holds the exact value. Nothing here makes a post more public than it is.
     */
    private function exportedAccess(mixed $access): string
    {
        if (!is_string($access) || $access === '' || $access === 'PUBLIC') {
            return 'PUBLIC';
        }

        return $access === 'SITE' ? 'SITE' : 'PRIVATE';
    }

    /**
     * Writes one entity's JSON and HTML files and the entry in the entities list, copying the files it attaches first and pointing its attachments at the copies.
     *
     * @param resource              $list   The open `entities.json` file the entity's JSON is appended to
     * @param array<string, string> $copied The ids of the files copied so far, with the path of the copy; files copied here are added
     */
    private function writeEntity(string $folder, Entity $entity, $list, array &$copied, ExportReport $report): void
    {
        $id = (string) $entity->getID();
        if ($id === '') {
            return;
        }

        // (with the address of each stored file, made from its id: the archive names the file by it and reads the kind of file from its end)
        $attachments = $entity->getAttachments(false);
        foreach (['thumbnail', 'thumbnail_large', 'thumbs_large'] as $thumbnail) {
            if (!empty($entity->$thumbnail) && is_string($entity->$thumbnail) && preg_match('/file\/([a-zA-Z0-9]+)\//', $entity->$thumbnail, $matches)) {
                $attachments[] = ['url' => $entity->$thumbnail, '_id' => $matches[1]];
            }
        }
        if ($attachments !== []) {
            foreach ($attachments as $key => $attachment) {
                $attachments[$key]['url'] = $this->archiveAttachment($folder, $attachment, $copied, $report) ?? ($attachment['url'] ?? '');
            }
            $entity->attachments = $attachments;
        }

        $json = $entity->jsonSerialize();
        if ($json === []) {
            // An entity that serialises nothing (an invitation, whose code is a credential; a plugin's record of a credential) has no file
            // and no page: it is in the records of exported_data.sql only.
            return;
        }
        if (is_array($json)) {
            // So that whoever handles the files can tell what was private from what was public.
            $json['access'] = $this->exportedAccess($entity->access ?? 'PUBLIC');
            $json['publish_status'] = $entity->getPublishStatus() ?: 'published';
        }
        $text = json_encode($json, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($text === false) {
            throw new \RuntimeException('An entity cannot be written as JSON.');
        }
        $this->write($folder . '/json/' . self::safeName($id) . '.json', $text);
        fwrite($list, $text . ',');

        if (is_callable([$entity, 'draw'])) {
            try {
                $html = trim((string) $entity->draw());
                if ($html !== '') {
                    $this->write($folder . '/html/' . self::safeName($id) . '.html', self::microformatted($entity, $html));
                }
            } catch (\Throwable $e) {
                // Drawing sometimes needs context a job does not have, or a template throws: it must not end the
                // whole export. The entity is in the archive as data (JSON and the records).
                $report->unrendered++;
                $this->logger->warning('An entity could not be drawn for the export (' . $e::class . '): ' . self::printable($entity->publicId()));
            }
        }
    }

    /**
     * Copies the bytes of an attachment into the folder, in both places the archive keeps them, and returns
     * the address the entity's JSON gives it: relative to json/, and the file is there.
     *
     * @param array<string, mixed>  $attachment An attachment of the entity: its `_id` (the stored file), `url` and `mime-type`
     * @param array<string, string> $copied     The ids of the files already copied, with the path of each copy; a file copied here is added
     */
    private function archiveAttachment(string $folder, array $attachment, array &$copied, ExportReport $report): ?string
    {
        $id = (string) ($attachment['_id'] ?? '');
        if (preg_match('/^[a-f0-9]{24}(?:[a-f0-9]{8})?$/i', $id) !== 1) {
            return null;
        }
        $host = $this->site->pathHost();
        $extension = pathinfo((string) ($attachment['url'] ?? ''), PATHINFO_EXTENSION);
        $extension = preg_replace('/[^A-Za-z0-9]/', '', (string) $extension);
        $filename = $id . ($extension !== '' ? '.' . $extension : '');
        $directory = 'files/uploads/' . self::safeName($host) . '/' . $id[0] . '/' . $id[1] . '/' . $id[2] . '/' . $id[3];
        $relative = $directory . '/' . $id . '.file';

        if (!isset($copied[$id])) {
            $readable = $folder . '/files/readable/' . $filename;
            if (!$this->copyAttachment($id, (string) ($attachment['url'] ?? ''), $readable, $report)) {
                return null;
            }
            $this->makeDirectories($folder . '/' . $directory);
            // The same bytes in the second place: a link when the file system has them, else a copy.
            if (!@link($readable, $folder . '/' . $relative) && !@copy($readable, $folder . '/' . $relative)) {
                throw new \RuntimeException('A file cannot be copied into the archive.');
            }
            $this->write($folder . '/' . $directory . '/' . $id . '.data', json_encode([
                'filename' => $filename,
                'mime_type' => !empty($attachment['mime-type']) ? $attachment['mime-type'] : 'application/octet-stream',
            ], JSON_INVALID_UTF8_SUBSTITUTE));
            $copied[$id] = $relative;
        }

        return '../' . $relative;
    }

    /**
     * The file's bytes into $target: streamed from the file store, else (an attachment the store does not
     * have) fetched from its address with the site's size limit.
     */
    private function copyAttachment(string $id, string $url, string $target, ExportReport $report): bool
    {
        $source = null;
        try {
            if ($this->files->has($id)) {
                $source = $this->files->readStream($id);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('An attached file could not be read for the export: ' . $e::class);
            $report->fileUnread($id);

            return false;
        }
        if ($source !== null) {
            try {
                $out = fopen($target, 'wb');
                if ($out === false) {
                    throw new \RuntimeException('A file cannot be written into the archive.');
                }
                @chmod($target, 0600);
                try {
                    return stream_copy_to_stream($source, $out) !== false;
                } finally {
                    fclose($out);
                }
            } finally {
                fclose($source);
            }
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!is_string($scheme) || !in_array(strtolower($scheme), ['http', 'https'], true)) {
            return false;
        }
        try {
            $limit = $this->site->maxDownloadBytes();
            // The site's own client only for the site's own origin; any other address (an attachment can name
            // anything) goes through the remote client, which refuses private and reserved addresses.
            $client = $this->isOwnOrigin($url) ? $this->client : ($this->remoteClient)();
            $response = $client->request('GET', $url);
            if ($response->getStatusCode() < 200 || $response->getStatusCode() > 299) {
                return false;
            }
            $body = BoundedBody::read($client, $response, $limit + 1);
            if ($body === '' || strlen($body) > $limit) {
                return false;
            }
            $this->write($target, $body);

            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('An attached file could not be fetched for the export: ' . $e::class);

            return false;
        }
    }

    /**
     * Whether the address has the same scheme, host and port as the site's own.
     */
    private function isOwnOrigin(string $url): bool
    {
        $own = parse_url($this->site->url());
        $other = parse_url($url);
        if (!is_array($own) || !is_array($other) || empty($own['host']) || empty($other['host'])) {
            return false;
        }
        $port = static fn (array $parts): int => $parts['port'] ?? (strtolower($parts['scheme'] ?? '') === 'https' ? 443 : 80);

        return strtolower($own['scheme'] ?? '') === strtolower($other['scheme'] ?? '')
            && strtolower($own['host']) === strtolower($other['host'])
            && $port($own) === $port($other);
    }

    /**
     * The entity's drawn content as a microformats2 object on its own: the h-entry (or h-event) with its address,
     * its date and its author as an h-card, as the site's own pages carry them (the page's shell, which holds
     * the edit controls and their tokens, is not drawn for an archive).
     */
    private static function microformatted(Entity $entity, string $html): string
    {
        $escape = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $type = method_exists($entity, 'getMicroformats2ObjectType') ? (string) $entity->getMicroformats2ObjectType() : 'h-entry';
        $type = preg_match('/^h-[a-z]+$/', $type) === 1 ? $type : 'h-entry';
        $owner = $entity->getOwner();
        $author = '';
        if ($owner instanceof \Idno\Entities\User) {
            $author = '<a class="p-author h-card" href="' . $escape((string) $owner->getURL()) . '">' . $escape((string) $owner->getName()) . '</a>';
        }
        $created = (int) $entity->created;

        return '<article class="' . $type . '">' . "\n"
            . ($author !== '' ? $author . "\n" : '')
            . '<a class="u-url" href="' . $escape((string) $entity->getURL()) . '">' . ($created > 0 ? '<time class="dt-published" datetime="' . gmdate('c', $created) . '">' . gmdate('Y-m-d H:i', $created) . ' UTC</time>' : 'permalink') . "</a>\n"
            . $html . "\n</article>\n";
    }

    /** A value for one log line: no control characters, bounded. */
    private static function printable(string $value): string
    {
        return substr((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value), 0, 200);
    }

    /**
     * Writes `exported_data.sql`, the SQL inserts of the stored entity records (leaving out those hidden from the administrator the archive is for).
     */
    private function writeRecords(string $folder): void
    {
        $out = fopen($folder . '/exported_data.sql', 'wb');
        if ($out === false) {
            throw new \RuntimeException('exported_data.sql cannot be written.');
        }
        @chmod($folder . '/exported_data.sql', 0600);
        try {
            $skip = $this->exportedFor === null ? null : function (array $row): bool {
                $document = json_decode((string) ($row['data'] ?? ''), true);

                return is_array($document) && $this->isHiddenFromExporter($document);
            };
            foreach ($this->dump->inserts('entities', 20, $skip) as $inserts) {
                fwrite($out, $inserts);
            }
        } finally {
            fclose($out);
        }
    }

    /**
     * Writes the contents to a file of the archive, readable only by the site's user; throws when the contents are false or the write fails.
     */
    private function write(string $path, string|false $contents): void
    {
        if ($contents === false || file_put_contents($path, $contents) === false) {
            throw new \RuntimeException('A file of the archive cannot be written.');
        }
        @chmod($path, 0600);
    }

    /**
     * A new directory in $parent, private to the user running the site (mode 0700). With a prefix, its name
     * is the prefix and 32 random hex digits (the hash-like names of old); with null, $parent is the
     * directory to make.
     *
     * @throws \RuntimeException
     */
    private function makeDirectory(string $parent, ?string $prefix): string
    {
        $path = $prefix === null ? $parent : $parent . '/' . $prefix . bin2hex(random_bytes(16));
        if (!@mkdir($path, 0700, $prefix !== null) && !is_dir($path)) {
            throw new \RuntimeException('A working directory cannot be made.');
        }
        @chmod($path, 0700);

        return $path;
    }

    /**
     * Makes the directory and its parents (private to the site's user) when missing.
     */
    private function makeDirectories(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
            throw new \RuntimeException('A directory of the archive cannot be made.');
        }
    }

    /** An id or host as one path segment. */
    private static function safeName(string $name): string
    {
        return preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?? '';
    }

    /**
     * Removes a directory and everything in it (links, not what they point to).
     */
    public static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::removeTree($path . '/' . $name);
            }
        }
        @rmdir($path);
    }
}
