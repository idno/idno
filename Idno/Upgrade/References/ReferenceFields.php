<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

/**
 * The fields of a stored record that name another record by its public id (`uuid`) in a site made by Idno 1.x, and what the upgrade turns each into: the
 * record id (`_id`). One list, read by DocumentReferences (the conversion of a document) and by the docs and tests that say what is converted.
 *
 * It lists the fields of the classes this code has, as release 1.9 stored them, and no more: a plugin class this code does not have keeps its records as
 * they are, apart from the `owner` and `access` every record has. The stored sets of closed accounts are not fields of a record: ClosedAccounts builds them.
 *
 * An entry holds:
 *  - `class`: the `entity_subtype` the field belongs to, or null for a field every record can have;
 *  - `field`: the key in the document;
 *  - `shape`: `scalar` (one value), `list` (an array of values; the keys stay), `keys` (a map whose KEYS are the references, and whose values stay with
 *    them; an integer key whose VALUE is a reference, as members followed since 2014 were stored, has its value converted), `keys-only` (a map whose
 *    keys are the references and whose values are never one: a secret; the values are neither looked up nor listed), or `serialized-list` (text a
 *    member's WebSub subscriptions are kept in: it is cleared, not converted: every entry expires after a day);
 *  - `rename`: the key the converted value is written under when it is not the same key (the old key is then removed: the 1.x tables, which stay untouched, hold it), or null;
 *  - `kind`: what the record named must be, so that a value naming a record of another kind is left alone and listed: `user` (a member, local or remote),
 *    `user_or_group` (a member or an access group), `post` (a record that is neither), `any` (any record);
 *  - `except`: the `entity_subtype`s the field is not converted on;
 *  - `quiet`: true when a value that names no record is the expected state (the account was deleted), so that it is left and not listed;
 *  - `sub`: for a `list-of-maps`, the key of each map that holds the reference (null otherwise).
 *
 * The `owner_url` of a comment made on the site is not here either: it is matched to a member by its profile address (`AnnotationAuthors`, `ReferenceMap::memberIdForProfileUrl()`), which a table of unique values cannot do.
 */
final class ReferenceFields
{
    public const USER = 'user';

    public const USER_OR_GROUP = 'user_or_group';

    public const ANY = 'any';

    /** A record that is neither a member nor an access group (a post, an entry of the reader, a stored file's owner of record). */
    public const POST = 'post';

    public const SCALAR = 'scalar';

    public const LIST = 'list';

    public const KEYS = 'keys';

    public const SERIALIZED_LIST = 'serialized-list';

    /** A list of maps (notes), each holding a reference under the entry's `sub` key; the rest of each map stays. */
    public const LIST_OF_MAPS = 'list-of-maps';

    /** Like KEYS, but no value in the map is ever a reference (a value is a secret: it is kept as it is, never looked up and never listed). */
    public const KEYS_ONLY = 'keys-only';

    /** The `type` column values of a member's record (an alias and the class name, for a record the type map had no alias for). */
    public const USER_TYPES = ['user', 'remote_user', 'Idno\Entities\User', 'Idno\Entities\RemoteUser'];

    /** The `type` column values of an access group's record. */
    public const GROUP_TYPES = ['access_group', 'Idno\Entities\AccessGroup'];

    /** The `entity_subtype`s of a member: the record of one is its own owner and names no one by `owner`. */
    public const USER_CLASSES = ['Idno\Entities\User', 'Idno\Entities\RemoteUser'];

    /**
     * The values of `access` that are no reference: the two audiences every site has, and the words 1.9 stored on the records that belong to no member (the
     * mark of a closed account and the handle of a deleted one, `ACCOUNT_RECORD`, and the moderation plugin's records).
     */
    public const ACCESS_WORDS = ['PUBLIC', 'SITE', 'ACCOUNT_RECORD', 'MODERATION'];

    public const CASE = 'IdnoPlugins\\Moderation\\Entities\\ModerationCase';

    public const REPORT = 'IdnoPlugins\\Moderation\\Entities\\Report';

    public const LOG_ENTRY = 'IdnoPlugins\\Moderation\\Entities\\LogEntry';

    public const PORTFOLIO = 'IdnoPlugins\\Portfolios\\Portfolio';

    /**
     * The `entity_subtype`s of the records 1.9 made for the site itself, which have no member as their owner: their `owner` is an address of the site
     * (`<site>accounts`, `<site>moderation`), not a reference, so it is neither converted nor listed.
     */
    public const SITE_RECORD_CLASSES = [
        'Idno\\Entities\\ReservedHandle',
        'Idno\\Entities\\ClosedAccount',
        self::CASE,
        self::REPORT,
        self::LOG_ENTRY,
    ];

