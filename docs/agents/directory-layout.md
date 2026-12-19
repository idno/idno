# Directory layout

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

## Architecture

Idno is a legacy PHP application running inside a Symfony 8 kernel (`Idno\Kernel`). The
legacy application (its services, router, page classes and templates) still does almost
all of the work; it is being moved onto Symfony step by step, keeping the site working.

```
index.php                      HTTP front controller (every web request)
bin/console                    Console (CLI) entry point (refuses to run under a web server)
idno.php, known.php            Aliases for bin/console (backwards compatibility)
Idno/
  Kernel.php                   Idno\Kernel: the Symfony kernel (MicroKernelTrait)
  Kernel/                      Cache directory and code fingerprint for the compiled container; DoctrineTrimPass,
                               MessengerTrimPass, TwigTrimPass; the installed plugins (InstalledPlugins, InstalledPlugin),
                               the autoloader of plugins outside the checkout (PluginAutoloader) and the check that a plugin's
                               code loads (PluginCodeCheck) and that each of its routes compiles (PluginRouteCheck); PluginListener (a plugin's container listener, called only while
                               the plugin is on) and RenamedEvents (the events' earlier names); Compiler/ (PluginAliasGuard: a plugin's alias of another id than its own is undone and the plugin left out; PluginContributionsPass:
                               a plugin that decorates a service or carries a tag the on-switch does not cover is left out;
                               PluginIsolationPass: a plugin whose services cannot be wired is left out; PluginListenerPass: a plugin's listeners through PluginListener, and
                               earlier event names renamed; PluginCommandPass: a plugin's commands kept for the console while the plugin is on). None of these is a service (CodeFingerprint::NOT_SERVICES).
                               Two that are: PluginGate (the interface that says whether a plugin is on; LegacyPluginGate answers it) and
                               BrokenPlugins (the plugins left out, with the reasons, read from the compiled container)
  Http/                        FrontController (what index.php runs); PluginRouteLoader (the routes of the plugins' controllers) and PluginRouteGate (a plugin that is not on answers as an address nobody registered: the fallback); ControllerAddresses (whether a controller's route takes an address in another method, so the route table is not asked for it); RedirectTarget (the redirect rule, static); TrustedProxies (the `trusted_proxies` setting and the one rule for whether a request is https, static: see "Configuration" (docs/agents/configuration.md)); Client/ (HttpClientFactory and
                               BoundedBody: the site's HTTP clients, see "Kernel and services" (docs/agents/kernel-and-services.md)); Page/ (SitePage, PageContext,
                               PageContextResolver, Upload and UploadState (an uploaded file as a controller reads it), SessionMessages, SiteAddresses, PageRedirect, PageEnded, PageNotModified, PageError, PageLifecycle, PageRequestListener,
                               PageExceptionListener, PageRenderer, PageDrawer, ExactShellDrawer, DrawnPage, AddedHeaders, ConditionalRequest, HttpDate, RoutedByLegacyTable: what a controller
                               that draws a site page carries, the lifecycle run around it, the answers to what it throws and
                               how it draws, see "Site pages, routed pages and legacy pages" (docs/agents/routes-and-site-pages.md)); Controller/ (the controllers of site pages:
                               HomepageController, with Home/HomePages, the one implementation of the home page, the feeds, the search
                               and the tag pages, and HomeStream, the interface of what it lists, see "Querying entities in new code" (docs/agents/kernel-and-services.md);
                               PermalinkController, with Permalink/PermalinkPages, the one implementation of a post's permalink, and Permalinks, the interface of what it asks the site;
                               ContentController, with Content/ContentPages, the one implementation of a content type's form and delete (for every content type registered with addContentEditRoute() and addContentDeleteRoute()), ContentEditing, the interface of what it asks the site, and Permalink/PostDeletion, the one rule of who may delete a post;
                               ShortlinkController and AnnotationController, with Permalink/ShortlinkPages and AnnotationPages and Annotations, the interface of what the annotation pages ask the site;
                               ProfileController, with Profile/ProfilePages, the one implementation of a member's profile page, Profiles, the interface of what it asks the site, and ProfileKinds with ProfileKind and ProfileKindLink (the kinds of page a profile address can name, which a plugin adds to);
                               MemberPagesController, with Member/MemberPages, the one implementation of the member's drafts page, and MemberLists, the interface of what it asks the site;
                               AdminController, with Admin/AdminPages, the one implementation of the administrator's About, Welcome, Statistics and Diagnostics pages, the site settings and the home page settings, and the version check's JSON, Admin/DiagnosticsChecks (which fact is a problem), SiteSettingsForm, Admin/ReleaseCheck and ReleaseVersion (whether a newer Idno exists), and SiteAdministration, the interface of what they ask the site;
                               ExtensionsController, with Admin/ExtensionPages, the one implementation of the plugins and themes pages, and Extensions, the interface of what they ask the site;
                               LegacyTablesController, with Admin/LegacyTablesPages, the one implementation of the page that lists and deletes the legacy tables an upgrade left (what it asks the site is in Idno/Upgrade);
                               MailSettingsController, with Admin/MailSettingsPages, the one implementation of the email settings and the test mail, MailSettings, the interface of what they ask the site, and MailTestResult, its value object;
                               PortabilityController, with Portability/PortabilityPages, the one implementation of a member's export page and the administrator's (the full archive's start, the four feeds), and JobQueue, the interface of what they ask of the queue;
                               AccountController, with Account/AccountPages, the one implementation of a member's own account pages (the settings, the tools page and the following page), and MemberSettings, the interface of what it asks the site;
                               FollowController, with Account/FollowPages, the one implementation of the follow bookmarklet, Follows, the interface of what it asks the site, FollowOutcome and ProfileCards (the people a page describes);
                               UsersController, with Admin/UserPages, the one implementation of the administrator's Users page and the user search, and Members, the interface of what it asks the site;
                               SessionController, with Session/SessionPages, the one implementation of the login page and the logout, and SignIn, the interface of what it asks the site;
                               CurrentUserController, with Session/CurrentUserPages, the one implementation of the current-user page (`/currentUser`), over the same SignIn;
                               RegistrationController, with Account/RegistrationPages, the one implementation of the registration page, Registrations, the interface of what it asks the site, and its value objects (RegistrationInvitation, RegistrationAdmission, NewAccount);
                               PasswordResetController, with Account/PasswordResetPages, the one implementation of the two password-reset pages, and PasswordResets, the interface of what they ask the site;
                               FileController, with File/FilePages, the one implementation of the page of a stored file (streamed), StoredFiles, the interface of what it asks the site,
                               and its value objects (FileLookup, ServedFile, FileCaching, the enum FileOutcome) and static helpers (ByteRange, FileStream);
                               SiteFilesController, WebfingerController, MentionSearchController and FormTokenController, with
                               Discovery/ holding the services of the small public endpoints and the interfaces of what they ask the site; WebmentionController; Webmention/:
                               WebmentionEndpoint (the one implementation of the webmention endpoint), WebmentionSources (what it asks about a mention's source) and
                               WebmentionTargets, the page an address is for a webmention, with its value objects (WebmentionTarget, ReceivedWebmention) and ReceivesWebmentions, and WebSubController with
                               WebSub/: WebSubCallbacks, Subscriptions and PendingList, the WebSub callback, see "Site pages, routed pages and legacy pages" (docs/agents/routes-and-site-pages.md))
  Console/                     Idno\Console\Application, the CLI application (see Entry points), and the
                               commands: UpgradeCommand, ImportMongoCommand, QueueWorkCommand, InstallCommand,
                               AdminCreateCommand, SetupLinkCommand, ConvertFieldCommand, FilesMoveCommand; PluginCommandLoader (the commands of the plugins that
                               are on, registered by PluginCommandPass) and CommandTranslator (what a command says, translated
                               when the site is there)
  Config/                      BootConfig, LegacyConfigLoader, SiteSettings (modern style, Symfony-wired), RenamedPlugins (a renamed bundled plugin's earlier name => its name now, applied to every list of plugin names)
  Legacy/                      Shims between the kernel and the legacy application (see below), among them
                               MessengerEventQueue (the site's queue), LegacyEventTrigger / LegacyUserContext and
                               the shims of the site pages controllers serve: ControllerPage (the current page of such a request),
                               BarePage, LegacyRoutedPages (routes the fallback to a routed action), LegacyPluginGate (whether a plugin
                               is on) (and Placeholder/, the placeholders of pages routed by the legacy table: AnnotationView, AnnotationDelete, AnnotationOtherLayout, PermalinkOtherLayout, ContentEdit and ContentDelete),
                               LegacyPageLifecycle, LegacyPageDrawer, LegacyHeaderReconciler (with HeaderQueue and PhpHeaders:
                               the headers of a site page), the adapters of what the controllers' services ask the site
                               (LegacyHomeStream, LegacyPermalinks, LegacyContentEditing, LegacyAnnotations, LegacyProfiles, LegacyMemberLists, LegacySiteAdministration, LegacyExtensions, LegacyJobQueue, LegacyMailSettings, LegacyMembers, LegacyMemberSettings, LegacyFollows, LegacySignIn, LegacyRegistrations, LegacyPasswordResets, LegacySessionMessages, LegacySiteAddresses, LegacySiteWriters, LegacyStoredFiles, LegacySubscriptions, LegacySiteIcons, LegacyWebfingerDirectory, LegacyMentionCandidates, LegacyWebmentionTargets, LegacyWebmentionSources, LegacyRecordResolver, LegacyRouteLookup with its value FoundRoute, LegacyIdentityAddresses)
  start.php                    Boots the legacy application for code that includes it (tests, scripts)
  Common/                      Legacy base classes (Entity, Page, Plugin, ContentType, Theme)
  Core/                        Legacy singletons & services (Idno, Config, Session, PageHandler, Webmention, ...); Tags (a tag as text: `clean()`, `texts()`, `url()`, pure)
  Storage/                     The storage interface (modern style): the RecordStore interface; the query
                               model (Criteria and Criterion/*, value objects parsed from the legacy search
                               arrays); RecordIndex (the query values, search text and columns a store
                               derives from a record); RecordDefaults
                               (what a store fills in: _id, uuid, siteid); InMemoryRecordStore, the reference
                               implementation the storage contract also holds to MySQL's behaviour;
                               MySqlSemantics (the rules MySQL applies by itself, in PHP: `created`
                               literals, upper-case text folding, the in-memory store's search);
                               what is engine-specific in Platform/ (Dialect, MySqlDialect for MySQL and
                               MariaDB, SqliteDialect, and SqliteConnectionSetup, the DBAL middleware
                               that sets up every SQLite connection);
                               ConnectionParameters (legacy database settings -> DBAL parameters) and
                               BootConfigConnectionFactory (gives the DBAL connection those parameters at runtime);
                               EntityRepository (entities on a RecordStore, with the legacy access rules),
                               EntityQuery (its query) and AccessContext (who is asking; FixedAccessContext
                               for tests); SchemaMigrator (runs the schema migrations in Migrations/)
                               and SchemaCatalog (the tables and indexed fields that exist);
                               JsonRecordStore, the RecordStore on the tables the migrations create, with TypeMap (a class's value in the `type` column),
                               AttributeTypeMap (the aliases the entity classes declare with
                               Attribute/AsEntity) and IdentityTypeMap (no aliases); RecordIndex::queryValues() is what a
                               query on a document field compares with, in that store and in memory;
                               IndexedFields (creates the indexes entity classes declare with
                               Attribute/IndexedField), EntityClassFinder (the classes of a directory that
                               carry those attributes) and DialectFactory (the container's Dialect);
                               CollectionDump (a collection's table as SQL, a few rows at a time, for the
                               export archive);
                               SettingsRecordStore, a RecordStore decorator that serves the collection
                               `config` (the site's configuration, ONE document) from the key/value table
                               `idno_settings` and every other collection from the store it decorates
                               (the container's RecordStore is one, over a JsonRecordStore);
                               Files/ holds the file store: FileStore (uploads on a Flysystem
                               filesystem, in the 1.x layout), StoredFile, FileStoreException and
                               FilesystemFactory (the filesystem from the boot configuration),
                               S3Filesystem and ObjectReader (the reads object storage takes one
                               request each: size and date, a range), and the move of a site's
                               files to another store (FilesMover, FilesMoveResult, FilesMoveTarget,
                               FilesPlace: `idno:files:move`)
  Queue/                       The queue of events on Symfony Messenger (modern style): the message
                               (QueuedEvent), its handler, the worker middleware (WorkerHygiene), the two
                               small interfaces they depend on (EventTrigger, UserContext), the decorator of
                               the transport that rides out a busy database (ResilientTransport), the
                               operator's view of killed workers' messages (AbandonedMessages) and the move
                               of the previous queue's records (LegacyQueueDrain), what the worker needs
                               between messages (EntityCache, StopWhenQueueIsEmpty, KeepFailedMessage) and the
                               check of the site's address (WorkerSiteUrl). See "The queue of
                               events"
  Identity/                    Which of the site's records an address names: RecordResolver (the interface), ResolvedRecord, SiteAddresses (the site's addresses: the current one and `previous_addresses`) over TargetHosts (the host, port and directory rules),
                               PublicIds (a record's published id, `mint()` and `find()`) and RecordRef; built by hand in config/services.php, not scanned (see "Record identity" (docs/agents/security.md))
  Cache/                       CachePoolFactory, the site's one cache pool (a static helper; see "The cache" (docs/agents/cache.md))
  Caching/                     PersistentCache, the old cache API (`Idno::site()->cache()`) over that pool,
                               for third-party plugins (legacy style)
  Mail/                        Mail on Symfony Mailer (modern style): MailerFactory (the mailer, from the stored
                               settings), MailTransportDsn (the settings as a DSN), SmtpTransportFactory, CramMd5Authenticator and InvalidMailSetting; MailDesign (the palette and text helpers of every mail), MailFailure (why a mail was not sent) and MailSettingsInput (the email settings form's checks): static and pure. See "Mail" (docs/agents/mail.md)
  Portability/                 Import and export (modern style): ArchiveExporter (the administrator's
                               archive), FeedExporter (RSS and WXR), WordPressImporter and BloggerImporter,
                               ImportedMedia and ImportedImages (the pictures of an import), SafeXml,
                               SettingsRedactor, ImportMode, PortabilityJobs (the jobs and their state), and the
                               five small interfaces its Idno\Legacy adapters implement (SiteFacts, FeedShell,
                               ExportState, ResultNotifier, PostWriter). See "Import and export" (docs/agents/portability.md)
  Templating/                  Template lookup and rendering (modern style): NavigationItem (one entry of a menu a plugin extends), TemplateCascade, TemplateLocator,
                               TemplateRenderer, SlotRegistry, the two engines (PhpTemplateEngine, TwigTemplateEngine with CascadeTwigLoader and
                               IdnoTwigExtension) and their helpers. See "Templates" (docs/agents/templates.md)
  Security/                    Passwords (the password service on symfony/password-hasher) and what lets Symfony Security know who is
                               making a request (modern style): SessionUser, CurrentUserSource, CurrentUserAuthenticator,
                               StatelessAuthentication, ApiSignatureVerifier, DeniedResponder, ForbiddenPage, CanWriteVoter (with SitePermission and SiteWriters), LoginThrottle, LoginAttempts, FormToken (with HexTokenGenerator and SessionTokenStorage: the session's one form token), LegacyBcryptPasswordHasher and NativeSession (the one owner of PHP's session, with SessionSettings, SessionDirectory and SessionDirectoryReport: where a file-session site keeps its sessions). See "Security architecture" (docs/agents/security.md)
  Install/                     The installation (modern style): the web installer of a site with no configuration
                               (InstallGateListener, WebInstaller, InstallPage), the step that creates the first
                               administrator (SetupGateListener, SetupToken, FirstAdministrator), and the pure pieces
                               the console commands share (ServerChecks, SiteAddress, DatabaseChoice, ConfigFile,
                               InstallPaths). See "Installation" (docs/agents/installation.md)
  Markdown/                    A post's Markdown form (modern style, NOT a scanned directory: nothing in it is a service):
                               MarkdownRequest (whether a request asks for it), FrontMatter (the YAML block) and
                               HtmlToMarkdown (the conversion). See "Markdown output" (docs/agents/templates.md)
  Translation/                 Translation without the gettext extension (modern style, NOT a scanned directory:
                               nothing in it is a service): CatalogueLoader (`.po`/`.mo` files into an array), PoFile/PoEntry (the reader
                               and writer of a `.po`), PluralRules, LocaleNegotiator (the locale of a request or console run) and the
                               catalogue tooling (CatalogueMerge, CatalogueCheck, PrintfFormat, ShippedCatalogues, CatalogueDomain,
                               SiteLanguages, SiteLanguage). See "Translation"
  Upgrade/                     The schema gate and the upgrade (modern style; runs while the legacy
                               application is NOT booted): SchemaState (what the database is: a
                               SchemaStatus), SchemaGate (whether the legacy application may boot),
                               ServerVersion (the MySQL/MariaDB floors), UpgradeRunner (one bounded step, or
                               a whole run), UpgradeGateListener (answers every request while the gate is
                               closed), UpgradeController (`POST /_upgrade/step`) and UpgradePage (the page);
                               PublicMessage (what may be shown to anyone), EnabledPlugins (which plugins
                               are enabled, read without the legacy application);
                               the copy of a 1.x database into the new schema: LegacyDataCopier (the
                               phases), its helpers LegacySource, RowWriter, ConfigCopier and DocumentCheck,
                               UpgradeLock (one process at a time) and UpgradeProgress (a value object);
                               LegacyTables (what a completed upgrade left: the legacy_ tables, the
                               rejects; deleting the legacy_ tables). See "The schema gate and the
                               upgrade", "Copying a 1.x database" (docs/agents/upgrade.md) and "The legacy tables" (docs/agents/upgrade.md);
                               Mongo/ is the import of a MongoDB site (MongoImporter, MongoSource and
                               ExtMongoSource on the mongodb extension, MongoDocument, ChunkStream,
                               ImportRecordDefaults): see "Importing a MongoDB site" (docs/agents/upgrade.md)
  Entities/                    Core entity types (User, BaseObject, File, AccessGroup, etc.)
  Pages/                       The placeholders Entity\View and User\View (the route table's classes for the permalink and the profile) and
                               `Session\Login`, a class of static helpers kept for plugins; every page that moved to a controller (Http/Controller/) is gone from here
config/                        Kernel configuration: bundles.php, services.php, routes.php,
                               packages/ (framework, monolog, doctrine, twig), routes/test/ (test-only routes),
                               services_test.php (test-only services)
var/                           The compiled container (var/cache/); must be writable by the web server
                               (or set IDNO_CACHE_DIR). Also var/sessions/, the private directory of a
                               file-session site's own sessions (`Idno\Security\SessionDirectory`: IDNO_SESSION_DIR,
                               else var/sessions/, else a per-project directory under the temporary directory; 0700,
                               collection on; not made by the console). config/, bin/, var/ and Tests/ each hold a
                               deny-all .htaccess; none of them may be served (see Code Style)
data/                          Where an SQLite site's database file lives (data/idno.sqlite): only its
                               deny-all .htaccess and readme.txt are tracked; never served (see Code Style)
languages/                     The core's translation template (`source/idno.pot`) and catalogues (`<locale>/LC_MESSAGES/idno.po`); `checks/` holds the
                               allow-lists of the catalogue checks (`same-as-english.txt`, `same-as-english.<locale>.txt`: one string for each line).
                               `glossary.csv` is the translators' glossary: one row for each recurring term, with a note and a column for each
                               language (the word that language uses for it). Each language of `SiteLanguages::LOCALES` has a `<locale>/` here
                               (`sw_KE/` is Kiswahili, `es_ES/` is Español, `fr_FR/` is Français, `de_DE/` is Deutsch, `nl_NL/` is Nederlands, `ja_JP/` is 日本語, `ko_KR/` is 한국어, `ms_MY/` is Bahasa Melayu, `zh_CN/` is 简体中文) and in each translated bundled plugin's `languages/`.
                               A bundled plugin keeps its own `languages/` the same way. Denied over HTTP on Apache by its `.htaccess`; the other server samples serve it, which is harmless (see "Translation" in docs/agents/templates.md)
templates/                     Templates (Twig for web pages and mail, `.tpl.php` for the other types), one directory per template type: `default` is Idno 2026, the built-in
                               look (also the fallback of every type); `classic` the entity templates of the look it replaced, which
                               feeds, JSON, Markdown, ActivityPub, KML and mail still draw, with a copy of each `default` file they reach (never selectable); `rss`, `json`, ...
css/, js/                      The shipped style sheets and scripts: Idno 2026's (`css/idno-2026.min.css`, `js/idno-2026.min.js`, built by Vite from
                               `frontend/`) and the service worker (`js/service-worker.min.js`, built by Grunt from `js/src/ServiceWorker.js`).
                               `Tests/Unit/Templating/StaticAssetsTest` (which also fails for a template that calls a global of a script nothing loads: `Template`, `ImageTools`, `EXIF`, `Modernizr`) fails for a shipped file that
                               nothing names (its `KEPT` list needs a reason for each exception) and for a template that names a file that is not there
frontend/                      The sources of Idno 2026's style sheet and script (Vite, Tailwind CSS, Tiptap, Alpine) and their npm
                               files; built into css/idno-2026.min.css and js/idno-2026.min.js (committed, `npm --prefix frontend run
                               build`); denied over HTTP like config/ (see Code Style)
IdnoPlugins/                   First-party content & feature plugins. In any plugin, the classes under Http/, Console/ and
                               Service/ are services of the container (see "Plugin services" (docs/agents/kernel-and-services.md));
                               LegacyPages/ (off by default) serves 1.x plugins' Idno\Common\Page classes, its dispatcher in Router/
ConsolePlugins/                The always-on commands BuildLanguage, Example, Export and GhostExport (each `<Name>/Console/<Name>Command.php`, a container
                               command); old-style third-party console plugins (`<Name>/Main.php`) still load from here
Themes/                        Third-party themes only (a directory of template overrides with a theme.ini): Idno 2026 is
                               built in, not a theme. The `theme` setting `Twenty26` (Themes::BUILT_IN) and a retired name
                               (Themes::RETIRED) are resolved to no theme at load (Themes::resolve()); a retired name is
                               saved as no theme, and the admin told, when an admin next loads a page
                               (Themes::announceRetiredTheme()); `Twenty26` is never saved or announced; a theme pinned in
                               config.ini or the environment is never saved or announced, only resolved. Plugins and themes
                               are discovered only in IdnoPlugins/ and Themes/ under the project root (and, for plugins, in the
                               IdnoPlugins/ of the directory the boot-only `external_plugin_path` names, and in the folders the
                               boot-only `directloadplugins` names, in that order: Idno\Kernel\InstalledPlugins)
                               (no per-host directories)
Tests/                         Unit (Tests/Unit, dependency-free), kernel (Tests/Kernel), console commands (Tests/Console), Support (Tests/Support: PrivateSiteTestCase, RedrawnPage),
                               Templating (Tests/Templating: the golden pages), storage (Tests/Storage,
                               with the contracts in Tests/Storage/Contract), upgrade (Tests/Upgrade, on
                               private 1.x databases), the MongoDB import (Tests/Import, with its fixture captured
                               from the removed MongoDB backend and the importer's contract) and black-box characterisation tests;
                               Tests/Fixtures holds test-only controllers, a command, a service and DBAL
                               middlewares;
                               Tests/rig/ is the local test rig (and mongo-import.sh with its Dockerfile,
                               the import's test in Docker), Tests/build/ the CI configs and router
```
