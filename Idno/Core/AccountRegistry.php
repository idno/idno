<?php

declare(strict_types=1);

namespace Idno\Core;

/**
 * What the site keeps about accounts that are being deleted or are gone, in its stored settings (so that reading it costs no statement: the
 * settings are loaded with every request):
 *
 *  - `closed_account_ids` and `closed_accounts`: the record ids and the public ids of the accounts that are closed (User::close()) and not yet deleted. A closing
 *    names the account by its id (markClosed()), and the set keeps the public id beside it while records saved before owners were ids may still name it by that.
 *    EntityRepository leaves the records these own out of every listing and count for everyone but an administrator (AccessContext::closedOwners()), and
 *    Entity::canRead() asks it. The set is small, and an account is in it from the moment it is closed until its record is deleted.
 *  - the handles of accounts that were deleted are RECORDS of their own (Idno\Entities\ReservedHandle), looked up only when an account is created or renamed and
 *    on the Users page, never loaded with every request. A reserved handle is "taken" for a registration, an administrator creating a user, the installer's administrator step and a change of handle, until an administrator releases it on the
 *    Users page. So a newcomer can neither inherit the old member's annotations (an annotation is tied to its author by the profile address, which is made
 *    of the handle) nor be taken for the old member's ActivityPub actor.
 *
 * Every change reads the stored settings again first and sets only its own key, as the export's state does: a queue worker's configuration object is as old as
 * the worker, and must never write back a setting an administrator has changed since.
 */
final class AccountRegistry
{
    /**
     * The public ids of the closed accounts, as stored.
     *
     * @return list<string> An empty list when none is closed.
     */
    public static function closed(): array
    {
        $closed = Idno::site()->config()->closed_accounts;

        return is_array($closed) ? array_values(array_filter($closed, 'is_string')) : [];
    }

    /**
     * The record ids of the accounts in the stored set (`closed_account_ids`). The set is written with an id beside every public id, and the ids are all
     * that is read to decide anything: the public ids are kept for the way back to 1.x. The upgrade and the MongoDB import write the ids for the accounts
     * that were closed before.
     *
     * @return list<string> The record ids of the closed accounts; empty when none is closed.
     */
    public static function closedIds(): array
    {
        $ids = Idno::site()->config()->closed_account_ids;

        return is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
    }

    /**
     * What a record the account owns names as its owner: the record id of each closed account.
     *
     * @return list<string> The record ids a closed account's records carry as owner; empty when none is closed.
     */
    public static function closedOwners(): array
    {
        return self::closedIds();
    }

    /**
     * Whether the account with this record id is closed.
     *
     * @param string $id The account's record id; an empty string is never closed
     *
     * @return bool True when the id is in the stored set of closed accounts.
     */
    public static function isClosedId(string $id): bool
    {
        return $id !== '' && in_array($id, self::closedIds(), true);
    }

    /**
     * Whether a stored reference (a record's owner) names a closed account: it is the record id of one.
     *
     * @param mixed $reference The stored value to test; anything but a non-empty string is not closed
     *
     * @return bool True when the value is the record id of a closed account.
     */
    public static function isClosed(mixed $reference): bool
    {
        return is_string($reference) && $reference !== '' && in_array($reference, self::closedIds(), true);
    }

    /// The most accounts that can be closed at once: each adds a value to the exclusion every visitor's listing carries, and a statement can hold only so many
    public const MAX_CLOSED = 500;

    /**
     * Whether no more accounts can be closed. A full set is cleaned first (pruneDead()), so entries of accounts that are gone can never keep it full.
     * A failure to clean it is logged, not thrown.
     *
     * @return bool True when the set still holds the most accounts it can (MAX_CLOSED), false when another can be closed.
     */
    public static function closedIsFull(): bool
    {
        if (count(self::closed()) < self::MAX_CLOSED) {
            return false;
        }
        try {
            self::pruneDead();
        } catch (\Throwable $e) {
            Idno::site()->logging()->warning('The stored set of closed accounts could not be cleaned: ' . get_class($e));
        }

        return count(self::closed()) >= self::MAX_CLOSED;
    }

