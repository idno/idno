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
    /** Patterns are case-insensitive (PHP's method names are) and take space before the bracket. */
    private const KINDS = [
        'getUUID' => '/(?<!function )\bgetUUID\s*\(/i',
        'getByUUID' => '/(?<!function )\bgetByUUID\s*\(/i',
        'isLocalUUID' => '/(?<!function )\bisLocalUUID\s*\(/i',
        'currentUserUUID' => '/(?<!function )\bcurrentUserUUID\s*\(/i',
        'getFollowingUUIDs' => '/(?<!function )\bgetFollowingUUIDs\s*\(/i',
        'uuidCriterion' => '/[\'"]uuid[\'"]\s*=>/i',
        'uuidProperty' => '/->\s*uuid\b(?!\s*\()|->\s*\{\s*[\'"]uuid[\'"]\s*\}|entity_value\([^)]*[\'"]uuid[\'"]/i',
        'uuidKey' => '/\[\s*[\'"]uuid[\'"]\s*\]/i',
        'publicId' => '/(?<!function )\b(?:publicId|public_id)\s*\(/i',
        'lookUpByPublicId' => '/(?<!function )\b(?:findByUuid|getRecordByUUID)\s*\(/i',
    ];

    /** Kinds that only a template can hold: `entity.uuid` and `attribute(entity, \'uuid\')`. */
    private const TWIG_KINDS = [
        'twigUuid' => '/\.\s*uuid\b|attribute\([^)]*[\'"]uuid[\'"]/i',
    ];

    /**
     * Where each kind of read of the public id may stay, and why: a file (or a directory ending in a slash), the kinds of read it may hold and, when the
     * entry names them, only inside those functions. An entry, or a kind or function of it, that nothing in the code uses any more fails the second
     * test: take it out.
     *
     * @return list<array{file: string, kinds: list<string>, within?: list<string>, why: string}> The permitted places of each read, with the reason for each.
     */
    private static function allowed(): array
    {
        $lock = 'the lock mark: a unique uuid on a record makes two writers race for one';

        return [
            ['file' => 'Idno/Common/Entity.php', 'kinds' => ['getUUID', 'publicId'], 'within' => ['getUUID'], 'why' => 'the deprecated getUUID() alias, and its message'],
            ['file' => 'Idno/Common/Entity.php', 'kinds' => ['getByUUID'], 'within' => ['getByUUID'], 'why' => 'the deprecated getByUUID() alias (its message): the resolver decides what the value names'],
            ['file' => 'Idno/Common/Entity.php', 'kinds' => ['isLocalUUID'], 'within' => ['isLocalUUID'], 'why' => 'the deprecated isLocalUUID() alias (its message)'],
            ['file' => 'Idno/Common/Entity.php', 'kinds' => ['uuidKey'], 'within' => ['publicId'], 'why' => 'publicId() reads the stored uuid field'],
            ['file' => 'Idno/Common/Entity.php', 'kinds' => ['publicId', 'uuidProperty'], 'within' => ['save'], 'why' => 'a new record is given its public id, and the cache entry kept under it is dropped'],
            ['file' => 'Idno/Common/Entity.php', 'kinds' => ['publicId'], 'within' => ['linkAttachedFiles'], 'why' => 'a stored file also names its post by public id (attached_entity), which files made before records were named by id hold alone'],
            ['file' => 'Idno/Common/Entity.php', 'kinds' => ['publicId', 'uuidCriterion'], 'within' => ['jsonSerialize'], 'why' => 'the JSON a page and ActivityPub publish carries the public id other servers hold'],
            ['file' => 'Idno/Common/Entity.php', 'kinds' => ['publicId'], 'within' => ['rssSerialise'], 'why' => 'the guid of a feed item is the public id readers know the post by'],
            ['file' => 'Idno/Common/Entity.php', 'kinds' => ['publicId'], 'within' => ['getURL'], 'why' => 'a post that has no slug is addressed by the public id it was published with'],
            ['file' => 'Idno/Entities/User.php', 'kinds' => ['getFollowingUUIDs', 'uuidKey'], 'within' => ['getFollowingUUIDs'], 'why' => 'the deprecated getFollowingUUIDs() alias: it resolves each id to the public id it was published with'],
            ['file' => 'Idno/Core/Session.php', 'kinds' => ['currentUserUUID'], 'within' => ['currentUserUUID'], 'why' => 'the deprecated currentUserUUID() alias a plugin may still call'],
            ['file' => 'Idno/Core/AccountRegistry.php', 'kinds' => ['uuidKey'], 'within' => ['publicIdOf'], 'why' => 'closed_accounts, the public ids of the closed accounts, is still written beside closed_account_ids, for the way back to 1.x; it is read for no decision'],
            ['file' => 'Idno/Identity/PublicIds.php', 'kinds' => ['uuidKey'], 'within' => ['find'], 'why' => 'the resolver finds a record by the public id it was published with'],
            ['file' => 'Idno/Common/Entity.php', 'kinds' => ['lookUpByPublicId'], 'within' => ['recordIdOfPublicId'], 'why' => 'the one place a value a plugin stored is turned into a record id when it is exactly the public id of a record of the right class'],
            ['file' => 'Idno/Core/AccountRegistry.php', 'kinds' => ['lookUpByPublicId'], 'within' => ['keep'], 'why' => 'closed_accounts holds public ids: they are turned into the record ids closed_account_ids holds'],
            ['file' => 'Idno/Identity/PublicIds.php', 'kinds' => ['lookUpByPublicId'], 'within' => ['find'], 'why' => 'the resolver finds a record by the public id it was published with'],
            ['file' => 'Idno/Console/ConvertFieldCommand.php', 'kinds' => ['lookUpByPublicId'], 'within' => ['ask'], 'why' => 'idno:identifiers:convert-field accepts a value only when it is exactly a record\'s stored public id'],
            ['file' => 'Idno/Queue/LegacyQueueDrain.php', 'kinds' => ['lookUpByPublicId'], 'within' => ['recordId'], 'why' => 'the drain finds the record that has the public id an old event names'],
            ['file' => 'Idno/Core/DataConcierge.php', 'kinds' => ['lookUpByPublicId'], 'within' => ['getObject'], 'why' => 'the deprecated getObject() a plugin may still call with a public id'],
            ['file' => 'Idno/Legacy/RepositoryDataConcierge.php', 'kinds' => ['lookUpByPublicId'], 'within' => ['getRecordByUUID'], 'why' => 'the deprecated getRecordByUUID() a plugin may still call: the store answers it'],
            ['file' => 'IdnoPlugins/IndiePub/Service/Tokens.php', 'kinds' => ['lookUpByPublicId'], 'within' => ['ownerOf'], 'why' => 'the record that remembers the earlier tokens were indexed has a fixed public id: ' . $lock],
            ['file' => 'Idno/Storage/', 'kinds' => ['uuidCriterion', 'uuidKey', 'lookUpByPublicId'], 'why' => 'the stores keep the uuid column and index it'],
            ['file' => 'Idno/Upgrade/', 'kinds' => ['uuidCriterion', 'uuidKey', 'lookUpByPublicId'], 'why' => 'the 1.x upgrade and the MongoDB import read the old uuid references to convert them'],
            ['file' => 'Idno/Console/ConvertFieldCommand.php', 'kinds' => ['uuidKey'], 'within' => ['ask'], 'why' => 'idno:identifiers:convert-field turns the public ids a plugin stored into record ids: it accepts a value only when it is exactly a record\'s stored public id'],
            ['file' => 'Idno/Queue/LegacyQueueDrain.php', 'kinds' => ['uuidCriterion'], 'within' => ['converted'], 'why' => 'events queued before the upgrade name a record by its public id (user_uuid, uuid); the drain renames them to ids once'],
            ['file' => 'Idno/Queue/LegacyQueueDrain.php', 'kinds' => ['uuidKey'], 'within' => ['recordId'], 'why' => 'the drain finds the record that has the public id an old event names'],
            ['file' => 'Idno/Legacy/LegacyStoredFiles.php', 'kinds' => ['uuidCriterion'], 'within' => ['lookUp'], 'why' => 'a file with no attached_entity_id (not converted yet, or the upgrade ran without files) names its post by public id: without the lookup it would read as attached to nothing and be served to anyone'],
            ['file' => 'Idno/Legacy/LegacyContentEditing.php', 'kinds' => ['publicId'], 'within' => ['ownAddresses'], 'why' => 'the addresses a post answers to, which an address to go back to after saving is compared with: the public id is one of them, as a feed reader links to it'],
            ['file' => 'Idno/Portability/FeedExporter.php', 'kinds' => ['publicId'], 'within' => ['rss'], 'why' => 'the export carries the public id other readers know the post by'],
            ['file' => 'Idno/Portability/ArchiveExporter.php', 'kinds' => ['uuidKey'], 'within' => ['writeEntities'], 'why' => 'the export names what it could not draw by the stored public id'],
            ['file' => 'Idno/Portability/ArchiveExporter.php', 'kinds' => ['publicId'], 'within' => ['writeEntity'], 'why' => 'the archive carries the public id of each record'],
            ['file' => 'Idno/Templating/IdnoTwigExtension.php', 'kinds' => ['publicId'], 'within' => ['getFunctions', 'publicId'], 'why' => 'the public_id() function the templates that publish an id use'],
            ['file' => 'templates/default/entity/User/icon.html.twig', 'kinds' => ['publicId'], 'why' => 'the default avatar is drawn from the public id, which does not change when the site moves'],
            ['file' => 'templates/default/shell/activitypub.html.twig', 'kinds' => ['publicId'], 'why' => 'the page tells ActivityPub clients the public id'],
            ['file' => 'IdnoPlugins/Video/Service/OpenVideo.php', 'kinds' => ['uuidKey'], 'within' => ['resolvePeerTube'], 'why' => 'the `uuid` of a PeerTube video in that server\'s own answer: a remote video\'s id, not a record of this site'],
            ['file' => 'templates/jsonfeed/shell.tpl.php', 'kinds' => ['publicId'], 'why' => 'the JSON feed item id is the public id readers know it by'],
            ['file' => 'templates/markdown/shell.tpl.php', 'kinds' => ['publicId'], 'why' => 'the guid of a Markdown feed item is the public id'],
            ['file' => 'IdnoPlugins/ActivityPub/ActivityBuilder.php', 'kinds' => ['publicId'], 'within' => ['genericObject', 'buildCreate', 'buildUpdate', 'buildDelete', 'buildQuoteAuthorization'], 'why' => 'the id of an activity and of its object: what other servers hold'],
            ['file' => 'IdnoPlugins/ActivityPub/ActivityHandler.php', 'kinds' => ['publicId'], 'within' => ['acceptQuoteRequest'], 'why' => 'a quote stamp names the post as other servers know it'],
            ['file' => 'IdnoPlugins/ActivityPub/Http/DiscoveryController.php', 'kinds' => ['publicId'], 'within' => ['quoteStamp'], 'why' => 'a remote server asks for a post by the public id it holds'],
            ['file' => 'IdnoPlugins/Media/Media.php', 'kinds' => ['publicId'], 'within' => ['jsonLDSerialise'], 'why' => 'the structured data @id of a media post'],
            ['file' => 'IdnoPlugins/IndiePub/Service/Tokens.php', 'kinds' => ['uuidCriterion'], 'within' => ['indexEarlierTokens'], 'why' => $lock],
            ['file' => 'IdnoPlugins/IndiePub/Service/Codes.php', 'kinds' => ['uuidCriterion'], 'within' => ['markRedeemed'], 'why' => $lock],
        ];
    }

    /**
     * @return array<int, string> the bundled plugin directories (the ones .gitignore names), core, the templates and the themes
     */
    private static function scanned(): array
    {
        $root = dirname(__DIR__, 2);
        $dirs = [$root . '/Idno', $root . '/templates'];
        if (is_dir($root . '/Themes')) {
            $dirs[] = $root . '/Themes';
        }
        foreach (file($root . '/.gitignore', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('#^!((?:IdnoPlugins|ConsolePlugins)/[A-Za-z0-9_]+)$#', trim($line), $m) && is_dir($root . '/' . $m[1])) {
                $dirs[] = $root . '/' . $m[1];
            }
        }

        return $dirs;
    }

    /**
     * Every use of the public id's readers in the code the site runs (not its tests), as `file => [kind => [[line, the function it is in]]]`.
     *
     * @return array<string, array<string, array<int, array{0: int, 1: string}>>> The uses found, by file, then by kind of read, as line and function name.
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
                $patterns = self::KINDS + (str_ends_with($file->getFilename(), '.twig') ? self::TWIG_KINDS : []);
                $inComment = false;
                // The functions whose body the scan is inside, innermost last: [name, brace depth outside it]. A read belongs to the function whose braces hold it, so
                // an allowance for a method ends where the method ends.
                $stack = [];
                $depth = 0;
                $pending = null;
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
                    if (preg_match('/\bfunction\s+&?(\w+)\s*\(/', $line, $m) === 1) {
                        $pending = $m[1];
                    }
                    $function = $pending ?? ($stack === [] ? '' : $stack[count($stack) - 1][0]);
                    foreach ($patterns as $kind => $pattern) {
                        if (preg_match($pattern, $line) === 1) {
                            $found[$relative][$kind][] = [$number + 1, $function];
                        }
                    }
                    // (braces and semicolons outside quotes move the scan in and out of function bodies)
                    $code = (string) preg_replace('/\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\])*"/', '', $line);
                    foreach (str_split($code) as $char) {
                        if ($char === '{') {
                            if ($pending !== null) {
                                $stack[] = [$pending, $depth];
                                $pending = null;
                            }
                            ++$depth;
                        } elseif ($char === '}') {
                            --$depth;
                            if ($stack !== [] && $stack[count($stack) - 1][1] === $depth) {
                                array_pop($stack);
                            }
                        } elseif ($char === ';' && $pending !== null) {
                            $pending = null;
                        }
                    }
                }
            }
        }

        return $found;
    }

    /**
     * Whether an entry of the permitted places covers one use of the public id.
     *
     * @param array<string, mixed> $entry The entry: a file or directory, the kinds of read it holds and, optionally, the functions they may be in.
     * @param string $file The file the use is in.
     * @param string $kind The kind of read.
     * @param string $function The function the use is in.
     */
    private static function covers(array $entry, string $file, string $kind, string $function): bool
    {
        $where = $entry['file'];
        $inPlace = str_ends_with($where, '/') ? str_starts_with($file, $where) : $file === $where;

        return $inPlace && in_array($kind, $entry['kinds'], true) && (!isset($entry['within']) || in_array($function, $entry['within'], true));
    }

    /** Whether any entry of the permitted places covers a use of the public id. */
    private static function permits(string $file, string $kind, string $function): bool
    {
        foreach (self::allowed() as $entry) {
            if (self::covers($entry, $file, $kind, $function)) {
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
            foreach ($kinds as $kind => $places) {
                foreach ($places as [$line, $function]) {
                    if (!self::permits($file, $kind, $function)) {
                        $offences[] = $file . ' (' . $kind . ', line ' . $line . ($function !== '' ? ', in ' . $function . '()' : '') . ')';
                    }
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
        foreach (self::allowed() as $entry) {
            // each kind and each function an entry names must itself still hold a read
            foreach (['kinds' => $entry['kinds'], 'within' => $entry['within'] ?? ['']] as $axis => $wanted) {
                foreach ($wanted as $name) {
                    $needed = false;
                    foreach ($uses as $file => $kinds) {
                        foreach ($kinds as $kind => $places) {
                            foreach ($places as [, $in]) {
                                $needed = $needed || (self::covers($entry, $file, $kind, $in) && ($axis === 'kinds' ? $kind === $name : ($name === '' || $in === $name)));
                            }
                        }
                    }
                    if (!$needed) {
                        $unused[] = $entry['file'] . ' ' . ($axis === 'kinds' ? $name : ($name !== '' ? 'in ' . $name . '()' : ''));
                    }
                }
            }
            $this->assertNotSame('', trim($entry['why']), $entry['file'] . ' says why it is allowed');
        }

        $this->assertSame([], $unused, "Nothing there reads the public id any more; take the entry out:\n" . implode("\n", $unused));
    }
}
