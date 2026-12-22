# Configuration

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

## Configuration

Configuration has two layers.

- **Boot config** (`Idno\Config\BootConfig`, read by `Idno\Config\LegacyConfigLoader`):
  `config.ini`, `config.json` and environment variables. Immutable, read-only at
  runtime. `Idno\Core\Config` takes it through its constructor
  (`new Config(?BootConfig $bootConfig = null)`; null builds one from the project
  directory, `$_SERVER` and `$_ENV`). In the Symfony container `BootConfig` is built
  by a factory at runtime, so no value is ever compiled into the cached container.
- **Site settings** (`Idno\Config\SiteSettings`, implemented by
  `Idno\Legacy\LegacySiteSettings` over `Idno\Core\Config`): admin-editable settings
  stored in the database. `isOverridden($key)` is true when the boot config has that
  key. A value pinned in a file or environment variable overrides the stored one on
  every load, so changing it in the admin UI has no effect (the admin UI can still save
  it; the saved value is simply overridden). New code should use
  `SiteSettings::set()`, which refuses overridden keys with a `\LogicException`.

Boot config precedence, highest first (pinned by `Tests/Kernel/LegacyConfigLoaderTest.php`):

1. `IDNO_*` environment variables from `$_SERVER` (key = lower-cased name without the
   prefix, e.g. `IDNO_DBNAME` -> `dbname`; `IDNO_DOMAIN` -> `domain`)
   For a setting in `LegacyConfigLoader::BOOLEAN_SETTINGS` (the settings the code tests as booleans: the boolean defaults of `Config` and each `config()->name` read as a condition), an
   `IDNO_*` (or `KNOWN_*`) value that is exactly `true`, `on`, `yes`, `false`, `off`, `no` or `none` (any letter case) is what `parse_ini_file()` makes of that word in config.ini, `"1"` or `""` (`null` is a word too: `""`)
   (`LegacyConfigLoader::environmentValue()`: `IDNO_DEBUG=false` and `IDNO_WALLED_GARDEN=false` are off). Every other value, `0` and `1` included, and every value of any other setting
   (text and lists such as `trusted_proxies`, `http_allow_private`, `hub`, a title, a password), stays as written and reaches its own validation. A new boolean setting is added to the list.
2. Special variables from `$_ENV`: `IDNO_DATABASE_URL`, `CLOUDCUBE_URL`,
   `IDNO_AWS_S3_*`, `IDNO_UPLOAD_PATH` (each with a `KNOWN_` fallback; `IDNO_` wins).
   Within this group `IDNO_UPLOAD_PATH` beats the S3-derived `uploadpath`. The group also reads `IDNO_AWS_S3_ENDPOINT`, `IDNO_AWS_S3_PATH_STYLE` and `IDNO_AWS_S3_ACL` (`aws_endpoint`, `aws_path_style`, `aws_acl`; the generic `IDNO_AWS_ENDPOINT` etc. mean the same). `aws_path_style` is in `BOOLEAN_SETTINGS`. The S3 settings are boot-only: see "The file store" (docs/agents/storage.md).
3. `configuration/config.json`
4. root `config.json`
5. root `config.ini`
6. `configuration/config.ini`
7. `KNOWN_*` variables from `$_SERVER`: fallback only, filling keys that no other
   source set

`BootConfig::isDefault()` (the site is not installed: see "Installation" (docs/agents/installation.md)) is true when no
configuration file was read AND the merged configuration names no `database`.

A setting the boot configuration holds is never copied into the stored settings by a save (`Config::save()`, `withoutBootSettings()`): every `IDNO_*` or `KNOWN_*` variable becomes a boot setting and is merged into the site's configuration, so without this a secret in the environment (`aws_s3_secret_access_key` of the old variable group, `target_aws_secret`, `cloudcube_*`) would be written to the database by the next unrelated save. The rule: a key whose value in memory still equals its boot value is left out of what is stored; when the stored settings already hold that key, the stored value is kept as it was (the boot value wins whenever the site runs, so what the administrator had saved comes back when the boot setting is removed); a key the code changed since boot is stored as changed. Whatever the boot configuration says, `aws_*`, `target_aws_*` and `cloudcube_*` are never stored, and a stored one is removed by the next save and ignored by `Config::load()` (the same pattern in both; the upgrade removes them from the stored settings and the 1.x copy too: `StoredStorageCredentials`, which also covers `aws_session_token` and every `cloudcube_*` name). `Tests/Kernel/BootSettingsNotStoredTest`.

