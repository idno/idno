<?php

declare(strict_types=1);

namespace Idno\Core;

/**
 * Which of the records an account owns are ITS content, and go when the account is deleted, and the mode that keeps the removal quiet.
 *
 * The rule is one list of what is NOT a member's content: every record the account owns goes with it except a record of one of these classes (or a
 * subclass of one). They belong to the site, not to whoever made them: the entity constructor makes the signed-in user the owner, so an administrator
 * "owns" the static pages they wrote, the access groups they made and the link previews their visit unfurled, and a member's
 * posts may be visible to a group someone else needs. A record whose class no longer exists cannot be one of them, so it is content (a record of a
 * removed plugin's post type is the member's) and is removed as a record. Another account is never content, whoever its `owner` names.
 *
 * A plugin whose entity class is site content calls AccountContent::keep() with the class name when it loads (its `registerEventHooks()`): the class
 * stays as it is when an account that made some is deleted, its owner unchanged.
 *
 * Removal is also a mode of the process (whileRemoving(), removalInProgress()): what the removal of an account deletes is not announced one post at a
 * time (Idno::announcementsSuppressed() asks it, with the import mode).
 */
final class AccountContent
{
    /** @var array<string, string> the class names registered, by lower-case name without a leading backslash */
    private static array $kept = [];

    private static int $removing = 0;

    /** @var list<class-string|string> */
    private const CORE = [
        \Idno\Entities\User::class,
        \Idno\Entities\RemoteUser::class,
        \Idno\Entities\RemoteObject::class,
        \Idno\Entities\AccessGroup::class,
        \Idno\Entities\Invitation::class,
        \Idno\Entities\UnfurledUrl::class,
        \Idno\Entities\AsynchronousQueuedEvent::class,
        \Idno\Entities\GenericDataItem::class,
        \Idno\Entities\ReservedHandle::class,
        // a bundled plugin's, named here and not registered by the plugin, so that a site that has the plugin switched off keeps its pages
        'IdnoPlugins\\StaticPages\\StaticPage',
    ];

    /**
     * Marks an entity class (and its subclasses) as the site's content: the records of it that an account owns stay when the account is deleted.
     *
     * A plugin calls this from `registerEventHooks()` with its entity's class name, for example
     * `AccountContent::keep(\IdnoPlugins\Wiki\WikiPage::class)`. A leading backslash and the letter case do not matter.
     *
     * @param string $class The fully qualified class name.
     */
    public static function keep(string $class): void
    {
        self::$kept[self::normalise($class)] = ltrim($class, '\\');
    }

    /**
     * The class names that are kept (the core's and the registered ones), as written, and the loaded subclasses of each.
     *
     * @return list<string> The kept class names, without a leading backslash, each once
     */
    public static function classes(): array
    {
        $names = [...array_map(static fn (string $class): string => ltrim($class, '\\'), self::CORE), ...array_values(self::$kept)];
        // What a listing exempts is matched by the stored type, which never matches a subclass: the loaded subclasses of the kept classes are named too (a plugin's
        // classes are loaded when it is; a class that is not loaded yet is named by keep())
        foreach (get_declared_classes() as $declared) {
            foreach ($names as $kept) {
                if (is_subclass_of($declared, $kept)) {
                    $names[] = $declared;
                    break;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Whether the record stays when its owner is deleted: its stored type is one of the kept classes or a subclass of one.
     *
     * A record with no stored type, or one whose class no longer exists and is not a kept name, is not kept, so it goes with its
     * owner.
     *
     * @param array<string, mixed> $record the raw record
     *
     * @return bool True when the record stays, false when it is deleted with its owner
     */
    public static function keeps(array $record): bool
    {
        $class = $record['entity_subtype'] ?? '';
        if (!is_string($class) || $class === '') {
            return false;
        }
        $class = self::normalise($class);
        foreach ([...array_map(self::normalise(...), self::CORE), ...array_keys(self::$kept)] as $kept) {
            if ($class === $kept || (class_exists($class) && is_a($class, $kept, true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an account is being removed in this process: what its removal deletes is not announced to other servers one post at a time.
     *
     * @return bool True while a whileRemoving() call is running
     */
    public static function removalInProgress(): bool
    {
        return self::$removing > 0;
    }

    /**
     * Runs $work with the removal mode on, and puts it back however $work ends (also when it throws). Calls may nest.
     *
     * @template T
     * @param callable(): T $work What to run while the mode is on
     *
     * @return T What $work returns
     */
    public static function whileRemoving(callable $work): mixed
    {
        self::$removing++;
        try {
            return $work();
        } finally {
            self::$removing--;
        }
    }

    /**
     * The class name in the form it is compared in: no leading backslash, lower case.
     */
    private static function normalise(string $class): string
    {
        return strtolower(ltrim($class, '\\'));
    }
}
