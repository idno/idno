<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\Entity;
use Idno\Entities\User;
use Idno\Identity\PublicIds;
use Idno\Identity\RecordResolver;
use Idno\Identity\ResolvedRecord;
use Idno\Kernel;
use Idno\Storage\Criteria;
use Idno\Storage\RecordStore;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * `RecordResolver` over the legacy application. An address is one of the site's when `Idno\Identity\SiteAddresses` says so; the page it is served by is found by
 * `LegacyRouteLookup` (the lookup the webmention targets use: a page object is never built, so nothing is made the current page and no handler is installed), and
 * the route says where the record is kept:
 *
 * - a post's permalink and `/view/<id>` (`idno_permalink`), and the address of the layouts a site no longer has (`idno_permalink_other_layout`): the record whose
 *   `_id` is the last part, else whose `slug` is;
 * - a short link `/s/<code>` (`idno_shortlink`): the record whose `shorturl` is the code;
 * - a member's profile `/profile/<handle>` (`idno_profile`), and their ActivityPub actor `/actor/<handle>` (only while the plugin is on): the member (a `User`, not a
 *   remote one) whose `handle` it is;
 * - a stored file `/file/<id>` (`idno_file`): the file.
 *
 * Failing that, a value that is the public id a record was published with (`PublicIds`: the address the site had when the record was made).
 *
 * The record stores are asked directly, not the access-checked finders: the answer is the same whoever asks, and a caller loads the record by the id it is given,
 * through the finder that checks access. The exception is a slug and a short code, which are unique only among what one member may see: those are asked of the
 * access-checked finders (`Entity::getBySlug()`, `getByShortURL()`), so a draft that shares a slug with a public post does not hide it. A file is not read either:
 * the route says it is `/file/<id>`, and the caller's load says whether there is one.
 */
final class LegacyRecordResolver implements RecordResolver
{
    /** The longest address looked up, in bytes. */
    private const LONGEST = 2048;

    /** How many records of one slug or short code are looked at for one the asker may read. */
    private const SEVERAL = 20;

    private const ACTOR_PAGE = 'IdnoPlugins\ActivityPub\Pages\Actor';

    private readonly PublicIds $publicIds;

    /**
     * Takes the site's addresses, its route lookup, the record store and the kernel, and builds the lookup of public ids over the store.
     */
    public function __construct(
        private readonly LegacyIdentityAddresses $addresses,
        private readonly LegacyRouteLookup $routes,
        private readonly RecordStore $records,
        #[Autowire(service: 'kernel')]
        private readonly Kernel $kernel,
    )
    {
        $this->publicIds = new PublicIds($records);
    }

    /**
     * The record an address names, or null. With `$publishedIds` false only an address the site serves today is looked at, not the public id a record was
     * published with. Anything that is not an http or https address of a sensible length names nothing.
     */
    public function resolve(string $address, bool $publishedIds = true): ?ResolvedRecord
    {
        if (!self::isCandidate($address) || !$this->kernel->legacyBooted()) {
            return null;
        }
        $located = $this->addresses->current()->locateOnCurrent($address);
        $record = $located !== null ? $this->byRoute($located) : null;
        if ($record !== null) {
            return $record;
        }

        if (!$publishedIds) {
            return null;
        }
        $ref = $this->publicIds->find($address, ['entities']);

        return $ref !== null ? new ResolvedRecord($ref->id, ResolvedRecord::ENTITY) : null;
    }

    /**
     * Whether the address is one of the site's own, whether or not a record is there.
     */
    public function isLocalAddress(string $address): bool
    {
        return self::isCandidate($address) && $this->addresses->current()->locate($address) !== null;
    }

    /**
     * An http or https address of a sensible length: the rest is no address of anyone's, and costs no lookup.
     */
    private static function isCandidate(string $address): bool
    {
        return $address !== '' && strlen($address) <= self::LONGEST && preg_match('#^https?://#i', $address) === 1;
    }

    /**
     * @param array{scheme: string, host: string, port: int|null, path: string, query: string|null, directory: string} $located
     */
    /**
     * Finds the record the route of a local address names, by the route's name and its first argument.
     */
    private function byRoute(array $located): ?ResolvedRecord
    {
        $request = $this->routes->requestFor($located);
        $found = $request !== null ? $this->routes->find($request) : null;
        if ($found === null) {
            return null;
        }
        $key = $found->arguments[0] ?? '';
        if ($key === '' || $key === '0') {
            return null;
        }

        return match (true) {
            $found->route === 'idno_permalink', $found->route === 'idno_permalink_other_layout' => $this->ofEntity($this->entityById($key) ? $key : $this->entityBySlug($key)),
            $found->route === 'idno_shortlink' => $this->ofEntity($this->entityByShortCode($key)),
            $found->route === 'idno_profile', $found->page === self::ACTOR_PAGE && $found->plugin === 'ActivityPub' => $this->entity($this->first(['handle' => $key, 'entity_subtype' => User::class])),
            $found->route === 'idno_file' => new ResolvedRecord($key, ResolvedRecord::FILE),
            default => null,
        };
    }

    /**
     * @param array<string, mixed>|null $record
     */
    /**
     * The record with the id this stored row holds, as an entity.
     */
    private function entity(?array $record): ?ResolvedRecord
    {
        return $record !== null && is_string($record['_id'] ?? null) ? new ResolvedRecord($record['_id'], ResolvedRecord::ENTITY) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    /**
     * The stored row of the entity with this id, or null.
     */
    private function entityById(string $id): ?array
    {
        return $this->records->findById('entities', $id);
    }

    /**
     * The id of the record with the slug that the asker may read, as `Entity::getBySlug()` finds it (the slug as written, then as it is stored). Several records
     * can have a slug when only some of them may be read, so the first few are looked at, not only the first.
     */
    private function entityBySlug(string $slug): ?string
    {
        // no slug is anything but UTF-8, and a database may refuse to compare other bytes
        if (!mb_check_encoding($slug, 'UTF-8')) {
            return null;
        }
        $found = $this->readable(['slug' => $slug]);
        if ($found !== null) {
            return $found;
        }
        $decoded = rawurldecode($slug);
        if (!mb_check_encoding($decoded, 'UTF-8')) {
            return null;
        }
        $stored = rawurlencode($decoded);

        return $stored === $slug ? null : $this->readable(['slug' => $stored]);
    }

    /**
     * The id of the record with the short code that the asker may read.
     */
    private function entityByShortCode(string $code): ?string
    {
        return $this->readable(['shorturl' => $code]);
    }

    /**
     * The id of the first record, of any type, that matches and the asker may read.
     *
     * @param array<string, string> $search The fields and values a record must have, by field name
     */
    private function readable(array $search): ?string
    {
        foreach (Entity::getFromAll($search, [], self::SEVERAL) as $entity) {
            if ($entity instanceof Entity && is_string($entity->getID()) && $entity->getID() !== '') {
                return $entity->getID();
            }
        }

        return null;
    }

    /**
     * Wraps a record id as a resolved entity record, or gives null when there is no id.
     */
    private function ofEntity(?string $id): ?ResolvedRecord
    {
        return $id !== null && $id !== '' ? new ResolvedRecord($id, ResolvedRecord::ENTITY) : null;
    }

    /**
     * The first stored entity row that has all the given field values, with no check of who may read it.
     *
     * @param array<string, string> $search The fields and values a record must have, by field name
     *
     * @return array<string, mixed>|null The stored row, by column; null when no record matches
     */
    private function first(array $search): ?array
    {
        return $this->records->find('entities', Criteria::fromLegacyArray($search), 1, 0)[0] ?? null;
    }
}