`external_plugin_path` (boot only, never stored, like `http_allow_private`: `Idno\Core\Config` drops it from the stored settings in both places; `IDNO_EXTERNAL_PLUGIN_PATH`) names a directory whose `IdnoPlugins/` the plugins page may enable plugins from (`Plugins::exists()`, `LegacyExtensions`): a value in the database cannot make the site load code from another directory (`Tests/Kernel/ExternalPluginPathTest`). `directloadplugins` (folders plugins are loaded from) is boot-only too: `Config::load()` drops a stored value, so the only sources are `config.ini` and what `Plugins::init()` derives for a plugin on the stored `plugins` list from the IdnoPlugins/ of the boot `external_plugin_path` (the plugin's name must be `[a-zA-Z0-9]+`); enabling an external plugin stores nothing but its name (`Tests/Kernel/DirectLoadPluginsTest`). A plugin is found in the checkout first, then under `external_plugin_path`, then in a `directloadplugins` folder, and a name found earlier wins (`Idno\Kernel\InstalledPlugins`, the same order in `Plugins::init()`; see "Plugin services" (docs/agents/kernel-and-services.md)).

`trusted_proxies` (boot only, never stored: `Idno\Core\Config` drops it from the stored settings in both places it drops `http_allow_private`; `IDNO_TRUSTED_PROXIES` is one comma-separated string) names the reverse proxies whose
`X-Forwarded-Proto` and `X-Forwarded-Port` are believed (never `X-Forwarded-Host` or `-Prefix`: the configured `url` decides the site's address): IP addresses, CIDR ranges with a prefix above 0, `REMOTE_ADDR` or
`PRIVATE_SUBNETS`. `Idno\Http\TrustedProxies` (static, excluded from the container scan) parses and validates it (`fromConfig()`: any other entry throws a `\LogicException` naming the setting, the entry cleaned and cut to
100 bytes), `Kernel::boot()` applies it right after `parent::boot()` in every kernel, the legacy application booted or not (`apply()`: `Request::setTrustedProxies()`, or `([], 0)` for none, so a second kernel in a process starts clean), so a bad setting
stops every entry point at once. ONE function decides whether a request is https, `TrustedProxies::isSecure(Request)`, used by `Page::isSSL()` (after its console rule: with no request, https exactly when the boot `url` is; the
`Request` is built from `$_SERVER` by `TrustedProxies::requestFor()`, once and rebuilt only when a variable the rules read changes; `@internal`: new code passes its own `Request` to `isSecure()`), `ControllerPage::isSecure()` and so the session cookie's Secure flag and `$_SESSION['secure']`.
WITH the setting it is `Request::isSecure()` (the server's `HTTPS`, or `X-Forwarded-Proto` from a trusted proxy alone; port 443 alone no longer counts; the LEFTMOST `X-Forwarded-Proto` value is believed, so the proxy must overwrite the header, not append to it; `*` and a prefix of 0 are refused, unlike in `http_allow_private`; `REMOTE_ADDR` trusts whoever connected; `Forwarded`, `X-Forwarded-Host` and `-Prefix` are never in the header set), and `Config::detectBaseURL()` believes `X-Forwarded-Port` from a trusted proxy alone.
WITHOUT it (every existing site) the rule is what it always was: `HTTPS` `1` or `on`, port 443, or `X-Forwarded-Proto: https` from ANYONE, so a site behind a proxy that has never heard of the setting keeps its secure
cookie. The installer's `WebInstaller::secure()` and the API login failure's `X-Forwarded-For` line are not part of this. Pinned by `Tests/Unit/Http/TrustedProxiesTest` and `Tests/Characterisation/TrustedProxiesSiteTest`.

`previous_addresses` (boot only, never stored or exported: `Idno\Core\Config` drops it from the stored settings in both places it drops `trusted_proxies`, and `ArchiveExporter::SERVER_SETTINGS` names it; `IDNO_PREVIOUS_ADDRESSES` is one comma-separated string, `config.ini` a list)
names the addresses the site was served at before. `Idno\Identity\SiteAddresses::previousFromConfig()` parses it (trimmed, empty entries dropped, a trailing slash added; an entry that is not an absolute http or https address with a host, or has
user information, a query, a fragment, a space, a control character or a dot segment, throws a `\LogicException` naming the setting, the entry cleaned and cut to 100 bytes), and `Kernel::boot()` calls it next to `TrustedProxies::apply()`, so a bad entry stops every
entry point. An address on one of them is the site's for `RecordResolver` and for webmention targets (see "Record identity" (docs/agents/security.md)); nothing published changes, and the site does not answer for the address at the web server. Pinned by `Tests/Unit/Identity/SiteAddressesTest`.

**The site's host and its files' folder.** `Config::host` is the host of the boot `url` (`www.` taken out), set by `loadIniFiles()` whenever the boot configuration has a `url`: never the request's. Until then it is
what `detectBaseURL()` made of `$_SERVER['SERVER_NAME']`, which Apache sets from the request's Host header by default, so a site whose host followed the request let a visitor name its `Site` record and the folder its files go in (a site with no
`url` still does; the web installer and `idno:install` always write one). The host decides two things, and nothing else about the site: the `domain` of its one `Site` record (`Idno::site_details()`, "Portability"), and, with `pathHost()` (the host with every
`www.` removed), the folder of its files under `uploadpath`. `getFileBaseDirName()` is that folder: the setting `file_path_host` when there is one, else `pathHost()`, and then the event `file/path/host` may replace either (it is left as it was: a plugin
that listens to it decides the folder last, so a site that uses it should know the setting does not override it). The setting's sources, in the order that wins: `IDNO_FILE_PATH_HOST` or `file_path_host` in `config.ini` (boot, over any stored value), the stored
setting. The installers write it to `config.ini` for a NEW site (the host of the installed address: `SiteAddress::filesFolder()`), never for one that takes over a database that holds a site (its stored setting, or its files, say where they are: a boot value
would hide a stored one); the upgrade and the import of a 1.x or MongoDB site store the folder they found the files in (`docs/agents/upgrade.md`). A site that has none (an older site, a 2.0-branch site, one whose upgrade found no files) is given one the first time its files are used, by `Config::filesFolderOfThisAddress()`. The folder is decided ONCE
and kept as the setting; no later request, process, worker or folder can change it. A folder is taken only when the site can PROVE it is its own: it is named after the site's address (the host of `url`, or of an address in
`previous_addresses`: the CANDIDATES), or a file that the site's own records hold is found in it. A site never adopts another site's folder that shares its upload directory. `FilesFolderSettler` (over `FilesFolderChoice`)
answers once a process:

- The PROOFS are ids of files the site's records hold: the `attachments` of a record and a member's `icon` (`Config::attachedFileIds()`). The records are read newest first, 100 a time, until 20 ids are found or 2,000 records
  have been read (at most 20 queries of 100 records, the same on every database): a site whose files are all in records older than the newest 2,000 finds no proof and must set `file_path_host` itself. A file id maps to `<folder>/<id[0]>/<id[1]>/<id[2]>/<id[3]>/<id>.file` (`FileStore::pathIn()`). A site whose records hold no file has
  nothing to find: the `url` host's folder, kept at the site's first upload; the answer "nothing to find" is remembered for 5 minutes in the cache pool (key `idno_files_folder_none_<md5 of the host>`, not a setting), so that processes that touch the file store do not read the records each time, and the first upload settles the folder and forgets it (`FileStore`'s `beforeWrite`, `Config::settleFilesFolderForWrite()`). Records that cannot be read are a failed lookup, never "no files".
- A site with `previous_addresses` first looks into each candidate's folder and uses the first that holds files (the current address's first). When several do, one warning per process names the folder in use and the setting.
- Else a proof found in the `url` host's folder settles that folder, whatever else the upload directory holds (more than 20 folders, a file missing from disk and a directory that cannot be listed never refuse uploads). When some proofs are not found there, the upload directory is listed and a folder that holds them is named in the same warning (a split site).
- Else the upload directory is listed once and the one folder in which a proof is found is adopted (a web server that named the folder differently: a proxy's upstream name, a port, capitals). At most 20 folders that are not
  candidates are looked into (at most 20 times the number of proofs file checks); a directory with more is ambiguous.
- Several folders that hold proofs, or more than 20: AMBIGUOUS. Nothing is stored, one warning names them (control characters replaced, length bounded, at most 5 names) and the setting to add, reads use the `url` host's
  folder, and the first WRITE is refused (`FileStoreException`, "Uploads are unavailable"), so that no folder becomes the winner by being written to.
- A lookup that fails (the storage or the records cannot be read) decides nothing and stores nothing, is logged once a process, and its outcome is kept for the process. A site that has never moved carries on in the `url` host's
  folder for reads and writes (a store that cannot list its root still works); a site with `previous_addresses` has its writes refused, because writing into a new folder is how a moved site splits.

Nothing from the request takes part. The setting is written by a targeted read-and-save of the stored settings (`Config::rememberFilesFolder()`); a site with no stored settings at all keeps it for that process only (a settings
record is never made from nothing: it would make `load()` take the site for an existing one). What a lookup costs until the setting is stored: a site with no file in its records, and no `previous_addresses`: the page reads of its
records (one query of 100 when it has fewer) and no storage request; files found in the `url` host's folder: one file check per proof until one is found, and, when some are missing there, one listing of the upload directory; a site
with `previous_addresses`: one listing of each candidate's folder (it stops at its first file); files in another folder: one listing of the upload directory and one file check per proof and folder (on S3, one request each).
Once stored nothing is looked up or listed. Pinned by `Tests/Characterisation/PublishedIdentifiersTest` (a site moved to another host name, an upload after the move, a folder for the new host appearing later, a folder with another
name, recent posts with no files, files in several folders, a new site beside another site's folder, a store that cannot list its root, a failing lookup on a moved site, and a forged Host header),
`Tests/Unit/Storage/Files/FilesFolderChoiceTest` and `FilesFolderSettlerTest`, and `Tests/Unit/Install/WebInstallerTest`. A site that is already split across two folders is not served from both: the owner moves the files into
one (`docs/install/data_migration.md`). Known limits: a lookup that FAILS for a site that has not moved (the storage cannot be read) lets its next write go to the `url` host's folder without keeping the choice, so a transient failure on a site whose folder is named differently can split it; and a store that cannot list its root, with files in an unknown folder, puts an upload in the `url` host's folder, which a later request that can list finds as a proof and keeps, so such a site sets `file_path_host` by hand.

`path` and `host` can never be set; `uploadpath` always ends in a single `/`. The
former per-host `configuration/{host}.ini` file is no longer read (silently: the upgrade
notes in `docs/install/upgrade.md` tell sites to move its settings into `config.ini`), and
no installer writes one.

- Primary config: `configuration/config.ini` (INI format, gitignored)
- Environment variables come from the web server or the process environment. A `.env` file
  in the project root is loaded (with `vlucas/phpdotenv`) only by `Tests/_bootstrap.php`, i.e.
  under PHPUnit; the web front controller and the console do not read it.
- The Symfony kernel's `framework.secret` comes from `APP_SECRET` (a harmless default is used
  when it is unset; nothing uses it yet). It is deliberately not an `IDNO_*` variable: those
  are copied into the legacy config, which is saved to the database.
- Key settings: `account_removal_seconds` (the time one run of an account's removal works; clamped to 0 to 60% of `max_execution_time`; `docs/install/config.md`), `database`, `dbname`, `dbhost`, `dbuser`, `dbpass`, `event_queue`,
  `filesystem`, `uploadpath`, `site_secret`, `language` (the site's language: an administrator chooses it in the site settings (`/admin/`), or `config.ini` or `IDNO_LANGUAGE` sets it and the form shows it disabled; it governs the pages, feeds and JSON answers (`LocaleChoice::forRequest()`: a signed-in member's own language, then this, then the browser's, then English), `<html lang>` and a feed's `<language>` (`Language::htmlTag()`), mail and the queue worker's work, which runs in it, else in `en_US`, whatever the terminal says; unset, every visitor's browser chooses, as it always did; any locale identifier is honoured at run time, also one the form does not offer, and anything else is ignored). The old key `lang`, which only set `<html lang>`, is no longer read: set `language`, `trusted_proxies` (above),
  `geocoder_url` (the check-in form's place lookup: the address of a Nominatim `reverse` endpoint; unset is the public server's, empty is off) and `geocoder_search_url` (the address of its search; unset means the reverse address with `reverse` made `search`; boot or stored; see "The place lookup" (docs/agents/pages/content-editing.md)), `map_tile_url` (the tile address a check-in's map asks the viewer's browser for, `{z}/{x}/{y}` in it; unset is OpenStreetMap's public server, empty or anything but an `http(s)` address draws no map; read by the `map_tile_url()` template function, which does not redact it) and `map_attribution` (the credit shown when the tiles are not OpenStreetMap's; plain text; see "THE CHECK-IN MAPS" (docs/agents/pages/content-editing.md)), `session_path` (where PHP's session files are kept; with none, and none in PHP's `session.save_path`, `Idno\Security\SessionDirectory` chooses `IDNO_SESSION_DIR`, else `var/sessions/`, else a per-project
  temporary directory: see the SQLite bullet under "Kernel and services" (docs/agents/kernel-and-services.md)) and `invitation_lifetime_days` (stored: how long an invitation lasts, 14 by default)
- `event_queue = 'AsynchronousQueue'` enables the async pipeline (required for ActivityPub)
- `url` is a boot setting (`config.ini`, `config.json` or `IDNO_URL`; never stored in the database). The queue
  worker requires an explicit absolute one and refuses to start without it. Both installers write it: the web
  installer from the domain the person confirmed on screen (never the Host header unseen), `idno:install` from
  `--url`. A configuration written by hand, or made by an older installer, adds it by hand
- Sensitive files: `.env`, `config.ini`, `configuration/` — never commit these
