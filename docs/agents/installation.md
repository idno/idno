# Installation

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

### Installation

A site is INSTALLED when it has a configuration: `BootConfig::isDefault()` is false, which
`LegacyConfigLoader` decides: a `config.ini` or `config.json` was read (in `configuration/` or the
project root), or the merged configuration names a `database` (a container configured by `IDNO_*`
variables alone, or `IDNO_DATABASE_URL`, is installed and never offered the installer). On a site that
is not installed `Idno\Kernel::boot()` stops after the container: the schema gate is not asked, nothing
connects, the legacy application is not booted, and `Kernel::installed()` is false. The installation
is `Idno\Install\` (modern style, a scanned directory); it replaced the standalone `warmup/` scripts,
`Idno\Core\Installer` and the onboarding pages (`/begin/*`, `shell/simple`), which are gone. Only
`warmup/webserver-configs/` remains (the sample server configurations and `config.ini.template`).

There are three ways in, with one result (a configuration file, the tables, ONE administrator):

- **The web installer.** `Idno\Install\InstallGateListener` (`kernel.request`, priority 310) acts only
  in a kernel that boots the legacy application and is not installed. It answers `/` (and `/index.php`;
  GET, HEAD, POST) with `WebInstaller::handle()`, a GET or HEAD for a page anywhere else with a 302 to
  the base path's `/` (never a relative redirect: the old `./warmup/` looped), and anything else with a
  503 `text/plain` `Idno is not set up yet.`. The installer has NO address of its own, so it works on a
  server whose URL rewriting does not, and "inaccessible once installed" is exact: with a configuration
  the listener does nothing, for every address and method, and `/` is the site's home page. A site
  whose configuration FILE exists but cannot be read or is empty (`InstallPaths::existingConfigFiles()`)
  is not offered the installer: every request gets a 503 that says the file cannot be read, with the fix.
  `WebInstaller` keeps nothing on the server between its steps (what a step accepted travels forward in
  hidden fields) and writes nothing before the last one:
  1. "Checking your server" (`ServerChecks::run()`, pure, from facts the caller gives): PHP 8.4, the
     extensions (`ServerChecks::EXTENSIONS`, and one of `DATABASE_EXTENSIONS`), `configuration/` and
     `Uploads/` writable (fail), `data/` writable (fail, or a warning that disables the SQLite choice
     when `pdo_mysql` is there), the kernel's cache in a temporary directory (warn), a base path (fail:
     Idno is installed at the top of a domain), HTTPS (fail; a warning on `localhost`, `127.0.0.1`,
     `[::1]`, `*.localhost`, `*.test`: `SiteAddress::isLocal()`). HTTPS is the connection or
     `X-Forwarded-Proto: https` (`WebInstaller::secure()`: a rule of the installer's own, not `Page::isSSL()`'s and not `TrustedProxies`: any `HTTPS` value but `off`, the first entry of a comma list in `X-Forwarded-Proto`, no port test). Every failure
     is a `CheckResult` with what it means, the fix and, where there is one, the command. URL rewriting
     is checked by the page's script, which fetches `js/canary.js` (the rewrite rules of `.htaccess`,
     `warmup/webserver-configs/htaccess.dist`, `nginx.conf`,
     `docker/caddy/Caddyfile` and both routers answer it with `js/idno-2026.min.js`; no rule leaves a
     404; `Tests/Unit/Install/RewriteCheckTargetTest` pins one existing target in every configuration
     and `DeniedPathsTest::testTheInstallersRewriteCheckIsAnsweredWithTheLooksScript` the answer) and
     posts the result with the form (`rewrite` = `fail` stops the step); without JavaScript it is not
     checked. The same script asks for `Uploads/readme.txt` (`UploadFolder::PROBE`): an answer that holds
     the file's marker (`UploadFolder::PROBE_MARKER`; a missing file is answered by Idno's own page, which
     does not) means the web server hands out uploaded files without the file page's access rules, and
     `uploads` = `served` stops the step with the rule to add for each server.
  2. "Your site": a name (required: `InstallForm::siteProblems()` asks again when it is empty) and a DOMAIN (`SiteAddress`: read from the Host header, shown, corrected by
     the person; a host name or IP with an optional port and nothing else). The address written is
     `https://<domain>/` (`http://` only for a local name). This is how an installer-made site gets its
     `url` without trusting the Host header: the person confirms it on screen before it is written.
  3. "Where should Idno keep your site?": SQLite (preselected, "a file on this server") or MySQL or
     MariaDB (name, user, password, server; the server may be `host:port`, written as `dbhost` and
     `dbport`). The database is asked LAST so that its password is posted once and never printed.
     `save()` then, in this order: every check again; `DatabaseChoice::type()` (MongoDB refused with
     the message that names `idno:import:mongo`); `ConfigFile::assertWritable()` on what would be
     written, BEFORE anything is created; `DatabaseChoice::params()` (MySQL: the server must be a host name or an address and the
     database's name hold no `;`, `=` or space, since both become parts of the driver's connection
     string; it connects through `DatabaseChoice::connection()`, the site's connection for those
     settings EXCEPT that `LOCAL_INFILE` is off and connecting gives up after `CONNECT_SECONDS` (5): the
     server is whatever a visitor of an uninstalled site typed, and a hostile one could otherwise ask
     the driver for any file the web server can read. Never give an installer
     `ConnectionFactory::forConfig()` for a candidate database. A failure is a
     `DatabaseConnectionFailed` carrying one of `connectionProblem()`'s fixed sentences, never the driver's text: the
     command line shows that sentence, and the web installer, which anyone may reach, shows ONE sentence for every
     failure to connect (`WebInstaller::connectionFailed()`: nothing on the page tells an unreachable host from a refused
     password or a missing database, so the installer is no probe of the server's network) and logs the reason on
     `upgrade` (`InstallerSchemaTest::testTheWebInstallerSaysTheSameWhateverTheConnectionFailureIs`; the time an
     unreachable host takes, up to `CONNECT_SECONDS`, still differs); SQLite: creates the directory and an empty file last and opens it with
     `SqliteConnectionSetup`); `DatabaseChoice::inspect()` (a `SchemaState` on the candidate settings:
     a database the upgrade would refuse is refused here with the upgrade's own `PublicMessage`; one
     that already holds an Idno site is never overwritten (the upgrade takes over) and is ADOPTED only
     with the form's `use_existing=1` AND the code of `Idno\Install\InstallCode`. The same code is asked for
     ANY web install, a new site on a database of the visitor's choosing included, when the server shows an
     earlier site: `Idno\Install\EarlierSite::signs()`, the one rule, read from the folders before anything
     is created and never from the request: an SQLite file that is not empty anywhere under `data/`, any file
     under the upload folder but its shipped `readme.txt` and `.htaccess`, any file in `configuration/` but the
     shipped `.htaccess` and the code itself (the shipped names compared ignoring letter case, and a stray `.DS_Store` or
     `.gitkeep` never a sign) (`EarlierSiteTest`, and over HTTP for each sign with and without
     the code, and a MySQL server of the visitor's that does not avoid it:
     `WebInstallFlowTest::testASignOfAnEarlierSiteMakesAnyInstallAskForTheCode`). A checkout as shipped asks
     for none. A site whose data is only remote (a MySQL server, an `s3://` upload path) leaves no sign on this server's disk, so the
     web installer cannot tell it from a new site: its lost configuration must be restored before the site is reachable again. Without the code the step writes nothing but that code, a random 32-hex value in `configuration/install-code`
     (`InstallCode::relativePath()`, mode 0600, an exclusive create, refused by every shipped server
     configuration), which the page asks for by its path from the project and the command to read it. The
     code is proof of access to the server's files: a site whose configuration file was lost is an
     uninstalled site to anyone, and adopting it writes its `url`, so without the code a stranger could
     point a site's reset links, ActivityPub ids and IndieAuth endpoints at their own host. It is compared
     with `hash_equals()` (spaces and letter case ignored), lasts `InstallCode::LIFETIME` (an hour, by the
     file's modification time), is not replaced while valid (a visitor reaching the page again does not
     invalidate the code being read at the server; an expired one is replaced ONCE: under an exclusive lock on
     the file, read again under it, so requests at the moment it expires keep the first replacement; a
     `configuration/` that is not there is created, 0755, with a `Require all denied` `.htaccess`), is removed once the
     configuration is written, and is never printed, logged, put in a cookie or in an address. On the
     adoption page the domain is a visible field beside the code (it was read from the request's Host in
     step 2), so the address written is the one the code's holder confirms. `InstallCode` and `SetupToken`
     are separate (other files, 32 against 64 hex characters, neither accepts the other's value). The
     command-line installer needs no code (`--use-existing`), and a NEW site on an empty database none); `ConfigFile::build()` and `writeOnce()` (an exclusive create of
     `configuration/config.ini`: false, nothing changed, when any configuration file exists or
     appears, so a double submit or a second tab changes nothing); `SetupToken::issue()` with the value
     of the browser's `idno_install` cookie as the token, and the `idno_setup` cookie carrying the same
     value; a 303 to `/`. A failure removes the SQLite file this request created, and a message never
     holds the server's own path (a file is named from the project). What cannot be shown (an exception
     while the database is read, a marker that cannot be written) is logged on the Monolog channel
     `upgrade`, wired by name as for `Idno\Upgrade` and for the same reason: the site's logger does not
     exist yet.
  The web installer takes NO path from a request (the SQLite database is always `data/idno.sqlite`,
  uploads always `Uploads/`: an uninstalled site is reachable by anyone), a field that is not a string
  is empty (`InstallForm`), and a form is accepted only with the token of the `idno_install` cookie
  (`WebInstaller::fieldFor()`, a double-submit token; `SameSite=Strict`). Do not add a disk path the
  visitor chooses.
- **The setup step.** Whoever arrives first may install a NEW site on a server as shipped (no code to paste; where
  the server shows an earlier site, or to adopt a database that holds one, `InstallCode`, above), but only the browser that did can create the administrator. `SetupToken` writes the marker
  `configuration/setup-pending` (JSON: the SHA-256 of a random token, and the site's name; never the
  token) and the browser holds the token in the cookie `idno_setup` (HttpOnly, `SameSite=Lax`, Secure
  on HTTPS, thirty days). Between the configuration and the tables the upgrade page runs as for any
  site. Then `Idno\Install\SetupGateListener` (`kernel.request`, priority 290, after the upgrade gate's
  300) acts while the legacy application is booted AND the marker exists (one `stat` a request, no
  statement, once the marker is gone). It accepts the `idno_setup` cookie or, with the same value, the
  installer's `idno_install` cookie (the browser has only that one when the installer's last response
  never reached it: a double click on the button), and then gives it the setup cookie. If the site has an administrator already (an existing database
  was chosen) it removes the marker and lets the request through (a marker it cannot remove, written by `idno:setup:link` run as
  another user in a folder the web server cannot write, costs that lookup on every request: `SetupToken::clear()` says so and the
  listener logs one warning a process naming `rm configuration/setup-pending`; `Tests/Unit/Install/SetupGateListenerTest`); a browser whose cookie matches gets
  "Create your account" at `/_setup/` (any other page is redirected there), and its POST (name,
  username, email, a password of at least `AdministratorDetails::PASSWORD_LENGTH` (`Passwords::MIN_LENGTH`, 10: the one minimum every form that sets a password uses) characters typed
  twice, the form's own token `SetupToken::fieldFor()`) creates the administrator through
  `Idno\Install\FirstAdministrator` (an interface; `Idno\Legacy\LegacyFirstAdministrator` is the
  adapter: it refuses when an administrator exists, gives the site its name, `from_email` and closed
  registration, and triggers `site/firstadmin`), removes the marker, signs the browser in and
  redirects to `/admin/welcome/` (`AdminController::welcome()`: what to do next;
  every link on it is followed by a test); everyone else gets a 503 "This site is being set up" for
  every address and method. `GET /_setup/<token>` with the marker's token (the link `idno:setup:link`
  prints) works ONCE: it makes a new token, which only that browser gets, so the one in the link (and
  in any server log) is dead. The account form's work runs under an exclusive lock on the marker
  (`SetupToken::exclusively()`): two submissions make one administrator, and the second is sent to sign in. "Closed for ever" means: once the site has an administrator the
  marker is gone and `/_setup/` is an ordinary missing page; nothing else creates the FIRST administrator.
  The registration page (`Idno\Http\Controller\Account\RegistrationPages`) NEVER makes one by itself: on a site with no user it refuses (a redirect to the
  home page), and it makes an administrator only from a STORED invitation that says so (see "Security" (docs/agents/security.md), "Invitations and
  registration"), never from anything in the request. The home page (`HomePages`, which `HomepageController`, the feeds, the tag pages and the deprecated
  `Idno\Pages\Homepage` share) on a site with no user answers 503 with the same "being set
  up" page (a hand-written configuration with no marker), so there is no window in which a stranger
  becomes the first administrator.
- **The command line**: `idno:install`, `idno:admin:create` and `idno:setup:link` (see "Console
  commands"), and a hand-written `config.ini` or `IDNO_*` environment followed by `idno:upgrade` and
  `idno:admin:create`.

The pages (`InstallPage`, static) are self-contained documents built in PHP as `UpgradePage` is: inline
style and script with a per-response nonce and a Content-Security-Policy, no image, font or external
request, light and dark, a label for every field, the error beside its field and in a `role="alert"`
summary, every value escaped, a password never printed. Every response is `no-store`.

**The installer's language.** Every page is drawn in the visitor's language, and `<html lang>` says which. The installer runs while the legacy
application is not booted, so the site's `Language` service does not exist: each public `InstallPage` method that draws a page takes a
`Idno\Templating\TemplateTranslation` first, and the callers (`WebInstaller`, `SetupGateListener`, `InstallGateListener`) build an
`Idno\Translation\StandaloneTranslator` for the request with `StandaloneTranslator::forBootConfig()`: the language the boot configuration names
(`language` in `config.ini`, or `IDNO_LANGUAGE`), else the first language of the browser's `Accept-Language`, by weight, that the core catalogue serves (`LocaleChoice::forRequest(null, $boot, $header, LocaleChoice::servedBy($languages))`; `en` listed before one means English), else English.
It reads the core catalogue (`languages/<locale>/LC_MESSAGES/idno.po`, under `InstallPaths::root()` for the web installer and the kernel's project
directory for the setup step) from the file alone: no database, no site settings, no plugin and no logger. The request's value is untrusted and only
chooses among the catalogues the project ships: it is used only when it is a locale identifier (`LocaleNegotiator`: the pattern, 35 characters, a
header of over 1000 bytes ignored), `CatalogueLoader` checks the locale again before it builds a path, and the page's `lang` is the locale the request
asked for once it is known to be a locale and a catalogue of its language with something in it is there (`StandaloneTranslator::locale()`; English when none is,
including a catalogue that cannot be read), and nothing else of the header is printed. The installer logs nothing of it. A translation that does not fit
its values is the English text, and a translation is text: every sentence of a page is escaped (`InstallPage::text()` for the content of an element,
`e()` for an attribute and for every value), never printed raw. `HomePages` draws the "being set up" page with the site's own translation.
The language is not carried into the site: the installer writes no `language` setting, so a new site follows the browser until its administrator
chooses one. The command-line installer and `idno:admin:create` stay English.

What the installer's value classes (`ServerChecks`' `CheckResult`s, `AdministratorDetails`, `InstallForm`, `DatabaseChoice`, `ConfigFile`,
`SetupToken`, `EarlierSite`) say to a visitor is an `Idno\Translation\Message`: `Message::of('English text with %s', $value)` (a literal, which
`build-lang` extracts; a value may be a `Message` too), shown by the page with `translated($translation)` and by a terminal with `english()`.
A failure that may be shown is an `InstallProblem` (a `ConfigurationException` whose message is the English sentence and whose `message()` is the
`Message`); `Message::verbatim()` is for words that are no sentence of ours (the upgrade's own refusal texts, a library's message), which no
catalogue holds. A list of messages is `Message::joined(...$parts)`: each part is joined to the ones before by the translatable `%1$s, %2$s`, so
a language sets its own separator (the English text is `a, b, c`). A count in a sentence is a `plural()`.

The safety rules, kept from the old installers and pinned by `Tests/Unit/Install/`: the name of an
SQLite database file must match `ConnectionParameters::SQLITE_FILE_NAME` (`DatabaseChoice::sqlitePath()`
refuses a quote, a control character, a `..` segment and any other name, touching nothing; the suffix
`.sqlite` is the one every shipped web-server configuration refuses to serve and PHP never executes,
and `ConnectionParameters::fromLegacyConfig()` applies the same rule to any configuration);
`ConfigFile::assertWritable()` refuses a value containing a quote, a control character or ending in a
backslash, naming the setting and never the value (values are written inside single quotes; the
property test is in `InstallerDatabaseTest`), and `build()` fills the template in ONE pass; a setting
with no value (`url`, `dbport`) has its line left out; the value written for SQLite is exactly `sqlite`
(`Sqlite3` in a configuration means MySQL); no installer loads SQL (the upgrade creates the tables) or
changes a file's mode or the root `.htaccess`. Both write the upload folder's own `.htaccess`
(`Require all denied`, `UploadFolder::protect()`, never over one that is there): the web installer always
(`Uploads/`), `idno:install` when the folder is inside the project (and it says the web server must refuse it). An SQLite site set up from the command line has files owned
by that user: `idno:install` and the import command print `DatabaseChoice::sqliteOwnershipNotes()`.
`ext-pdo_mysql` and `ext-pdo_sqlite` are Composer `suggest`s.

The configuration file a NEW site gets names the folder of its files, `file_path_host` (the host of the address written, `SiteAddress::filesFolder()`), so that the folder keeps its name when the site's address changes
(`docs/agents/configuration.md`, "The site's host and its files' folder"). A site that takes over a database that holds a site (`use_existing`) is not given one: the settings it holds, or its files, say where they are.

Tests: `Tests/Unit/Install/` (`InstallPageTest`: the pages in a language of the test's own, `qaa`, from `fixtures/languages/`; `InstallPiecesTest`, `InstallerDatabaseTest`, `WebInstallerTest`: the
installer driven with `Request` objects on a temporary root: each step, the last step's writes, a
second submission, a missing token, MongoDB, arrays for strings, hostile values, nothing left behind,
an existing database never removed and adopted only with the install code: wrong, expired, used, a double
submit, the code and the setup token kept apart; `UploadsDeniedTest`), `Tests/Install/WebInstallFlowTest` (over HTTP, a site of its own
through `UninstalledSiteTestCase`: every address of an unconfigured site, the whole flow to a
signed-in administrator, a stranger at each stage (every method, a method override, API and bearer
headers, the upgrade step), a stranger and the owner at a database that holds a site with no configuration (only the
code's holder adopts it, nothing else is written, the code file is never served), a double click on the last step and on the account form, the ready page's links, the step gone afterwards,
the lost cookie and the console's link, an unreadable configuration, a hand-written configuration and
`idno:admin:create`, `idno:install` unattended) and `Tests/Kernel/InstallerSchemaTest` (the MySQL side;
skips on SQLite). Those sites keep what an installation writes in a temporary directory: in the TEST
environment only, `config/services_test.php` builds `BootConfig` and `InstallPaths` through
`Tests\Fixtures\InstallRoot`, which uses the directory `IDNO_TEST_INSTALL_ROOT` names when it is set
(never in production: there the root is the project directory).

- OBJECT STORAGE. `uploadpath` may be an `s3://bucket/prefix` path (`IDNO_UPLOADPATH`, `--upload-path`). `Idno\Install\ObjectStorageChoice` normalises it, and `idno:install` and the web installer probe the store (`FilesCheck`) before they write anything: a failed probe writes nothing, and the command line says the reason while the web page says only that the storage could not be used (the reason is in the error log). There is no Uploads folder to create or protect, and the check list says that files are kept in object storage. The access key and secret are never written by Idno: they stay in `config.ini` or the environment, and the command says so at its end. The web installer takes the path from the boot configuration only, never from a request. Tests: `Tests/Install/WebInstallFlowTest` (the fake store runs on `Tests/Support/fake-object-store-router.php`).