    /**
     * Drops from the stored set the uuids that have no account record (an account that was deleted whose uuid could not be taken out at the time), so a stale
     * entry heals itself. Saves the site's settings.
     *
     * @throws \RuntimeException When the settings could not be saved.
     */
    public static function pruneDead(): void
    {
        self::change(static function (Config $config): void {
            self::assign($config, self::listOf($config->closed_accounts));
        });
    }

    /**
     * @param  list<string> $uuids The entries to check: public ids, or record ids
     * @return array{0: list<string>, 1: list<string>} the uuids that have a record, and the record ids of those
     */
    private static function keep(array $uuids): array
    {
        $store = Idno::container()->get(\Idno\Storage\RecordStore::class);
        $kept = [];
        $ids = [];
        foreach ($uuids as $uuid) {
            $record = $store->findByUuid('entities', $uuid);
            if ($record === null && $uuid !== '' && !str_contains($uuid, '/')) {
                // (an entry that is a record id, for a record that holds no public id, is kept as it is)
                $record = $store->findById('entities', $uuid);
            }
            if ($record === null) {
                continue;
            }
            $kept[] = $uuid;
            if (isset($record['_id']) && is_string($record['_id']) && $record['_id'] !== '') {
                $ids[] = $record['_id'];
            }
        }

        return [$kept, array_values(array_unique($ids))];
    }

    /**
     * Writes the set: the uuids that have a record, and their record ids beside them.
     *
     * @param Config       $config The settings object to set the closed accounts and their record ids on
     * @param list<string> $uuids The entries to store, public ids or record ids; those with no record are dropped
     */
    private static function assign(Config $config, array $uuids): void
    {
        [$kept, $ids] = self::keep($uuids);
        $config->closed_accounts = $kept;
        $config->closed_account_ids = $ids;
    }

    /**
     * Adds the account to the stored set, against a fresh read of the settings: the account is named by its record id (its public id is accepted too), and the
     * set is written with both. Throws when the settings could not be saved: the set is the guarantee that a closed account's posts are in no listing, so a
     * failure to write it is a failure, never ignored.
     *
     * @param  string $account The account's record id, or its public id.
     * @throws \RuntimeException When the settings could not be saved, or when no account record has that id.
     */
    public static function markClosed(string $account): void
    {
        $uuid = self::publicIdOf($account);
        self::change(static function (Config $config) use ($uuid): void {
            $closed = self::listOf($config->closed_accounts);
            if (!in_array($uuid, $closed, true)) {
                $closed[] = $uuid;
            }
            self::assign($config, $closed);
            if (!in_array($uuid, self::listOf($config->closed_accounts), true)) {
                // (the account has no record: closing it would have closed no one)
                throw new \RuntimeException('The account to close has no record.');
            }
        });
    }

    /**
     * Takes the account (named by its record id or its public id) out of the stored set. An id that names no record (the account is deleted) takes nothing out
     * by itself: the write drops every entry that has no record.
     *
     * @param  string $account The account's record id, or its public id.
     * @throws \RuntimeException When the settings could not be saved.
     */
    public static function unmarkClosed(string $account): void
    {
        $uuid = self::publicIdOf($account);
        self::change(static function (Config $config) use ($uuid): void {
            self::assign($config, array_values(array_diff(self::listOf($config->closed_accounts), [$uuid])));
        });
    }

    /**
     * The public id of the account a record id (or a public id) names, as the stored set keeps it; a value that is not a record id of an account is returned as it is.
     *
     * @param string $account A record id or a public id
     *
     * @return string The account's public id; the value given when it holds a "/" or names no record with a public id.
     */
    private static function publicIdOf(string $account): string
    {
        if ($account === '' || str_contains($account, '/')) {
            return $account;
        }
        $record = Idno::container()->get(\Idno\Storage\RecordStore::class)->findById('entities', $account);
        $uuid = is_array($record) ? ($record['uuid'] ?? null) : null;

        return is_string($uuid) && $uuid !== '' ? $uuid : $account;
    }

