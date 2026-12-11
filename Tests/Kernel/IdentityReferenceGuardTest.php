<?php

declare(strict_types=1);

namespace Tests\Kernel;

use PHPUnit\Framework\TestCase;

/**
 * Inside the site a record is known by its record id. The public id (`uuid`) is what other servers and feed readers hold, and it is read in a few places
 * only: this scan keeps every other place from reading, comparing or looking up records by it again.
 */
final class IdentityReferenceGuardTest extends TestCase
{
    private const KINDS = [
        'getUUID' => '/(?<!function )\bgetUUID\(/',
        'getByUUID' => '/(?<!function )\bgetByUUID\(/',
        'isLocalUUID' => '/(?<!function )\bisLocalUUID\(/',
        'currentUserUUID' => '/(?<!function )\bcurrentUserUUID\(/',
        'getFollowingUUIDs' => '/(?<!function )\bgetFollowingUUIDs\(/',
        'uuidCriterion' => '/[\'"]uuid[\'"]\s*=>/',
        'uuidProperty' => '/->uuid\b(?!\()|entity_value\([^)]*[\'"]uuid[\'"]/',
        'publicId' => '/(?<!function )\b(?:publicId|public_id)\(/',
    ];

    /**
     * Where each kind of read of the public id may stay, and why: a file (or a directory ending in a slash) and the kinds it may hold. An entry that
     * nothing in the code uses any more fails the second test: take it out.
     *
     * @return array<string, array{kinds: array<int, string>, why: string}>
     */
    private static function allowed(): array
    {
        return [
            'Idno/Common/Entity.php' => ['kinds' => ['getUUID', 'getByUUID', 'isLocalUUID', 'publicId', 'uuidCriterion', 'uuidProperty'], 'why' => 'the record itself: publicId(), the deprecated getUUID(), getByUUID() and isLocalUUID() aliases (through the resolver), the stored uuid field, what the feed item and jsonSerialize() publish'],
            'Idno/Entities/User.php' => ['kinds' => ['publicId', 'getFollowingUUIDs'], 'why' => 'jsonSerialize() publishes the public id; the deprecated getFollowingUUIDs() alias resolves ids to public ids'],
            'Idno/Core/Session.php' => ['kinds' => ['currentUserUUID'], 'why' => 'the deprecated currentUserUUID() alias a plugin may still call'],
            'Idno/Storage/' => ['kinds' => ['uuidCriterion'], 'why' => 'the stores keep the uuid column and index it'],
            'Idno/Upgrade/' => ['kinds' => ['uuidCriterion'], 'why' => 'the 1.x upgrade and the MongoDB import read the old uuid references to convert them'],
            'Idno/Queue/LegacyQueueDrain.php' => ['kinds' => ['uuidCriterion'], 'why' => 'events queued before the upgrade name a record by its public id; the drain converts them once'],
            'Idno/Legacy/LegacyStoredFiles.php' => ['kinds' => ['uuidCriterion'], 'why' => 'a file with no attached_entity_id (not converted yet, or the upgrade ran without files) names its post by public id: without the lookup it would read as attached to nothing and be served to anyone'],
            'Idno/Legacy/LegacyContentEditing.php' => ['kinds' => ['publicId'], 'why' => 'the edit form hands the post'],
            'Idno/Portability/FeedExporter.php' => ['kinds' => ['publicId'], 'why' => 'the export carries the public id other readers know the post by'],
            'Idno/Portability/ArchiveExporter.php' => ['kinds' => ['publicId'], 'why' => 'the export names what it could not draw by the public id'],
            'Idno/Templating/IdnoTwigExtension.php' => ['kinds' => ['publicId'], 'why' => 'the public_id() function the templates that publish an id use'],
            'templates/default/entity/User/icon.html.twig' => ['kinds' => ['publicId'], 'why' => 'the default avatar is drawn from the public id, which does not change when the site moves'],
            'templates/default/shell/activitypub.html.twig' => ['kinds' => ['publicId'], 'why' => 'the page tells ActivityPub clients the public id'],
            'templates/jsonfeed/shell.tpl.php' => ['kinds' => ['publicId'], 'why' => 'the JSON feed item id is the public id readers know it by'],
            'templates/markdown/shell.tpl.php' => ['kinds' => ['publicId'], 'why' => 'the guid of a Markdown feed item is the public id'],
            'IdnoPlugins/ActivityPub/ActivityBuilder.php' => ['kinds' => ['publicId'], 'why' => 'the id of an activity and of its object: what other servers hold'],
            'IdnoPlugins/ActivityPub/ActivityHandler.php' => ['kinds' => ['publicId'], 'why' => 'a quote stamp and an interaction name the post as other servers know it'],
            'IdnoPlugins/ActivityPub/Http/DiscoveryController.php' => ['kinds' => ['publicId'], 'why' => 'a remote server asks for a post by the public id it holds'],
            'IdnoPlugins/Media/Media.php' => ['kinds' => ['publicId'], 'why' => 'the structured data @id of a media post'],
            'IdnoPlugins/IndiePub/Service/Tokens.php' => ['kinds' => ['uuidCriterion'], 'why' => 'the lock mark: a unique uuid on a record makes two writers race for one'],
            'IdnoPlugins/IndiePub/Service/Codes.php' => ['kinds' => ['uuidCriterion'], 'why' => 'the lock mark: a unique uuid on a record makes two writers race for one'],
        ];
    }

