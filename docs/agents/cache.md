# The cache

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

#### The cache

Idno has ONE cache: `Psr\Cache\CacheItemPoolInterface` (aliased as `Symfony\Contracts\Cache\CacheInterface`), a public
container service that replaces FrameworkBundle's aliases for those two interfaces (the framework's own pools stay
under their ids, such as `cache.app`). It is built at runtime, when first fetched, by
`LegacyServiceFactory::cachePool()` through `Idno\Cache\CachePoolFactory::create(array $bootConfig, string $cacheBase,
string $host)` (a static helper in `Idno/Cache/`, which is neither scanned nor in `CodeFingerprint::SERVICE_DIRECTORIES`
because nothing in it is compiled into the container): a `FilesystemAdapter` with namespace `md5($host)` in the first
usable of the boot configuration's `cachepath`; `<cache base>/pool`; the system temporary directory
(`CachePoolFactory::directory()` decides). The cache base is what `CacheDirResolver::fromEnvironment()` resolves
(`IDNO_CACHE_DIR`, else `var/cache`, else the private temporary directory): the compiled container's base, WITHOUT the
per-environment, per-build directory, so a deploy or a version change never empties the pool. A candidate inside the
local `uploadpath` is skipped: a cache never goes in the uploads. Nothing is compiled into the container. Two processes
(web workers, the queue worker) share the pool ONLY when they run as the same Unix user (the namespace directory is
created with the process's umask, and a process that did not create it may not be able to write in it) and the
request's host equals the host of the `url` (the namespace is the host's hash; the worker has no request, so it
takes the `url`'s). `FilesystemAdapter` is safe for sharing between processes that can write (pinned in
`Tests/Unit/Cache/CachePoolFactoryTest`). Otherwise the processes have pools of their own, or one cannot write
the other's: a save that cannot write fails silently and a read misses, so the HSTS memory (and any plugin's
cached value) is lost, and no exception reaches the outbound request that triggered it (pinned by
`Tests/Kernel/WebserviceHstsTest::testAPoolThePathCannotWriteIsAMissAndNeverAnErrorForAnOutboundRequest`). Run the
worker as the web server's user.

- Directories. The pool's files are unserialized, so a directory another local user could write must never be
  used. `cachepath` and `<cache base>/pool` are trusted exactly as far as `CacheDirResolver` trusts the cache base
  (it includes the compiled container from there): they need only be writable (checked: it does not require
  more of `var/cache`, so one that is group-writable for a deploy user keeps working). The last resort,
  `<system temporary directory>/idno-pool-<12 hex of sha1(cache base)>`, is REQUIRED to pass
  `CacheDirResolver::usableAndPrivate()` (created 0700; owned by the current user; not a link; not writable by
  group or others); the pool's call passes `$requireOwner`, so without a way to learn the current user's id (no
  ext-posix) the directory is refused rather than accepted on its mode alone, while the kernel's own use of the
  method (its temp-dir fallback for the compiled container) stays lenient, so a site without ext-posix still boots.
  When no candidate is usable, `CachePoolFactory::create()` returns a `NullAdapter`: the cache
  is disabled (`load()` is null, `store()` succeeds and keeps nothing) and `LegacyServiceFactory::warnWhenDisabled()`
  logs one warning when the pool is first built. Two installs with the same host name on one cache base share a
  pool; give one a `cachepath`.
- `Idno::site()->cache()` is `Idno\Caching\PersistentCache` (final, legacy-side API for third-party plugins; new code
  injects the pool): `load($key)` (null on a miss), `store($key, $value, ?int $ttl = null)`, `delete($key)`,
  `ArrayAccess` and magic properties, over the pool. Any string is a key: PSR-6 refuses `{}()/\@:` and has a length
  limit, so a key that is not 1 to 64 of `[A-Za-z0-9_.-]` (or starts `_h_`) is replaced by `_h_` + its SHA-256. The
  pool is a closure, fetched at first use: `cache()` runs in `Idno::init()`, before the logger, the session and the
  language exist, and the order the legacy services are built in is pinned.