    /**
     * The handle as handles are compared: trimmed, lower case, accents and the case rules of the database's text comparison folded.
     * `  Álvaro ` and `alvaro` give the same result.
     *
     * @param string $handle The handle as a member wrote it
     *
     * @return string The handle in the form used to compare handles
     */
    public static function normaliseHandle(string $handle): string
    {
        $handle = mb_strtolower(trim($handle), 'UTF-8');
        if (class_exists(\Normalizer::class)) {
            $handle = (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($handle, \Normalizer::FORM_KD));
        }

        return str_replace('ß', 'ss', $handle);
    }

    /**
     * Whether a handle belongs to a deleted account and has not been released. Compared in the normalised form (normaliseHandle()).
     *
     * @param  mixed $handle The handle asked about. Anything but a non-empty string is not reserved.
     * @return bool True when a deleted account's handle is still reserved under that name.
     */
    public static function handleIsReserved(mixed $handle): bool
    {
        return is_string($handle) && $handle !== '' && \Idno\Entities\ReservedHandle::forKey(self::normaliseHandle($handle)) !== false;
    }

    /**
     * Whether the account with this record id was deleted (its handle is reserved): a message queued to run as it is dropped, not failed.
     *
     * @param string $id The account's record id
     *
     * @return bool True when the account was deleted and its handle is reserved.
     */
    public static function isDeletedAccount(string $id): bool
    {
        return \Idno\Entities\ReservedHandle::hasDeletedAccount($id);
    }

    /**
     * Reserves the handle of an account that is being deleted, so nobody else can register it until an administrator releases it.
     * Does nothing when the handle is empty or already reserved.
     *
     * @param  string $handle The handle as the member wrote it, which is kept for the Users page.
     * @param  string $id     The deleted account's record id, so work queued as that account is dropped. Optional.
     * @throws \RuntimeException When the reservation could not be saved.
     */
    public static function reserveHandle(string $handle, string $id = ''): void
    {
        $key = self::normaliseHandle($handle);
        if ($key === '' || \Idno\Entities\ReservedHandle::forKey($key) !== false) {
            return;
        }
        $reserved = new \Idno\Entities\ReservedHandle();
        $reserved->handle = $key;
        $reserved->display = $handle;
        if ($id !== '') {
            // work queued as the account by its record id is dropped by this, now that the account's record is gone
            $reserved->account_id = $id;
        }
        $reserved->owner = '';
        // A slug of its own: the handle as a slug would take the slug of the next article with that title ("news" deleted, the next "News" is "news-1")
        $reserved->slug = 'reserved-handle-' . bin2hex(random_bytes(8));
        if ($reserved->save(true) === false) {
            throw new \RuntimeException('The handle could not be reserved.');
        }
    }

    /**
     * Gives a reserved handle back, so it can be registered again.
     *
     * @param string $handle The handle to free, in any form normaliseHandle() folds to the reserved one
     *
     * @return bool True when the handle was reserved and is now free, false when it was not reserved.
     */
    public static function releaseHandle(string $handle): bool
    {
        $reserved = \Idno\Entities\ReservedHandle::forKey(self::normaliseHandle($handle));
        if ($reserved === false) {
            return false;
        }
        \Idno\Entities\ReservedHandle::unrestricted(static fn () => $reserved->delete());

        return true;
    }

    /**
     * @param mixed $value A stored setting, expected to be an array of strings
     *
     * @return list<string> The string entries of the value; empty when it is not an array.
     */
    private static function listOf(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    /**
     * Reads the stored settings again, applies the change to them and saves (the defaults and then the stored settings over them, which is what
     * Config::save() leaves too, so the site's time zone is put back).
     *
     * @param callable(Config): void $change Edits the freshly loaded settings; they are saved afterwards
     *
     * @throws \RuntimeException When the settings could not be saved.
     */
    private static function change(callable $change): void
    {
        $config = Idno::site()->config();
        $config->init();
        $config->load();
        $change($config);
        if (!$config->save()) {
            throw new \RuntimeException('The settings could not be saved.');
        }
        $timezone = $config->config['timezone'] ?? null;
        if (is_string($timezone) && $timezone !== '' && in_array($timezone, timezone_identifiers_list(), true)) {
            date_default_timezone_set($timezone);
        }
    }
}