    /**
     * @return array<int, string> the bundled plugin directories (the ones .gitignore names), and core
     */
    private static function scanned(): array
    {
        $root = dirname(__DIR__, 2);
        $dirs = [$root . '/Idno', $root . '/templates'];
        foreach (file($root . '/.gitignore', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('#^!((?:IdnoPlugins|ConsolePlugins)/[A-Za-z0-9_]+)$#', trim($line), $m) && is_dir($root . '/' . $m[1])) {
                $dirs[] = $root . '/' . $m[1];
            }
        }

        return $dirs;
    }

    /**
     * Every use of the public id's readers in the code the site runs (not its tests), as `file => [kind => [lines]]`.
     *
     * @return array<string, array<string, array<int, int>>>
     */
    private static function uses(): array
    {
        $root = dirname(__DIR__, 2) . '/';
        $found = [];
        foreach (self::scanned() as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                static fn (\SplFileInfo $f): bool => !($f->isDir() && in_array($f->getFilename(), ['Tests', 'vendor', 'node_modules'], true))
            ));
            foreach ($files as $file) {
                if (!$file->isFile() || !preg_match('/\.(php|twig)$/', $file->getFilename())) {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen($root));
                $inComment = false;
                foreach (file($file->getPathname(), FILE_IGNORE_NEW_LINES) ?: [] as $number => $line) {
                    $trimmed = ltrim($line);
                    if ($inComment) {
                        $inComment = !str_contains($trimmed, '*/');
                        continue;
                    }
                    if (str_starts_with($trimmed, '/*')) {
                        $inComment = !str_contains($trimmed, '*/');
                        continue;
                    }
                    if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '*') || str_starts_with($trimmed, '#') || str_starts_with($trimmed, '{#')) {
                        continue;
                    }
                    foreach (self::KINDS as $kind => $pattern) {
                        if (preg_match($pattern, $line) === 1) {
                            $found[$relative][$kind][] = $number + 1;
                        }
                    }
                }
            }
        }

        return $found;
    }

    private static function permits(string $file, string $kind): bool
    {
        foreach (self::allowed() as $where => $entry) {
            $matches = str_ends_with($where, '/') ? str_starts_with($file, $where) : $file === $where;
            if ($matches && in_array($kind, $entry['kinds'], true)) {
                return true;
            }
        }

        return false;
    }

    /** Catches: code comparing or looking up records by URL again, which breaks a site that has moved. */
    public function testNoCodeInsideTheSiteNamesARecordByItsPublicId(): void
    {
        $offences = [];
        foreach (self::uses() as $file => $kinds) {
            foreach ($kinds as $kind => $lines) {
                if (!self::permits($file, $kind)) {
                    $offences[] = $file . ' (' . $kind . ', line ' . implode(', ', $lines) . ')';
                }
            }
        }

        $this->assertSame([], $offences, "These read or look up a record by its public id; use the record id (`getID()`, `getByID()`, `refersTo()`), or `RecordResolver` for an address:\n" . implode("\n", $offences));
    }

    /** Catches: an allow-list that keeps a place open long after its reason went, so the next read of the public id there passes unseen. */
    public function testEveryAllowListEntryIsStillNeeded(): void
    {
        $uses = self::uses();
        $unused = [];
        foreach (self::allowed() as $where => $entry) {
            $needed = false;
            foreach ($uses as $file => $kinds) {
                if (str_ends_with($where, '/') ? str_starts_with($file, $where) : $file === $where) {
                    $needed = $needed || array_intersect(array_keys($kinds), $entry['kinds']) !== [];
                }
            }
            if (!$needed) {
                $unused[] = $where;
            }
            $this->assertNotSame('', trim($entry['why']), $where . ' says why it is allowed');
        }

        $this->assertSame([], $unused, "Nothing there reads the public id any more; take the entry out:\n" . implode("\n", $unused));
    }
}