- The map of every content type's names in every language (`ContentType::namesInEveryLanguage()`) is kept in the pool under `contenttype_names_<sha1>`, a digest of the registered types and their names and of every catalogue file (`Language::catalogueFingerprint()`: locale, size and modification time), so a plugin switched on or off or a catalogue edited makes a new key; the old entries are left to the pool's own pruning. It is built, and stored, only when a name matches no type in the reader's language.
- The old `Idno\Caching\FilesystemCache`, `APCuCache`, `ArrayCache`, `StaticArrayCache` and `EphemeralCache` and the
  `cache` setting are gone. A site that still has a `cache` setting gets ONE warning, written the first time the
  cache is used (the logger does not exist when the adapter is built), and the setting is ignored. Entries the old
  `FilesystemCache` wrote under `uploadpath` are neither read nor deleted.
- `store()` also prunes the pool (`prune()`, expired files) in about one call in 500 (`random_int`, a seam in the
  constructor), so entries of hosts never asked again do not pile up. A stored `false`, `0`, `''`, `[]` come back
  as stored; a stored `null` is a miss.
- HSTS state comes only from the header block of the FINAL response of a `Webservice` request, only when its URL
  is https, and is recorded under THAT URL's host (RFC 6797): a header on a redirect hop, on a plain-http
  response, or from another host changes nothing. A header with no valid `max-age` is ignored; only an explicit
  `max-age=0` removes the entry. The state is kept, read and deleted under the LOWER-CASED host; a header from an
  IP literal (IPv4, or bracketed IPv6) is ignored (RFC 6797, 8.1). A known host's request is upgraded by replacing
  only the URL's own scheme (anchored, case-insensitive), never an `http://` inside the path or query.
  `isHSTS()` treats a stored value that is not an array with `stored_ts` and
  `max-age` as no entry and deletes it.
- Idno keeps four things in the cache. The fourth is the icon of each website a member's profile links to (`Profile\LinkIcons`: `idno_link_icon_<sha1 of the origin>`, the picture's type and bytes for a week, or "none" for a day; see "The link icon" in docs/agents/pages/profile.md). The third is the check-in form's place lookup (`Content\PlaceLookup`: `idno_geocode_<8 hex of the endpoint's SHA-1>_<latitude>_<longitude>` and `idno_geosearch_<8 hex>_<SHA-1 of the question>` for 30 days, or 10 minutes for a failed lookup, `idno_geocode_member_<16 hex>` (the times of a member's last ten lookups, for a minute) and `idno_geocoder_gate`, a one-second item that is the one-request-a-second rate: a pool that cannot keep it, such as the disabled one, makes the lookup answer `off`). The second is the answer to "is there a newer Idno" under the key `idno_latest_release` (`Admin\ReleaseCheck`: 12 hours, a failed lookup 1 hour; see "THE CHECK FOR A NEWER VERSION" (docs/agents/pages/admin-pages.md)). The first is per-host HSTS state (`Webservice::isHSTS()` and `checkForHSTSHeader()`),
  keyed by the bare host name, the value `serialize(['stored_ts', 'max-age', 'includeSubDomains'])` as before. The
  entry is stored with a pool TTL of its `max-age` (at most a year), and `isHSTS()` still compares `stored_ts + max-age`
  on every read (an entry that outlives its max-age upgrades nothing). A header with `max-age=0` deletes the host's
  entry (RFC 6797, 6.1.1; before, it stored an entry that was valid for the rest of the second it was stored in).
  A known host's valid entry is otherwise not rewritten.
- Tests: `Tests/Unit/Cache/` (`CachePoolFactoryTest`, `PersistentCacheTest`, on a `MockClock` and temporary
  directories), `Tests/Kernel/CacheAdapterTest` (the container's pool, the adapter, the ignored setting, the
  disabled cache), `Tests/Kernel/WebserviceHstsTest` (what a response may teach), `Tests/API/HSTSTest`.