    /**
     * Every field that holds a reference to another record.
     *
     * @return list<array{class: ?string, field: string, shape: string, rename: ?string, kind: string, except: list<string>, quiet: bool, sub: ?string}> One entry for each field
     *         (see `entry()`), in the order they are converted
     */
    public static function all(): array
    {
        return [
            self::entry(null, 'owner', self::SCALAR, null, self::USER, [...self::USER_CLASSES, ...self::SITE_RECORD_CLASSES]),
            self::entry(null, 'access', self::SCALAR, null, self::USER_OR_GROUP),
            self::entry('Idno\Entities\AccessGroup', 'read', self::LIST, null, self::USER),
            self::entry('Idno\Entities\AccessGroup', 'write', self::LIST, null, self::USER),
            self::entry('Idno\Entities\AccessGroup', 'admin', self::LIST, null, self::USER),
            self::entry('Idno\Entities\User', 'following', self::KEYS, null, self::USER),
            self::entry('Idno\Entities\User', 'pubsub_pending', self::SERIALIZED_LIST, null, self::USER),
            self::entry('Idno\Entities\User', 'pubsub_secrets', self::KEYS_ONLY, null, self::USER),
            self::entry('Idno\Entities\User', 'banned_by', self::SCALAR, null, self::USER, [], true),
            self::entry('Idno\Entities\Invitation', 'invited_by', self::SCALAR, null, self::USER),
            self::entry('IdnoPlugins\Like\Like', 'object_context_uuid', self::SCALAR, 'object_context_id', self::ANY),
            self::entry('IdnoPlugins\ActivityPub\Entities\ActivityPubFollower', 'user_uuid', self::SCALAR, 'user_id', self::USER),
            self::entry('IdnoPlugins\IndiePub\Entities\IssuedToken', 'user_uuid', self::SCALAR, 'user_id', self::USER),
            self::entry('Idno\Entities\ReservedHandle', 'account_uuid', self::SCALAR, 'account_id', self::USER, [], true),
            // The moderation plugin's records keep their field names; the values are record ids. A deleted post or member is the expected state, so none is listed.
            // (Its `target_local`, `target_key`, `reviewed_mailed` and `kept_comment` are rebuilt from these: ModerationRecords.)
            self::entry(self::CASE, 'target_uuid', self::SCALAR, null, self::ANY, [], true),
            self::entry(self::CASE, 'subject_uuid', self::SCALAR, null, self::USER, [], true),
            self::entry(self::CASE, 'resolved_by', self::SCALAR, null, self::USER, [], true),
            self::entry(self::CASE, 'notes', self::LIST_OF_MAPS, null, self::USER, [], true, 'by'),
            self::entry(self::REPORT, 'reporter_uuid', self::SCALAR, null, self::USER, [], true),
            self::entry(self::LOG_ENTRY, 'actor_uuid', self::SCALAR, null, self::USER, [], true),
            self::entry(self::LOG_ENTRY, 'subject_uuid', self::SCALAR, null, self::USER, [], true),
            // A portfolio's posts, in order. A post deleted since is the expected state, so none is listed.
            self::entry(self::PORTFOLIO, 'items', self::LIST, null, self::POST, [], true),
        ];
    }

    /**
     * The entries that apply to a record of this `entity_subtype`.
     *
     * @return list<array{class: ?string, field: string, shape: string, rename: ?string, kind: string, except: list<string>, quiet: bool, sub: ?string}> The entries of `all()` for
     *         fields of every class or of this one, minus those that exclude it; empty when the subtype is not a string
     */
    public static function forClass(mixed $subtype): array
    {
        $subtype = is_string($subtype) ? $subtype : '';

        return array_values(array_filter(
            self::all(),
            static fn (array $entry): bool => ($entry['class'] === null || $entry['class'] === $subtype) && !in_array($subtype, $entry['except'], true),
        ));
    }

    /**
     * Builds the entry for one reference field: the class it belongs to (null for every class), its name, how its value is shaped, the name it takes
     * after conversion (null to keep its name), what kind of record it names, the classes excluded, whether a value that names no record goes unlisted,
     * and the key inside each map that holds the reference.
     *
     * @param list<string> $except The `entity_subtype`s whose records do not have this field as a reference
     *
     * @return array{class: ?string, field: string, shape: string, rename: ?string, kind: string, except: list<string>, quiet: bool, sub: ?string} The entry, keyed as in `all()`
     */
    private static function entry(?string $class, string $field, string $shape, ?string $rename, string $kind, array $except = [], bool $quiet = false, ?string $sub = null): array
    {
        return ['class' => $class, 'field' => $field, 'shape' => $shape, 'rename' => $rename, 'kind' => $kind, 'except' => $except, 'quiet' => $quiet, 'sub' => $sub];
    }
}
