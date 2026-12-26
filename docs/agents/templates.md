# Templates, Markdown output and translation

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

#### Templates

`Idno\Templating` (modern style, a scanned directory) finds and renders templates; `Idno\Core\DefaultTemplate` (over
`Idno\Core\Bonita\Templates`) is the adapter every page and plugin calls, and delegates to it. The classes:

- Excluded from the scan in `config/services.php` and wired there, public: `TemplateCascade`, `SlotRegistry`, `TemplateRenderer`,
  `TwigTemplateEngine`, `CascadeTwigLoader`, `TolerantTwigCache`, `TwigCacheWarmer` and `IdnoTwigExtension` (the adapters `Idno\Legacy\LegacyTemplateTranslation` and `Idno\Legacy\LegacyTemplateHelpers` are wired
  there too, the latter under the interface `Idno\Templating\TemplateHelpers`); `TemplateName`, `TypeChain` and `LocatedTemplate` are value objects and static helpers.
- `TemplateName::normalise($name)`: a leading `_` followed by letters, digits and slashes is removed, then a name that
  holds `..`, a character outside `[a-zA-Z0-9/_-]` or is empty is `null` (refused); a template type is checked the same way
  (`TemplateName::isSafe()` is the check without the strip). The pattern ends in `$`, so a trailing newline passes (it names no file).
  A template TYPE is stricter: exactly one segment, `/\A[a-zA-Z0-9_-]+\z/` (`TemplateName::isType()`, `normaliseType()`), because a type is a
  directory name and `classic/` is the directory `classic` once the path is built. It is enforced wherever a type is accepted:
  `Templates::setTemplateType()` and `templateTypeExists()`, `TemplateLocator::locate()` and `typeExists()`, `TypeChain::for()` (empty
  for a non-type) and `selectable()`; a slash in a `?_t=` value (`classic/`, `CLASSIC/`, `/classic`, `default/`, `rss/`) asks for no type.
- `TypeChain::for($type)`: `default` and `modern` (in any letter case) are `['modern', 'default']`; any other type is `[$type, 'classic',
  'default']`. No core or bundled directory has a `modern` type: it is there so that a third-party plugin's or theme's `templates/modern/`
  files (written for the Twenty26 theme, whose `modern` type Idno 2026 replaced) still win on web pages for one release; the first
  `modern` file a process draws logs ONE `warning` line, `Deprecated: the template <path> is in a `modern` template directory...`
  (`TemplateRenderer`, with the logger as a closure: the site's logger needs the legacy application; the "already logged" state is
  shared by the copies `withSlots()` makes), so one line a request; removed in 3.0 (the registration line below has a flag of its own, so neither
  hides the other). `classic` holds the entity templates of the look
  Idno 2026 replaced (the old Bootstrap-era `default` ones): feeds, JSON, JSONP, JSON Feed, Markdown, ActivityPub, KML and mail reach them by falling back
  from their own type, before `default`, so what they contain is what it was; a web page never draws `classic`. `classic` also holds a
  copy of every `default` file those types reach by name from there (the syndication buttons, `forms/token`, `forms/action`, the annotation
  and profile partials, `pages/home/nocontent`, the output of a few form controls, the entity templates of Media and StaticPages): the
  original in `default` is the web page's (a Twig file) and may be changed, the copy is what a feed draws.
  `Tests/Unit/Templating/NonHtmlReachTest` works out, from the file system, the closure of template names each non-HTML type reaches:
  it starts from the type's own directory, `entity/<Class>` for each `#[AsEntity]` class, `entity/default` and the helper methods'
  names, follows the string literals passed to `draw()` (a literal prefix followed by `.`, as in `draw('content/syndication/icon/' . $service)`,
  stands for every template of any type under it) and resolves each name through the type's chain. It asserts that no file under a
  `default` directory is reached (so a bundled plugin that adds a `default` file under such a prefix fails it until the file is copied),
  and, starting also from the string literals passed to `extendTemplate()`, `prependTemplate()`, `replaceTemplate()`,
  `extendTemplateWithContent()` and `drawPage()` in PHP outside the templates (and from the one name listed in the test as drawn through
  a `template` input), that every `classic` file is reached. The URL shell overrides (`/admin/` and `/account/` draw `settings-shell`)
  apply to web pages (the `default` type) and to `jsonp`, in any letter case: a JSONP page is a script any site can load, and these
  pages hold the account's and the site's settings, so they stay the HTML settings shell. Any other type, `?_t=json` included, draws the shell
  of its own type (`Tests/Characterisation/SettingsPagesJsonTest`). `selectable($type)` is
  false for `classic` (in any letter case: `CLASSIC` is the directory `classic` on a file system that ignores case, and
  `Templates::setTemplateType()` and the `?_t=` check both refuse it) and for anything that is not one segment; `requestable($type)` is
  `selectable()` less `email` and `email-text` (any letter case): a REQUEST (`?_t=`, in `Page::init()` and
  `DefaultTemplate::autodetectTemplateType()`) never selects a mail type, because a plain-text mail is not escaped and a web page drawn from it
  would print text as markup, while code (the mail sender's `setTemplateType('email')`) still can (`BuiltInLookTest::testAMailTypeCannotBeRequested`); `setTemplateType()` of `default` or `modern` in any letter case stores `default`
  (`getTemplateType()` never returns `modern`: a plugin that tested for it tests for `default`), so `?_t=modern` is the default type. What a
  third-party plugin registered for the type `modern` (`extendTemplate(..., 'modern')`, `replaceTemplate(..., 'modern')`) is applied to a web page
  draw too, INSTEAD of the `default` ones for a name that has any `modern` registration (a page applied the registrations of `*` and `modern`
  or of `*` and `default`, never both: `TemplateRenderer::slotTypes()`), with one deprecation line of its own a process, logged only when a
  registration for `modern` was applied (not by a draw without replacements that ignored a replacement, nor for a name with none); `Tests/Kernel/TemplateTypeNameTest`. A third-party plugin's `default/<entity template>` override no longer changes a feed or a mail for a name `classic` has: `classic` is
  tried before every directory's `default`.
- `TemplateCascade` (container service, public, shared; core's directory is `%kernel.project_dir%`): `addBase($dir)`
  puts an existing directory that is not listed yet FIRST, `bases()` lists them with core always last, `coreDir()`,
  `generation()` (changes with each directory added), `isFile($path)`: whether a path is a file, asked of the disk ONCE and remembered (the
  locator and the Twig loader ask about the same paths, and each answer is a system call: a page drew about 702 of them for its 26 Twig
  templates, 26 for each, before the answers were shared; the extension set-up that the first function call forced cost 135 us and 117 more classes before the functions became methods), until a directory is added (`addBase()`) or `forgetFiles()` is called (which also changes `forgotten()`, the number the Twig loader reads to drop its resolved names) (the locator
  calls it when it empties its own answers, so a forgotten answer is looked up on the disk again); it holds at most
  `TemplateCascade::REMEMBER_LIMIT` paths and is emptied when it passes. A file created after its path was asked about is not seen until then,
  as for the locator's answers (`Tests/Unit/Templating/EngineCostTest`).
  Filled at run time by the plugins and the theme (`Bonita\Main::additionalPath()` forwards to it), never from the
  container's configuration. A command-line process has core's directory too (it is the cascade's, not added at boot).
- `TemplateLocator::locate($name, $type, $fallbackToDefault = true)`: the order is the type, then the base, then the format:
  for each type of the chain, for each base, `<base>/templates/<type>/<name>.html.twig` (`.txt.twig` for `email-text`; only
  the types `default`, `email` and `email-text` have Twig files, `TemplateLocator::TWIG_EXTENSIONS`; the feed, JSON, JSONP, JSON Feed,
  Markdown, ActivityPub and KML types are `.tpl.php` only, whatever Twig file of their name exists) and then `<name>.tpl.php`, as a `LocatedTemplate`
  (`path`, `engine` `php` or `twig`, `type`, `base`, `logicalName` `<type>/<name>.<ext>`), or null. So a third-party
  `.tpl.php` override in a plugin or theme still beats a Twig file of the same name and type in core, and within one directory
  Twig wins. Every file it looks for is asked of `TemplateCascade::isFile()`. The answers are remembered (type, name, fallback) until the cascade's `generation()` changes: the files of a directory do not
  change while a request is served, and an ordinary page draws the same names again and again, each look-up a file-system check per directory,
  type and format (measured: the Twig check alone made a locate about twice as slow; remembered, a repeat costs a fraction of a microsecond).
  The Twig candidate is offered only when `CascadeTwigLoader::isLogicalName()` (the one predicate) accepts its logical name: a name with a
  leading or doubled slash (`TemplateName` accepts it, the file system resolves it) is a `.tpl.php` name only, and a Twig file of it alone is not found.
  The memo holds at most `TemplateLocator::REMEMBER_LIMIT` answers and is emptied when it passes (names come from requests). Whether
  `<base>/templates/<type>` is a directory is asked once per directory and type (`is_dir`) and remembered the same way (every web page's
  chain includes `modern`, which no bundled directory has, so each name would otherwise cost a failed file check per directory), and a
  directory without the type's folder is not probed for files; the trade-off: a `templates/<type>/` folder created while a process runs is
  seen only after the cascade changes or the process restarts. A plain-text mail
  (`email-text`) looks for `.txt.twig` in EVERY directory of its chain (its own, `classic`, `default`) and never for `.html.twig`, which would
  escape its text as HTML: it draws `.txt.twig` or `.tpl.php` files only (`TemplateLocatorTest::testEmailTextNeverDrawsAnHtmlTwigFile`). The
  feed, JSON, Markdown and KML types still find a `default/<name>.html.twig` by fallback (they never draw one: `NonHtmlReachTest` pins that every `default` file they reach has a `classic` copy, or is a page body that leaves nothing on the page); a template of those types that
  is Twig must be a `.tpl.php` file in the type's own directory or in `classic`.
  `typeExists($type)`: some base has a `templates/<type>/` directory (a type is one segment: `classic/` is no type).
- `SlotRegistry`: what `extendTemplate()`, `prependTemplate()`, `replaceTemplate()` and `extendTemplateWithContent()`
  record (`extend`, `prepend`, `replace`, `extendWithContent`; `extensions()`, `prepends()`, `replacement()`, `content()`
  and the `*Map()` readers). The container has one (the site's template object keeps its registrations in it:
  `DefaultTemplate::useSlots()`, called by `LegacyServiceFactory::template()`), but every other `DefaultTemplate` (`new
  DefaultTemplate()` for the feed shell or a user search) has a registry of its own, empty, and a `clone` of a template object
  copies its registry: what is registered on a copy does not reach the original (pinned by `TemplateContractTest`). The public
  properties `extensions`, `prepends`, `replacements` and `rendered_extensions` are read-only views (`DefaultTemplate::__get()`, and `__isset()`, always true for them; a write is an ordinary template variable). The registry is made when first needed (`DefaultTemplate::slots()`), so a subclass that skips the parent constructor works.
- `TemplateRenderer` (container service): `draw($name, $vars, $type, $context, $contributions = true, $fallbackToDefault = true,
  $replacements = true)` is `DefaultTemplate::draw()`'s order (prepends; for `*` then the type the replacement and the extensions;
  the template unless replaced; the added content) and returns null when nothing was rendered; without `$contributions` it draws the
  one file (the plain `Bonita\Templates::draw()`);
  `withSlots()` reads another registry. `$vars`, `$type` and `$fallbackToDefault` may be closures (`DefaultTemplate` passes them), called each time a file is drawn: an extension that sets a variable, or a prepend that changes the type or turns the fallback off, changes what the later files and the template itself see (the type that picks the `*` and type registrations is read once, after the prepends), as `Bonita\Templates::draw()` read `$this` for each contribution. Each file drawn calls the trace hook `TemplateRenderer::$trace` (type, name, path or `-`)
  before it is rendered, except a refused name (a Twig file is traced like any other). `drawSlot($name, $vars, $type, $context,
  $fallbackToDefault = true)` draws only the registrations of a name (prepends, then the `*` and the type's extensions, then the added
  content: no replacement, not the template itself), for `slot()`. A located Twig file with no Twig engine is a `\LogicException`, never
  `include`d as PHP. `$vars` is untyped on purpose: an object whose `vars` were replaced by a non-array
  through `__(['vars' => ...])` fails in the render, as it always did (in a Twig render: an `\UnexpectedValueException`).
- `PhpTemplateContext` has, beside `withVars()` and `phpTemplateScope()`, `draw($templateName, $returnBlank = true)` and
  `drawSlot($name)`: what `idno_include()` and `slot()` of a Twig template draw through (`Bonita\Templates` implements both).
- `PhpTemplateEngine` (`TemplateEngine`): `include`s the file in a function bound to the `PhpTemplateContext` (`$this` and `$t`;
  `DefaultTemplate` is one, `withVars()` gives a copy with other variables; the file is bound with the scope `phpTemplateScope()` names, `Bonita\Templates`, so no private member of a subclass is reachable from a template and a variable may be named `slots`) with the variables extracted into its scope, inside an
  output buffer. The file included is the file the locator found, whatever the variables are called: its name is kept on a static stack
  (one entry for each draw in progress, popped in a `finally`, so a nested draw includes its own file and an exception leaves nothing
  behind; `PhpTemplateEngine::currentFile()` is read by the including function after the variables are in scope), where extracting cannot
  write it. In scope of the file are the variables, `$vars` (the variables as an array, which templates use) and `$t` (the context); a
  variable named `vars` or `t` replaces them; the loop's own variables have names no template can write (`${' k'}`), so a variable named
  `path`, `k` or `v` is the caller's (`TemplateContractTest::testAVariableNamedPathDoesNotReplaceTheFileIncluded`,
  `testTheEnginesOwnNamesAreOrdinaryVariables`; no core or bundled template relied on the engine's `$path`: those that use `$path` assign it
  first); a variable named `this` is an Error; an exception in a template propagates after the
  engine has ended the buffer(s) its render opened (what they held is discarded; buffers opened before the render are left
  alone), so a draw nested any depth leaves the buffer level as it found it
  (`TemplateContractTest::testAnExceptionInATemplateLeavesNoOutputBufferOpen`, `testAnExceptionThreeDrawsDeepLeavesNoOutputBufferOpen`).
  `Idno\Templating\OutputBuffers::endDownTo($level)` does the closing (the engine and `Logging::oopsAlert()`, which stays as a defence, use it): a buffer PHP cannot remove (one opened without the flag `PHP_OUTPUT_HANDLER_REMOVABLE`, which is all `ob_end_clean()` needs: a removable buffer that is not cleanable is ended) stops it, with what is below it left as it is, and nothing is thrown or raised, so the exception being handled is never replaced and nothing loops (`Tests/Unit/Templating/OutputBuffersTest`, `TemplateContractTest::testAnExceptionWithABufferThatCannotBeRemovedPropagatesTheOriginalAndStops`). `FileStream::endOutputBuffers()` already stops at a buffer it cannot end.
- **Twig** (`symfony/twig-bundle`, `config/packages/twig.php`) is the second engine. Twig's cache is `%kernel.cache_dir%/twig` (compiled
  templates are PHP files that get included: they are trusted exactly as the compiled container is, and never go in the upload path or a
  shared temporary directory; `TemplateCachesTest`, `TwigEngineTest::testCompiledTemplatesLiveInTheKernelCacheDir`); `strict_variables` is
  off (legacy templates pass sparse variables); the autoescape strategy is the bundle's `name`: HTML for `.html.twig`, none for `.txt.twig`.
  There are no `paths` and no globals from the configuration (the bundle's `app` global stays); `auto_reload` is on in every environment (one `filemtime` for each Twig file loaded), because the compiled files are kept per build and the
  code fingerprint does not cover `IdnoPlugins/` or `Themes/`: a plugin or theme template updated in place is compiled again
  (`Tests/Kernel/TwigAutoReloadTest`, a production kernel in a process for each render: Twig declares a compiled class once a process). `translator` stays OFF in FrameworkBundle: `t()` is Idno's own.
  - `CascadeTwigLoader` (`Twig\Loader\LoaderInterface`, tagged `twig.loader` priority 100): `<type>/<name>.html.twig` or `.txt.twig` is the
    file in the first directory of the cascade that has it, `@core/<type>/<name>...twig` is core's alone; any other name is not its own
    (`exists()` false). A name reaches the file system only after it is at least two segments of `[a-zA-Z0-9_-]` joined by single slashes, that
    `TemplateName::normalise()` leaves as they are, with the suffix (`isLogicalName()`): `..`, a backslash, NUL, a trailing newline, a leading or
    doubled slash, an absolute path and `@Twig/...` are refused before any file is looked for, so `{% include %}`, `{% extends %}` and `source()` of
    any name reach only a file of a `templates/` directory of the cascade (`CascadeTwigLoaderTest`, `TwigEngineTest::testATemplateCanLoadOnlyAFileOfTheCascade`).
    `getCacheKey()` is the resolved file and its CONTENT VERSION (path, `stat()` modification time and size; a real `stat()` each call, with PHP's stat
    cache cleared for the path first), and Twig names a compiled class after the key, so a file whose content changes always gets a class of its own, whatever
    its date: a rollback to an artifact built earlier, an archive that keeps the build's dates (`rsync -a`, `tar`) and a `git checkout` of an older commit give a
    file OLDER than the compiled copy of the one it replaced, which a check on dates alone would keep serving until `var/cache` was cleared (pinned by
    `TwigAutoReloadTest`, a fresh process each render, and `CascadeTwigLoaderTest`). `isFresh()` therefore only asks whether the name still resolves (a compiled class
    under a key is for exactly that version: no further `stat()`); a file deleted under a long-lived process has no key (`getCacheKey()` and `getSourceContext()`
    throw `LoaderError`). The key's equal size and equal modification time with different content (two saves in one second of the same length) is not told apart.
    Compiled classes of superseded versions stay in the cache directory until it is cleared; nothing reads them again. `TwigCacheWarmer` warms under the same keys
    (the class is named after the key, not the name asked for), so a warmed template is a cache hit at run time (`TwigCacheWarmerTest`). A name is resolved once and
    the answer kept (until the cascade's `generation()` changes, at most 2000 names), and the paths it looks at are `TemplateCascade::isFile()`'s, which the locator has asked
    about already, so loading a template the locator found costs one `stat()` of the source (and Twig's of the compiled file under `auto_reload`, which is on) and no
    search of the directories (`EngineCostTest::testATemplateIsStatedAtMostOnceWhenFirstLoadedAndNeverAgainInTheSameProcess`). The loader drops its names when a directory is
    added or `forgetFiles()` is called. What a long-lived queue worker sees: the NAMES are remembered, the version is not (each `getCacheKey()` asks the disk), but
    `TwigTemplateEngine` keeps every template it has loaded (at most 2000) for the life of the process, so a worker keeps the version of a template it first drew until it
    restarts (it stops itself after an hour), whether the file changes or is deleted under it; a web request is a process of its own and always sees the file as it is. `Idno\Kernel\TwigTrimPass` (priority 9: after the bundle's
    extension pass, which tags what this removes, and before its loader and environment passes) removes the bundle's own filesystem loader from the chain (it would answer any file under `templates/`, `.tpl.php` source
    included), so this is the only loader, and removes `twig.error_renderer.html` (which would draw Symfony's production error page of a
    new-style controller from the bundle's `@Twig` templates: the page is what it was; the CLI never used it), `twig.mailer.message_listener` and
    `twig.mime_body_renderer` (mail is `Idno\Mail`, whose mailer has no dispatcher), and the bundle's HttpKernel extension and runtime
    (`twig.extension.httpkernel`, `twig.runtime.httpkernel`: `render()`, `controller()`, `render_esi()`, `render_hinclude()`, `fragment_uri()`: a
    template draws no other request, and a legacy page's templates have no controller; routing's `path()` stays) and its template cache warmer
    (`twig.template_cache_warmer`), and sets the environment's cache to `Idno\Templating\TolerantTwigCache`. The bundle's `lint:twig` and `debug:twig` stay, and so does
    the `kernel.view` listener for `#[Template]`, which only acts when a controller returns no response; the others it registers do not run on a
    legacy request. `Tests/Kernel/TwigTrimTest` (test and freshly compiled prod containers, no legacy application: `debug:twig` runs too).
  - The compiled-template cache (the bundle's directory, `%kernel.cache_dir%/twig`) is `Idno\Templating\TolerantTwigCache` over Twig's
    `FilesystemCache`: when it cannot create or write its directory (a deploy run as another user, a read-only file system) it logs ONE warning
    a process (`Twig could not write its compiled template cache: <directory>`, through a logger closure, and nothing if the logger is not available
    because the legacy application did not boot) and goes on, so Twig evaluates the compiled code in memory: slower, otherwise the same, and no page
    fails (`Tests/Unit/Templating/TolerantTwigCacheTest`). `Idno\Templating\TwigCacheWarmer` (a `kernel.cache_warmer`, OPTIONAL, so it runs in
    `php bin/console cache:warmup` and not at a boot) compiles every `.html.twig` and `.txt.twig` file under `templates/` of the project (by its
    `@core/` name), of each `IdnoPlugins/<name>/` and of each `Themes/<name>/` (by its logical name, through the cascade, to which it adds those
    directories for the life of the process; a name an earlier file already has resolves to that file). A core file that does not compile is an
    error; a plugin's or theme's is skipped (the page that draws it shows the error; `lint:twig` checks them). Run it as the web server's user after
    an update (`docs/install/upgrade.md`). It warns (the site's logger when there is one, and standard error: the warmer interface has no output of its own) about each plugin or theme
    template it skipped, naming the logical name and the error's class, and when the cache directory could not be written (it still returns normally). `Tests/Kernel/TwigCacheWarmerTest`.
  - `TwigTemplateEngine` (`TemplateEngine`): holds a CLOSURE to the `twig` service, so the environment is built when the first Twig file is
    drawn and a page that draws none never builds it (`TwigEngineTest::testTheEnvironmentIsBuiltWhenAFirstTwigFileIsDrawnAndNotBefore`,
    `TwigTrimTest`). It loads `$located->logicalName` through the loader (the file the locator found) and renders it with the variables
    plus `_idno_type` (the type folder the file was found in) and `_idno_context` (the template object), in an output buffer of its own, which
    it ends, with any the template left open, when the render throws (it does not use Twig's `render()`, whose own cleanup fails on a buffer PHP cannot
    remove). An exception thrown by something a Twig template called (a `.tpl.php` file drawn by `idno_include()`) leaves as itself, not as Twig's
    `RuntimeError` wrapper; a Twig error (syntax, a missing template) is thrown as it is, never swallowed (`HybridTwigTemplate` caught every exception).
    The variables are a snapshot for the whole render: a Twig template does not see a variable an included template sets afterwards (a `.tpl.php`
    file reads them from the object at each draw); they must be an array, else an `\UnexpectedValueException`.
  - Every function and filter of `IdnoTwigExtension` is a METHOD of the extension (`siteUrl()`, `autop()`, ...; they pass on to the helpers), never a closure
    over the helpers or of the extension's own code: Twig compiles a call of a method of an extension to `$this->extensions[...]->method()`, and any other
    callable to `$this->env->getFunction(name)->getCallable()()`, whose first use in a request makes Twig build every function, filter, test, token parser and
    operator of every extension (about 0.14 ms and 60 classes a request: the largest part of what a page drawn from Twig cost over the same page from the
    old engine, with the Symfony bridge's extensions loaded too). A new function is a method of the extension, passed as `$this->name(...)`
    (`EngineCostTest::testEveryFunctionAndFilterIsAMethodOfTheExtension` and `testATemplateIsDrawnWithoutBuildingTheExtensions`).
  - `object.method(...)` in a Twig template (a method called by a name written in the template: no `?.`, no `is defined`, not a property) is compiled by
    `Idno\Templating\MethodCallNodeVisitor` and `MethodCallExpression` (not services: in `config/services.php`'s excludes; the extension's `getNodeVisitors()`)
    to `$this->extensions[...]->callMethod(object, name, arguments, ...)`, which calls a public method of the object and for anything else (another letter
    case or the shorthand `name` for `getName()`, `__call()`, a value that is not an object, a missing method) is `CoreExtension::getAttribute()`, as Twig
    answers it. Twig's own attribute access builds, once for each class a request touches, a table of the class's methods (about 40 microseconds for an
    entity class: `get_class_methods()`, a sort and a lower-casing of 150 to 200 names) and then spends about a microsecond a call; a home page made 230 such
    calls and Twig's share of them was about 0.4 ms a request. The call is rewritten only for a PUBLIC method whose declared name is EXACTLY the name in the template (decided once for each class and name by reflection, kept in a static array); a name in another letter case, a getter's shorthand, a protected or private method (even with `__call()`), `?.`, `is defined` and a property are Twig's. The rewrite stands down when a `SandboxExtension` is registered (checked when the template is compiled; the extension set is part of the compiled class's name), so a sandbox's method policy still applies. Pinned by `EngineCostTest` (compiled form, and the same
    answer as `getAttribute()` for a public method, a name in another case, `__call()`, a private or protected method, null, an array, a string and a closure).
  - `TwigTemplateEngine` keeps the compiled template of each (logical name, file) it has drawn (at most 2000), so a template drawn again in the request (a
    partial in a loop) is not looked up in Twig again; it is a property of a container service, so it lives as long as the container: one request on the web, the worker's life in the queue worker (where Twig itself keeps every loaded template).
  - `IdnoTwigExtension`: `idno_include(name, vars)` draws as `$this->draw()` does (type then `default`, either engine, contributions) through
    a COPY of the template object (`withVars()`) holding the including template's variables, less Twig's globals (`app`, ...: only a value identical to the global) and bookkeeping (`_idno_type`, `_idno_context`, `_parent`, `_seq`, `_key`, `_iterated`, `loop`; any other `_foo` variable is kept), and
    the given ones over them; `slot(name)` is `drawSlot()`; both are `is_safe: html` and need `_idno_context`; `t(text, subs)` is
    `TemplateTranslation::translate()` (`Idno\Legacy\LegacyTemplateTranslation` over `Language::_()`, fetched when a string is first translated, so
    the environment can be built without the legacy application) and is escaped as any string; `t_plural(singular, plural, count, subs = [])` is
    `TemplateTranslation::plural()` over `Language::plural()`, an ordinary string escaped like `t()`'s, and its `count` may be an int, a float, a numeric string or null (`(int)` of a finite number, 0 otherwise; the rule uses the absolute value).
  - `local_date(format, timezone = null)` is the filter for a date a PERSON reads (`date`'s arguments; the date is converted by Twig's own `CoreExtension::convertDate()` first, so a timestamp, a string, null and `timezone` false are what `|date` makes of them). It formats with `Idno\Translation\LocalDates` and `TemplateTranslation::locale()`: for an English page, a server without PHP's `intl` extension, or a format that is not a key of `LocalDates::SKELETONS`, the result is exactly `DateTimeInterface::format()`'s (English is byte-identical with and without `intl`); for another language it is `IntlDateFormatter` with the pattern `IntlDatePatternGenerator` makes of the format's skeleton, in the Gregorian calendar and in the date's own timezone. The format is a string literal in the template, a key of `SKELETONS` (a new reading format is added there with its skeleton; `LocalDatesTest::testEveryFormatTheTemplatesUseHasASkeleton` reads every Twig file of `default`, `email`, `email-text` and the bundled plugins). Machine values stay `|date`: `datetime` attributes, microformat values, `DC.date`, the export's time, the IndiePub `Y-m-d`, the feeds, ActivityPub and HTTP headers are the same in every language. The `.tpl.php` templates (`classic`) print a date for reading with `Idno::site()->language()->localDate($when, $format)` (`Language::localDate()`: the same `LocalDates` and `servedLocale()`, a timestamp read in the server's time zone as `date()` reads it; the caller escapes the result). Machine values in `.tpl.php` files (`date('c')` in a `datetime` attribute) stay `date()`. A format used by either look is a key of `SKELETONS` (`M d Y` is there for the `classic` look; English is `format()`'s as before; `localDate()` of a value that is no date, such as the `false` of a failed `strtotime()`, prints nothing). Numbers are not localised (the languages Idno ships read Western digits).
  A sentence is ONE string (`docs/developers/languages/index.md`, "Writing sentences translators can use"). In a Twig template a sentence that holds a link, a `<time>` or an h-card is `t_html('%1$s published this on %2$s', [who, when])` with each part captured first (`{% set who %}<a class="p-author h-card" ...>{{ name }}</a>{% endset %}`, so what a person or another site supplied is escaped where it is printed and the captured `Markup` is kept; `t_html` is the only helper: no template builds a sentence with `|raw`). The words that join a list are strings too (`'%1$s, %2$s'` for the head, `'%1$s and %2$s'` for the last two, as `entity/shell`'s reply targets do), a label that is followed by a colon carries it (`t('Location:')`; for a label that is not known to the template `t('%1$s: %2$s', [label, value])`, as the plain-text mail's rows and the buttons' `t('%s:')` do), and a count is `t_plural()`. In a `.tpl.php` template each value is escaped by hand, the finished markup goes in the placeholder and the result of `_()` is printed.
  - `static_url(path)` adds `?v=` and a short hash of the file's content (`Idno\Templating\AssetVersions`) when `path` is a file under the
    site's folder, so a stylesheet or script a CDN or browser has cached is fetched again the moment it changes. Core's files and a plugin's own
    (`static_url('IdnoPlugins/<Name>/css/<name>.css')`) are versioned alike; link shipped files only through `static_url()`, never by a hand-built
    address. An address with a query, a missing file or a path that climbs out of the folder is printed as given. The golden pages' normaliser
    replaces the hash with `{version}`, so editing a stylesheet changes no golden.
  - The helper surface of Twig templates (named functions and filters, no `site`/`idno` object and no lookup of a service or class by name;
    `IdnoTwigExtension`, with the interface `Idno\Templating\TemplateHelpers`, one method for each name that needs the site, implemented by
    `Idno\Legacy\LegacyTemplateHelpers` over `Idno::site()`; the adapter holds nothing and reads the application only when a method is called, so
    the environment is built without it). Functions: `t_html`, `site_url`, `static_url`, `site_title`, `site_icons`, `setting`, `can_write`,
    `content_types`, `content_type_for_post_type`, `current_user`, `is_logged_in`, `is_admin`, `current_url`, `current_url_parts`, `current_path`, `referrer`, `input`,
    `path_matches`, `is_permalink`, `is_permalink_for`, `nav_current`, `link_method`, `is_xhr`, `is_secure`, `page_assets`, `page_owner`, `page_icon`, `leaked_user`, `http_status`, `login_url_for`, `url_with_var`, `url_without_var`,
    `current_url_without_var`, `body_classes`, `form_token`, `action_link`, `form_data`, `shell_variables`, `pagination`, `syndication_services`,
    `syndication_selected`, `share_types`, `expand_urls`, `local_entity`, `local_file`, `access_groups_of`, `latest_post_of`, `entity_value`, `twitter_account_of`, `is_user`;
    filters: `sanitize_html`, `autop`, `parse_urls`, `parse_hashtags`, `parse_users`, `http_url`, `identity_url`, `to_int`, `to_timestamp`, `ucfirst`, `decode_entities`, `display_url`, `fix_url`, `proxied_image`,
    `sample_text`. `current_url()`, `current_path()` and `referrer()` come from the `RequestStack` ('' with no request: a legacy page's request is
    not on the stack, so they answer '' there until it is put on it); `setting()` is an ALLOW-LIST (`LegacyTemplateHelpers::TEMPLATE_SETTINGS`, in groups with a reason each: exactly the names core's and the bundled plugins'
    Twig templates read; any other name is null, so the database settings, `uploadpath`, `oops_notify` and every secret are never readable by a third-party template; a plugin
    adds its own names with `TemplateHelpers::allowSettings()` from `registerPages()`, which refuses a name `SettingsRedactor` calls a secret; `LegacyTemplateHelpersTest` derives
    the names the templates use from the file system, so a new `setting('x')` with no entry fails), and the extension still answers null for a secret by `SettingsRedactor`'s rule (name or
    value); `http_url` is `UrlValidator::httpUrl()`; `entity_value(object, name)` reads a stored attribute (an array by key) and never calls a method.
    `current_url_parts()` is `Page::currentUrl(true)` (`parse_url()` of the configured address with the request URI as `path`; `[]` with no request),
    `is_secure()` is `Page::isSSL()` (the adapter calls it), `page_icon()` is `Page::getIcon()`, and `leaked_user()` is the `user` variable of the SITE's
    template object when the template that asks is that object, else null: icon lookups (`Page::getIcon()`, `Entity::getIcon()` through
    `User::getIcon()`) draw a default avatar on the site's template object, which keeps the user there, and the old page shell drew everything after
    its icons with the user the LAST lookup left as the page's `user` (the object's owner when the page has an object, else the page's owner; the HTML
    goldens pin it and the JSON pages print the same leaked `user`: do not change `User::getIcon()` without changing both). A Twig template cannot see
    what another template set on the object, so `shell.html.twig` merges `leaked_user()` into `shell` before the structured data and the ActivityPub
    link (the head's partials make the same icon calls in the same order: `TemplateDrawCasesTest::drawIconLeakCases()`); a shell drawn on a copy of
    the site's template saw none of it, and gets none. `is_user(v)` is `instanceof \Idno\Entities\User`, `to_int` is `(int)`, `identity_url` is
    `UrlValidator::httpUrl()` or a `mailto:`, `sms:` or `tel:` address (any case, trimmed) with no white space or control character, else ''; all pure.
    `twitter_account_of(person)` is pure (it needs nothing of the site) and the old Open Graph partial's search of a profile for a Twitter account.
    SAFE for HTML, exactly (pinned by `IdnoTwigExtensionTest::testOnlyTheListedFunctionsAreSafe`): the functions `idno_include`, `slot`, `t_html`
    (the translated text is trusted; each string sub is escaped, a `Twig\Markup` one kept; `|raw` output is not `Markup`), `form_token`, `action_link`, `form_data` and
    `pagination`, and the filters `sanitize_html` (HTMLPurifier through the `text/filter` event) and `autop`, `parse_urls`, `parse_hashtags` and
    `parse_users`, which have `pre_escape: html` (raw text is escaped first, sanitized HTML and `Markup` are kept). `action_link`'s label and
    `form_data`'s argument are markup only when they are `Twig\Markup` (a `{% set %}` capture or the output of a safe function: the safe functions
    return `Markup`; a plain string, and `|raw` output, which is a plain string at run time, are escaped); `action_link` draws nothing for an address that
    is neither relative to the site nor http(s) (`UrlValidator::httpUrl()` or a relative address: no scheme, backslash, white space or control character).
    The text linkers are fixed in the LEGACY methods, so the `.tpl.php` templates, the `classic` copies and the filters share one implementation:
    `DefaultTemplate::parseURLs()`, `parseHashtags()` and `parseUsers()` transform only the TEXT of their input (`Parsing::mapText()`: not the inside of a
    tag, a comment, an `<a>` element, `<script>`, `<style>` or `<textarea>`; a tag that is never closed ends the transformed part) and `parseHashtags()` never
    decodes an entity whose character is `<`, `>`, `&`, `"`, `'` or a backtick, in any spelling (`&auml;` still decodes). Before, an address in an `alt` or
    `title` of sanitized HTML became a link that ended the attribute (a stored XSS), and `&quot;` was decoded to a quote. `Actions::createLink()` still
    prints the url, class, title and confirmation text unescaped, so `actionLink()` escapes them, percent-encodes a character that ends an attribute in
    the url and takes only the options the link template reads.
    `form_data()` registers with `shell/form-data` (nothing returned) or, in an XHR request, returns the markup to the template that is drawing
    (the legacy link template appended it to a global that only the user search page read). `shell_variables()` computes what
    `formatShellVariables()` does on a copy of the template object with no variables and returns them (the site's template object is untouched; it includes `refused`, true on the 403 page of a visitor of a private site (`visitorIsRefused()`), which names the tab for the site when the page has no title and which `shell/syndication` and IndiePub's `shell/head` read to leave out the feed, webmention, Micropub and IndieAuth links, as `Webmention`'s `Link` header is not sent either; pinned by `PrivateSiteRefusedPageTest`);
    `pagination()` draws on a copy too and uses only the `control-id` and `source-url` of its variables; `shell/pagination` escapes what it prints (the
    count, offset and limit as integers, the control, the address of the links). Tests: `IdnoTwigExtensionTest` (a `TemplateHelpersDouble`, no legacy application),
    `Tests/Kernel/LegacyTemplateHelpersTest` (each adapter method on the rig's site), `Tests/Kernel/TemplateLinkersTest` (the three linkers against the HTML5 parser) and `RawUsageTest` (the first argument of `t_html(` in a core or bundled Twig file is a string literal). `Idno\Core\PotGenerator` also reads `.twig` files: the first
    argument of `t(`, `t_html(`, `t_format(` and (with its second, plural, argument) `t_plural(` when it is a string literal (Twig's lexer; `PotGeneratorTest::testTwigTranslationCallsAreExtracted`). It reads the string literals of `$title` and `$category_title` in a class that extends a `ContentType` too (`ContentType` translates them with `language()->get($this->title)` when asked, so no call names them; `PotGeneratorTest::testAContentTypesTitlesAreExtractedFromItsPropertyDeclarations`). A string that reaches `t()`/`_()` only through a variable (`t(label)` in `entity/edit/header`, `forms/input/form-list`) is extracted only where the caller writes it as a literal.
  - Tests: `Tests/Kernel/CascadeTest` and `TwigEngineTest` run cases of `Tests/Kernel/template_twig.php` (one subprocess each, on the fixture
    bases, whose Twig files are the `tw-*`, `mix-*`, `inc-*`, `slot-*` and `esc*` files), `Tests/Unit/Templating/CascadeTwigLoaderTest`,
    `IdnoTwigExtensionTest`, `TemplateLocatorTest`, `TemplateRendererTest`, `Tests/Kernel/TwigTrimTest`, `LegacyTemplateTranslationTest`, `LegacyTemplateHelpersTest`.
    The `@core` real-container case writes a probe file in `templates/default/` (`zz-core-probe-*`, gitignored) and removes any left by a killed
    run when it starts.
  - The page shells are Twig (`templates/default/{shell,account-shell,admin-shell,settings-shell}.html.twig`, `shell/**`, `js/*`, `assets/*`,
    `txt/robots`). `shell`, `account-shell` and `admin-shell` have the blocks `head`, `nav`, `content` and
    `footer` (the same names in all three), so a theme can `{% extends '@core/default/shell.html.twig' %}` and replace one
    (`BuiltInLookTest::testAThemeExtendingTheCoreShellReplacesOneBlock`); they do not extend one another and use no `slot()`. `account-shell` and `admin-shell` draw `shell/head` (where a plugin puts its stylesheet and script) and `shell/footer` as `shell` does, so a plugin's assets reach its admin and account pages. Each reads
    `{% set shell = shell_variables() %}` and draws every partial with `idno_include(name, shell)` (the partials see the formatted variables, as they
    did on the one template object), `shell/headers` included: it has no core file, a plugin extends it, and its output is discarded. The page's
    `body` is printed with `|raw` (the one place that may). Two things to know: (1) a draw of a name keeps the order `TemplateRenderer::draw()`
    gives it (the prepends, then the replacement and the extensions, then the template itself, then the added content); (2) the site's template
    object is what code like `User::getIcon()` and a link's form registration reach, so a Twig partial must not expect to see what they leave
    there (above). `shell/icon` is one `{% if iconName == ... %}` chain of literal SVG. Values from outside are escaped where the old templates
    printed them as they were: the path in the body's classes, the Open Graph description and address, the Dublin Core and structured data
    values; `shell/identities` links only http(s) addresses; `js/idno` and the service worker script use JSON_HEX_* / `|e('js')`
    (`Tests/Templating/TemplateEscapingTest`). The service worker branch of `shell/webapp`
    (HTTPS and a member) is not drawn by the golden pages (the rig is http); `TemplateEscapingTest::testTheServiceWorkerScriptIsWrittenForAScript` draws it.
  - Entities, content, streams, pages and files are Twig too (`templates/default/{entity,content,pages,file}/**` and
    `drafts`). They draw every other template with `idno_include()`, which draws on a COPY: a variable a `.tpl.php` template (the old look's, or a third party's) left on the page's template object
    by `__()` is gone for the Twig ones, and an HTML page that showed one changed by it, on purpose (below); the JSON keys they left stay, because (the JSON, JSONP, Markdown, feed and KML pages draw `templates/classic/` copies of the
    page-body templates `entity/wrapper`, `entity/User/profile` and `pages/home/blurb`, which still draw on the page's object, so those pages are byte for byte what they were:
    `fixtures/fallback-trace.php`; `NonHtmlReachTest::testAPageBodyANonHtmlTypeCanReachIsAClassicFileOrAListedTwigFile` lists the other
    page bodies a non-HTML request can reach from a Twig file (which publish nothing on the page: a Twig body draws on a copy), and fails for a new one, which needs a `classic` copy if JSON needs what the old template left on the page; `non-html/json-profile-ada.txt` pins the profile page's JSON), and a user's profile page's Open Graph and Dublin Core describe the profile, not the last note of its feed
    (`entity/feed` drew each note with `object` left on the template, which the permalink page's head used). Helpers added for them:
    `is_entity`, `random_id` (`md5(mt_rand())`, for the ids the normaliser numbers), `default_avatar(public_id)`, `public_id(entity)` (`Entity::publicId()`: the stored id the site publishes; `''` for a non-entity), `visitor_message(exception)`
    (`ExceptionMessage::forVisitor()`), `profile_link(address)` (`Idno\Templating\ProfileLink`: the icon, class and text of a profile address; the address
    is `fix_url`'s, which never leaves a script address), `embeds(text)` (`Idno\Templating\EmbedFinder`: what a text embeds; the `content/embed` template
    only draws what it finds), `syndication_has(service)`, `syndication_accounts(service)` (helpers: the viewer's services and their accounts) and the
    filters `url_host`, `url_scheme`, `url_basename`, `alnum_only`, `base64_url` (`Webservice::base64UrlEncode()`), `attachment_url`
    (`Config::sanitizeAttachmentURL()`), and `parse_urls(attributes)` (the attribute text a template writes for each link, `rel="nofollow"` on a comment).
    The annotation lists sort in the template with the old comparison (`|sort((a, b) => a.time < b.time ? -1 : 1)`, PHP's `uasort()` as before, so
    equal times come out in the same order); RSVPs are renumbered after the sort, as `usort()` did, so the delete link of an RSVP names its place in
    the list (an old defect, kept). A `|raw` is the HTML an entity's own `draw()` or `drawEdit()` produced, or the page's body (`raw-allowlist.php`).
    On purpose different from the look they replaced (each pinned by a `TemplateEscapingTest` method): `entity/shell` links an
    in-reply-to address only if it is http(s); `content/syndication/links` escapes the identifier and links only http(s); `entity/annotations/rsvps`
    lists an unknown answer as "Other responses" (the old one stopped); `entity/User/profile/contact` draws only the schemes it has an icon for. The htmlentities() of the old templates (`é` as
    `&eacute;`) is Twig's escape (`é`): the same text. `Tests/Fixtures/HostilePageController`
    (`/_test/hostile/hcard`, test environment only) serves another site's page whose h-card names itself with a script.
  - The form templates are Twig too (`templates/default/forms/**`: 28 files). Things to know when you change one.
    (1) A control is drawn on the PAGE's template object by a `.tpl.php` page (`$this->__(['name' => ...])->draw('forms/input/text')`), and the old
    control took its variables off that object again (`unset($this->vars[...])`, "prevent bonita pollution"); a Twig file draws its includes on a copy,
    so each top-level control ends with `{% do forget_variables([...]) %}` (a function of the extension, over `PhpTemplateContext::forgetVariables()`:
    it acts on the object the file was drawn on and does nothing on the copy another Twig file made), with the names the original unset
    (`Tests/Templating/FormControlsTest`; without it a spinner took the `id` of an earlier input and an icon its `class`: the golden pages caught it).
    (2) The counter that gives an input its id (`global $input_id`) is the site's one, `next_input_id()` (`TemplateHelpers::nextInputId()`), so the
    `classic` copies and a third-party `.tpl.php` that count on it stay in step. (3) The JSON look documents the form fields of a page
    (`formFields`: `documentFormControl()` writes to the page's template), which a Twig control drawn on a copy cannot do: the controls a JSON request
    can reach (`forms/input/{text,email,url,hidden,password,file,datetime-local,timezones}`, with `input`, `select`, `longtext`, `richtext`,
    `image-file`, `forms/token`, `forms/link`, `forms/action`, `forms/output/{richtext,tags,timezones}` and `forms/usersearch` already there) have
    byte-identical `classic` copies of their originals (`NonHtmlReachTest` names what is reached; `captcha` leaves nothing and is in its list); the
    ones no page of core can reach from JSON (`button`, `submit`, `form-list`, the outputs `text`, `email`, `url`) have none, and a third-party page
    that draws one for JSON loses that field's documentation. (4) `forms/token`, Twig and `classic` alike, prints the three hidden inputs and keeps no `csrf` list: the JSON of a page
    prints every variable of the template, so the token is never recorded there (nothing read the list; a signed API request needs no token and a browser has it
    from the HTML form or `/service/security/csrftoken/`). The token itself is `security_token(action, time)` (`Forms::token()`: the session's one token, the arguments ignored), so the Twig file neither calls `form_token()`
    nor `signForm()`: no recursion, and `form_token()` is `signForm()`, which draws this file. (5) `forms/link` registers its form with `form_data()`:
    in an XHR response (no shell draws the registered forms) the form is printed after the link, which fixes a link in content a script inserts
    (`BuiltInLookTest::testALinkActionInAnXhrResponseCarriesItsForm`). The admin user search (`LegacyMembers::search()`, a JSON answer of drawn rows) puts the site's template on the default type while it draws them, so its links are this file's too; its script sends `X-Requested-With` so that the request is an XHR one and the forms arrive (`UserSearchActionLinksTest`).
    The address is `|link_url` (`UrlValidator::linkUrl()`), the confirmation is `js_string()` (the same single-quoted JavaScript string, escaped for the
    attribute, as `action_link()` prints), and the label is `|raw` because `Actions::createLink()` callers pass markup (`raw-allowlist.php`); `forms/action` prints its
    `body` the same way. (6) Values printed from a variable are escaped: every attribute of `input` and `select`, a `textarea`'s name, the editor's id
    (`js_string()` in `x-data`, escaped elsewhere), a tag, the user search's id, class, name, address and template (`js_string()`), the label and help of
    `form-list` (`TemplateEscapingTest::testFormValuesAreEscaped`); the `value` and placeholder were escaped before. Differences
    that are not about a value from outside: non-ASCII text in a value is printed as itself, not by `htmlentities()` as named entities; a text area whose
    value is `0` keeps it; `forms/output/url` links only http(s) (`FILTER_SANITIZE_URL` kept `javascript:`); a field of `form-list` that is not required
    has no `required` attribute (the old one printed `required="Array"` and a PHP warning). A boolean attribute (`autofocus`, `checked`, `disabled`, `multiple`, `readonly`, `required`) of `input` and `select` is printed only when set: `false`, `0`, `'0'`, `''` and `null` print none (the old template wrote `required=""`, which a browser reads as set), and any attribute given `false` is not printed; a flag or default the original tested with `empty()` is tested by plain Twig truthiness (`{% if x %}`), never `is empty`, which differs for `0` and `'0'`; a text area's height is `|to_int`. `forms/input/timezones` takes its `class` from the caller as it
    did (the template's own default was assigned to a local variable and never used). Helpers added: `js_string`, `next_input_id`, `security_token`,
    `timezone_options`, `timezone_info`, `email_is_blocked`, `forget_variables` and the filters `link_url`, `email_address` (`FILTER_SANITIZE_EMAIL`) and
  - The account pages are Twig too (`templates/default/account/**`; the onboarding pages that were converted with them are gone: see "Installation" (docs/agents/installation.md)). The
    follow bookmarklet's card (`account/settings/following/mf2user`) prints a REMOTE page's h-card: the name, nickname and addresses are escaped, the
    photo and the profile link go through `|http_url`, a photo with an alt text (the parser gives a list with a `value`) is its `value`, and an email
    loses `mailto:` only when it starts with it (the old template cut the first seven characters of every address). Scripts write the page's address
    and the site's address with `e('js')` (the tools page's request for the API key, the follow bookmarklet) and the profile page's words likewise
    (`TemplateEscapingTest::testTheAccountScriptsWriteTheirValuesForAScript`; `PageNormaliser` reads the site's
    address in that escaped form). The password reset form escapes the email address and the code a request supplied. The tools page prints no secret
    (the API key is fetched by a script that carries the form token, `AccountPages::tools()`, and only whether there is one is read, with `entity_value()`); `account/login` reads the forwarding address the
    page gives it (`Login::sanitizeRedirectUrl()` is applied by the page and its POST, not by the template) and the referrer with `referrer()`, and asks
    `can_add_users()` for the Register link. The JSON of these pages is unchanged: `classic` copies of `account/{menu,login,settings,export}` and
    `account/settings/tools` exist, and the other bodies a JSON request can reach left nothing on the page's template (`NonHtmlReachTest`). The golden pages
    of `account/settings/tools` and `account/settings/following` changed only in how the site's address is written inside their scripts.
    `form_urlencode` (`urlencode()`: a tag link writes a space as `+`, as it always did).
  - The admin pages are Twig too (`templates/default/admin/**`: 25 files). A page that needs a lookup only its templates
    use computes it and passes it as a variable: `ExtensionsController` passes `plugins_visible` (the plugins the site does not hide, each with its
    `shortname`, by name: what the page listed after `isVisible()` and `ksort()`) and `themes_with_preview` (the themes with a
    `preview.png`: a template does not touch the file system) and `LegacyTables` passes `restored_message`; the JSON of those pages gains those keys. New
    functions: `system_info()` (`idno`, `build` and `php`), `extension_loaded(name)`, `version_compare(a, b)`,
    `can_make_site_private()` and `legacy_tables_in_menu()` (the admin menu's entry for the tables an upgrade left). The settings page and the menu read
    stored settings with `setting()`. The email form never prints the stored SMTP password (an empty password field keeps the stored one, a typed one replaces it, `smtp_password_remove` or an empty user name clears it;
    the form has only `has_password`), and prints the stored user name only in its own field: `MailSettingsController` draws the body on a COPY of the page's template (`PageRenderer::templateOnACopy()`)
    that holds the form's values, so none is a variable of the page, which the JSON and JSONP output of a page prints (`TemplateEscapingTest::testTheEmailFormNeverPrintsTheStoredPasswordAndPrintsTheUserNameOnlyInItsField`).
    The form checks what was typed (`Idno\Mail\MailSettingsInput`: a host name or an IP address with no scheme, path or port; a port from 1 to 65535, filled in from the security
    when empty; a From address once a host is set; valid addresses; a From name under 100 characters): a form with a wrong value is not saved, is answered 400 and drawn again with a message
    beside each field (`AdminEmailSettingsTest`). The page names the mail settings that `config.ini` or the environment pins (`fixed`), which win over what the form stores; the test mail
    shows `Email::explanation()`, and the help block `admin/email/services` lists the values of the common mail services. The styles for the page (notices, badges, field errors, the help block,
    the invitation rows and the gate panel) are `frontend/src/css/components/settings.css`, appended to `css/idno-2026.min.css` as one `@layer components` block (the file was not rebuilt, so a rebuild is not byte-identical).
    `admin/legacytables/body` escapes every database value by autoescape, as its `$e` did (`AdminLegacyTablesTest` is unchanged). A diagnostics message is
    HTML written by the page and by the listeners of `diagnostics/basics`, so it is the one value printed with `|raw` (`raw-allowlist.php`). Values an
    administrator or a plugin supplied (a plugin's name in a dependency label, statistics labels and values, an invitation's address, a blocked address) are
    escaped, and the diagnostics and logs scripts write the page's address with `e('js')` (`TemplateEscapingTest::testTheAdminPagesEscapeWhatTheyPrint`,
    `testTheAdminScriptsWriteThePagesAddressForAScript`). The JSON of these pages is unchanged but for the new keys:
    `classic` copies of the originals of `admin/statistics/report` exist (their `__()` calls left `report` and
    `level` on the page's template), and the other bodies a JSON request can reach left nothing (`NonHtmlReachTest`). `BuiltInLookTest::testAdminMenuItemsOfBundledPluginsAreListed` pins the
    plugin entries of the menu and their order.
  - The bundled plugins' entity templates (`IdnoPlugins/{Status,Text,Photo,Media,Like,Checkin,Event,StaticPages}/templates/default/entity/**`: how a post is
    drawn in a stream and on its page, its icon, its compose and edit form) are Twig files. A post's text is read as the
    old templates read it: a note's is decoded and escaped (`decode_entities`, which is `html_entity_decode()`; the old `htmlentities(html_entity_decode())`) then
    linked and followed by its tags, with `nl2br`; an article's goes through `forms/output/richtext`; the stored HTML of a photo, media, event, check-in, RSVP
    goes through `sanitize_html` first (the old templates printed it as stored, relying on the save to clean it, so a body a client stored without
    cleaning is no longer markup) and then the linkers in the order the original used. A STATIC PAGE's body is not purified: only administrators write one (`adminGatekeeper()`
    on the plugin's edit page, an editor that takes raw HTML) and the purifier would remove an anchor's `id`, a form, a style block and an embed from a host it does not list, which existing
    pages hold; it is printed as stored with `|raw` (`raw-allowlist.php`), then linked, as the original did (`TemplateEscapingTest::testAStaticPageHoldsTheFormTheAnchorTheStyleAndTheEmbedItsAdministratorWrote`).
    A photo post limits a stream to five pictures only when a page is being served and it is not a permalink (`is_stream_page()`, a `TemplateHelpers` method: false with no current
    page, which is the console and the queue worker's export, where every picture is drawn, as the original drew them: `ExportArchiveTest::testAPhotoPostWithSevenPicturesIsDrawnWithAllSevenInTheArchive`);
    `is_permalink()` is false with no page too, which is what the other templates that test "is a permalink" need. A template that draws ONE entity (a post's own markup: its comment block and comment form, `rel="in-reply-to"` and `rel="syndication"`, the citation) asks `is_permalink_for(object)` (`Page::isPermalinkFor()` in a `.tpl.php`), never `is_permalink()`: the profile is the permalink of a member and draws that member's posts as a list, and a listed post is not on its own page (`Tests/Pages/ProfileFeedViewTest`). A permalink page with no entity counts as the permalink of whatever is drawn on it. The side navigation (`shell/nav`) marks the item that is the page being served with the class `active` and `aria-current="page"`: `nav_current()` (`TemplateHelpers::currentNavigationItem()`) gives its key (`home`, `profile`, `search`, `drafts`, `settings`, `admin`, `login`, or an empty string), decided by `Idno\Templating\NavigationItem::of()` from the page's name, status and route arguments and the `SitePage` flags, never from the address (`Tests/Unit/Templating/NavigationItemTest`, `Tests/Pages/NavigationCurrentPageTest`); a page of no item, an error page included, marks none. An address from a post (a picture, an audio file, a bookmark, a static page's
    forward address) is printed through `http_url`; what a script holds (the player's file address, the map's element id, the addresses of the bookmark form) is written with `e('js')`; a check-in's coordinates are `?float` (`Checkin::lat()` and `long()` answer null for a stored value that
    is not a finite number, which used to be a `TypeError`), so the map script can only hold numbers. An event's times are read with `to_timestamp` (an
    undated or unreadable time is 0, as `date()` took `false`) and written with Twig's `date`; an RSVP's answer is `ucfirst`. The forms draw each control with
    exactly the attributes it is given: the old templates left the attributes of an earlier control on the page's template, so the hidden `forward-to` field and the
    footer's spinner inherited an editor's class, `required`, placeholder or id (`TemplateEscapingTest::testALaterControlOfAnEditFormDoesNotInheritTheAttributesOfAnEarlierOne`).
    The differences from the old templates are each pinned by a `TemplateEscapingTest` method
    (`testThePluginPostsScriptsWriteTheirValuesForAScript`, `testAStaticPagesTitleAndForwardAddressAreEscapedAndItsBodyIsAsWritten`, `testAPhotosPictureAddressThatIsNotHttpIsNotPrinted`,
    `testAStoredBodyIsPurifiedWhenItIsDrawn`; `testABookmarkWithAJavascriptAddressRendersNoLink`, `testACheckinPlaceNameIsEscaped`, `testAnRsvpBodyAndEventAddressAreSanitized`
    and `testACheckinsCoordinatesAreNumbersInTheMapScript` pin what the old templates already did). The golden pages that hold such a post or form changed in exactly those
    lines. `forms/output/richtext` no longer ends with a newline (the original did not), so a post's text is followed directly by what the template closes. The
    media, RSVP and static page edit templates have `classic` copies of their originals, because their `__()` calls (and `drawSyndication()`) leave variables on the
    page's template that the JSON of the edit page prints; the icons leave nothing (`NonHtmlReachTest`, which now also looks at the plugins' entity templates).
  - The bundled plugins' admin, account, menu, head and footer templates (`IdnoPlugins/{ActivityPub,Checkin,HomepageTypes,IndiePub,Media,Atmosphere,StaticPages,Styles,Webhooks}/templates/default/**`) are Twig files. Menu entries and head links keep their places (they are drawn through
    `admin/menu/items`, `account/menu/items`, `shell/head`, `shell/head/final` and `shell/footer`: `BuiltInLookTest::testAdminMenuItemsOfBundledPluginsAreListed`), and a menu entry is
    `path_matches()` and `site_url()`. A lookup only one page's templates need is the page's: `Http\AdminController` of StaticPages passes `category_counts` (the number of
    pages in each category; the template used to count them). SECRETS are passed to the draw of the body only, on a copy (`withVars()`), never as a variable of the page, because
    the JSON output of a page prints every variable of its template: the webhooks of `Webhooks\Http\AdminController` (the path of a webhook address is its key), the Micropub access
    tokens of `IndiePub\Http\AccountController` (a token is printed once, in the hidden field of its revoke form)
    (`TemplateEscapingTest::testThePluginPagesPrintTheirSecretsOnlyInTheBodyAndNeverAsAVariableOfThePage`: each is printed once in the page and is absent from `?_t=json`). The Styles head template
    prints only a link to `styles/site/` (with `?v=` and a hash of the stored CSS, from the Twig function `stylesheet_version()` of the plugin); the stylesheet an administrator typed is printed only in the text area of its admin page, escaped
    (`testThePluginPagesEscapeWhatTheyPrint`). The Atmosphere head link prints the recorded `at://` address escaped and not through `http_url`, which would blank it
    (a `<link>` runs nothing). The pages of ActivityPub, StaticPages, Styles, Atmosphere, Webhooks and IndiePub have `classic` copies already (the Bootstrap-era look),
    so a JSON request draws those; the others a non-HTML request can reach leave nothing on the page's template (`NonHtmlReachTest`, whose pattern now covers every `default` file of
    the plugins). Differences from the old templates, on purpose, each pinned in `TemplateEscapingTest`: the scripts of the static pages and custom CSS pages
    write their addresses and label with `e('js')`; the IndiePub account page and the authorization page's Cancel link print only http(s) addresses;
    `TemplateDrawCasesTest` enables Styles (with a stylesheet), Atmosphere and HomepageTypes
    in its site (they are not on in the rig or in CI), so that their templates are drawn.
- `Idno\Core\Bonita\Main::additionalPath()`, `getPaths()` (the cascade's bases, then the empty `Main::$path`) and
  `getAdditionalPaths()` are a facade over the cascade. `Idno\Core\HybridTwigTemplate` is a class alias of `DefaultTemplate`
  (a `template` setting naming it builds `DefaultTemplate`); device template types, `Main::$cache`, `Bonita\Templates::drawList()`, `drawObject()` (its per-class lookup
  `object/<Class>` never matched) and `process()`, `Bonita\Forms::draw()` and `setTarget()`, and the `BonDrawable` interface file (never loaded) are gone:
  nothing called them, and `docs/developers/plugins/upgrading.md` says what replaces each. A `_t` request value that is not a string asks for no type.
- `Idno\Core\Purifier` keeps HTMLPurifier's serialised definitions in `<kernel cache dir>/htmlpurifier`, created on demand
  (never the upload path; with no writable directory the definition cache is off).
  `Purifier::purify()` keeps nothing: no output in the cache pool (a private post's body would stay on disk) and no memo (the site's template object, which holds the
  purifier, lives as long as the container: in the queue worker, for many messages). `Tests/Core/PurifierKeepsNothingTest`.
- No template sends an HTTP header, and a template draw leaves nothing on the site's template object. Headers: `shell/headers` has no core file
  but the shells (`shell`, `admin-shell`, `account-shell`) still draw it, so the NAME is an extension point (a plugin extension that calls `header()`
  still runs); The headers of every template type are declared in one table, `Idno\Templating\ShellHeaders::for($type, $status, $canonical, $settingsShellAsJsonp)`
  (static and pure: a list of `[name, value]` in the order they are sent; the type compared in lower case; `default`, `json`, `jsonp`, `rss`,
  `kml`, `jsonfeed`, `activitypub` and `markdown` have headers, any other type none; the Markdown `Link: <canonical>; rel="canonical"` only at status
  200 and for an http(s) address with no `<`, `>` or white space; a settings page asked for as JSONP, which is drawn as HTML, is `text/html; charset=utf-8`
  and `nosniff`; `ShellHeaders::replaces()` is false for `Link` only, which is added), which the type shells no longer send themselves (they were the
  json, jsonp, rss, kml, jsonfeed and activitypub shells); `DefaultTemplate::shellHeaders($status)` gives the list for the template's type and
  `DefaultTemplate::sendShellHeaders()` sends it (`DefaultTemplate::renderPage($status, $shell)` is `drawPage(false)` with the list returned and nothing sent, for
  `PageRenderer`), called
  by `drawPage()` and by the page that draws the shell with `draw('shell')` (the registration and password-reset pages draw it through `PageRenderer::pageInExactShell()`);
  the simple shell (`shell/simple`) and `DefaultTemplate::sendSimpleShellHeaders()` are gone with the onboarding pages; `SiteFilesController` sends `robots.txt` as `text/plain`; `chrome/manifest` is no template: it builds the JSON and answers
  `application/json`, so a theme's override of it no longer applies. A new template must not call `header()`: `Tests/Unit/Templating/ShellHeadersTest::testNoCoreOrBundledTemplateCallsHeader` fails for a core or bundled template that does (it scans every `.php` file, `.tpl.php` and plain, by tokens, `\header(` included, and every `.twig` file; a third party's `.tpl.php` shell that still calls it keeps working). Header values are unchanged
  (`Tests/Characterisation/PageHeadersTest`; `Tests/Kernel/ShellHeadersDrawTest` pins `DefaultTemplate::shellHeaders()` per type and status). Two behaviours changed with the table: `drawPageWithoutSideEffects()`
  no longer sends the two HTML headers (`text/html; charset=utf-8`, `nosniff`) for JSONP on an `/admin` or `/account` page (it sends no header at all, as it says; the
  private flag that makes the JSONP settings shell HTML is reset when that draw ends), and a third-party `json` or `jsonp` shell that calls no `header()` itself now gets core's headers for its type
  (one that does call `header()` still wins, its call runs later). `Bonita\Templates::__()` writes template variables only, whatever their names (a variable named
  `templateType`, `vars` or `fallbackToDefault` no longer sets the object's own property of that name: use `setTemplateType()`;
  `TemplateContractTest::testUnderscoreUnderscoreNeverSetsTheObjectsOwnProperties`); `Actions::createLink()` and `createForm()` and
  `DefaultTemplate::drawSyndication()` and `drawPagination()` draw on a `clone`, so their variables stay off the site's template object
  except the keys a page's JSON output has, which they publish by explicit assignment: `items_per_page` (pagination) and `services` (the details the
  syndication template computes), `content_type` and `posseLinks` (`Tests/Core/ActionsTest`). `signForm()` is not changed (it draws `forms/token` on the site's template). `forms/token` keeps no `csrf` list in either look, and the JSON and JSONP shells (`templates/json/shell.tpl.php`, `templates/jsonp/shell.tpl.php`) pass their variables through `FormToken::scrub()` (a top-level `csrf` key, and at any depth of an array every entry holding the token as stored, are removed) as a second guard. `createForm()` now passes the address it is given as the form's `action` (it never did, and the template needs it).
- Idno 2026, the built-in look (`templates/default/`, `IdnoPlugins/<P>/templates/default/`, `css/idno-2026.min.css`, `js/idno-2026.min.js`, and
  the member's drafts page, `MemberPagesController::drafts()`), was the Twenty26 theme: its templates were in a
  `modern` type that the theme's controller set. It is core's: a site's template type is `default`, `Themes::resolve()` maps the stored `theme`
  `Twenty26` and every retired name to no theme, and `Themes/` holds third-party themes only (a theme's `default/` templates override core's,
  its `theme.ini` `[extensions]` apply, as before). The sources of the style sheet and script are in `frontend/` (not served); the built files
  are committed, and `npm --prefix frontend run build` writes them from Tailwind's scan of `templates/default/` and the bundled plugins'
  `default/` templates (a rebuild is not byte-identical to the committed files: a newer terser, and the old build scanned its own output;
  it drops 17 unused utilities and adds `col-12`, `contents` and `sr-only` from templates that are not Idno 2026's). Every file of `default`, `email` and `email-text` in core
  and the bundled plugins is a Twig file (`CoreTemplatesAreTwigTest`); the `.tpl.php` files that were beside them are deleted, and the `.tpl.php` engine stays for the `classic`
  and type-shell templates and for third-party plugins and themes.
  No jQuery in the built-in look. The look loads one script, `js/idno-2026.min.js`, as an ES module (`type="module"`: none of its names is a global, so it cannot shadow a library a plugin loads, as its shortened `L` once shadowed the map library; what a page needs from it is set on `window` by name, as `Alpine` is). Its requests are built on the site's address, which each shell prints on the root element (`data-site-url`, read by `modules/site.js`). The script holds (Alpine.js, Tiptap, and the modules in `frontend/src/js/modules/`, among them
  the @-mention autocomplete), and no jQuery or plugin of it (the onboarding shell, the last page that loaded jQuery, is gone; the pages of the installation are not
  templates and load nothing). `Tests/Unit/Templating/NoJqueryInTheBuiltInLookTest` fails for a `templates/default/**/*.html.twig` file of core or a bundled plugin, the `classic` `forms/link` template (which the user search's rows draw, because the site's template is on the JSON type there), the `classic` user search row and `Idno/Core/Actions.php` that calls `$(`, `$.`, `jQuery`, `mediaelementplayer`,
  `tinymce` or `.modal(`/`.tooltip(`/`.popover(`, and that the same test fails for a script a template of the look loads from `IdnoPlugins/` or `js/` that calls them (the libraries under `external/` and the look's own bundle excepted) (Alpine's `$el`, `$refs`, `$dispatch`, `${...}` and comments are not calls); a small behaviour is an inline script in plain DOM
  JavaScript or Alpine attributes in the template, not a change to `frontend/src` (a rebuild is not byte-identical). What the inline scripts of the look do:
  `entity/edit/footer` (every edit form: a second submit of a form is ignored while the first is sending, without disabling the buttons, which would drop the
  submit button's own `publish_status`; an empty required rich-text field takes the cursor), `admin/diagnostics` (fetches the page with `X-Requested-With: XMLHttpRequest`,
  which answers the report as text, into `#diagnostics-report-text`), the static page's
  advanced options (Alpine). The image field (`forms/input/image-file`) draws a script, guarded to run once, that shows a preview of the picture chosen in each file field (an object URL, let go of when another file is chosen; only `image/*` files; the file's name is the image's `alt`, set as a property), and the upload-limits script (`forms/upload/limits`) clears a field whose file is too big, which the preview sees as no file. The preview is the `.image-file-input .preview` rule of `frontend/src/css/components/forms.css`; the editor script loads no media module. Media posts play in the browser's own `<audio controls>` / `<video controls>` (no waveform, no MediaElement.js, no WaveSurfer: the plugin's
  `external/wavesurfer/` and its `shell/head` and `shell/footer` extensions are deleted); static pages are edited as HTML source in a plain `<textarea name="body">`,
  because the body is HTML the administrator wrote (forms, ids, `<style>`, frames) that Tiptap, which only keeps the markup its schema knows, would rewrite on the first
  edit; a browser submits that field's line breaks as CRLF. The `assets` setting names templates under `assets/` that every page draws; none ships (`mediaelementplayer`
  and `fitvids`, jQuery plugins, are deleted, with their Composer packages `npm-asset/mediaelement`, `npm-asset/vanilla-fitvids`, `npm-asset/exif-js`, `npm-asset/tinymce--tinymce-jquery` and `tinymce/tinymce`; jQuery itself and the jQuery plugins no page loaded, `npm-asset/jquery`, `rmm5t/jquery-timeago`, `npm-asset/bootstrap-toggle` and `npm-asset/bootstrap-accessibility-plugin`, are removed from `composer.json` as well), and a stored `assets` entry with no template draws nothing. `IdnoPlugins\Photo` no longer registers the `exif-js` asset.
  The page-level checks are in `Tests/Characterisation/BuiltInLookScriptsTest`.
  The Bootstrap-era `css/idno.css`, `css/idno.min.css` (and their SCSS sources) `js/modernizr/`, `js/idno.js` and `js/idno.min.js` (with their sources `js/src/classes/`, `js/src/lib/` and `js/src/Idno.js`) were deleted when nothing drew them. The Grunt build
  (`Gruntfile.js`, `npm run grunt`) remains for the service worker (`build-js`), the language
  catalogues (`build-lang`) and the JavaScript linter (`test`); it builds no style sheet; it does not build Idno 2026's files, which the `frontend/` build writes. The guide for plugin and theme authors,
  `docs/developers/plugins/upgrading.md` (what still works, what a `.tpl.php` template that a Twig template draws now gets, how to convert one), is pinned
  by `Tests/Kernel/UpgradingGuideTest` (its before and after draw the same markup; the example blocks are read from the guide); `.tpl.php` support ends in 3.0.
- Tests: `Tests/Unit/Templating/` (`TemplateNameTest`, `TypeChainTest`, `ClassicTemplatesTest`, `TemplateLocatorTest`, `SlotRegistryTest`,
  `TemplateRendererTest`, `CascadeTwigLoaderTest`, `IdnoTwigExtensionTest`), `Tests/Kernel/BuiltInLookTest`, `ClassicEscapingCoverageTest` (which escaping tests also run on the `classic` template a feed draws, through the rss chain), `StaticAssetsTest` (in the unit tier), `UpgradingGuideTest`, `TemplateServicesTest`, `TemplateCachesTest` (nothing under the upload path;
  Twig's cache is in the kernel's cache directory), and the
  contract and golden pages named under "Build & Test" (docs/agents/testing.md).

#### Markdown output

- Which pages stay out of Markdown is decided from how the page's route was registered: `PageHandler` records the page classes registered under a pattern starting `/?(account|admin)(/|$)` (`addRoute()`/`hijackRoute()`, `isSettingsPage($class)`; `isAccountPage()` stays for `/account/` only, which closes it to API requests), so `//admin/email` and a request seen as https on an http site are settings pages as `/admin/email` is. An explicit `_t` that is not Markdown wins over the `.md` suffix (`/permalink.md?_t=json` is JSON). On a page that is not a permalink the canonical `Link` header and the front matter `link` are the page's address WITHOUT its query string (`DefaultTemplate::markdownPageAddress()`): a reset code or an email address in the address is not echoed.

Every page but a settings page can be fetched as Markdown, and a post's permalink in three ways (proposed by John Evdemon, idno/idno#3407, whose
standalone implementation, https://github.com/jevdemon/idno-markdown, was the reference for the behaviour of permalinks). The pieces:

- A permalink served by a controller (`#[SitePage(markdownPermalink: true)]`): the router matches the `.md` form with the route (a free last parameter `[^/]+`
  takes `abc.md`), `PageRequestListener` takes the suffix off that parameter and sets `PageContext::markdownSuffixRequested()`, and `LegacyPageLifecycle::enter()`
  selects the `markdown` type first, as `selectMarkdownIfWanted()` did (an explicit other `_t` wins); the controller then checks the viewer and draws as a
  permalink page does. A legacy page has no `.md` form (the Legacy pages plugin serves a `MarkdownPermalink` page class as HTML only).
- Asking ANY page: `?_t=markdown`, or `?_t=md` (`TypeChain::requested()` is the one place the short name is read: `Page::init()`
  and `DefaultTemplate::autodetectTemplateType()` pass a `_t` value through it). `markdown` is an ordinary requestable template
  type (`TypeChain`: `markdown`, `classic`, `default`; `.tpl.php` only), so the page runs as it does for any type, with its own
  gatekeepers, and its shell is `templates/markdown/shell.tpl.php`.
- Asking a PERMALINK, three more ways: the suffix `.md` on its path, `?format=markdown`, or an `Accept` header that names
  `text/markdown` with a quality above 0 that no other range of the header exceeds (`Idno\Markdown\MarkdownRequest`, pure:
  `text/markdown, text/html` is Markdown, a tie going to the type the client named; `text/html, text/markdown;q=0.9`, `*/*`,
  `text/*` and a browser's header are HTML; a header over 2000 bytes is not read). The suffix and the query values ask whatever
  the header says; a request that names another `_t` or `format` has chosen, and the header is not asked. Only the two permalink
  pages ask these (`Idno\Pages\Entity\View`, `IdnoPlugins\StaticPages\Pages\View`: the page of `PageController::view()`): on any other page `?format=markdown` and the
  header change nothing and `.md` is no address (`MarkdownOutputTest::testOnlyAPermalinkAnswersTheSuffixTheFormatAndTheAcceptHeader`).
- A permalink page calls `Page::sendVaryAccept()` and `Page::selectMarkdownIfWanted()` FIRST in `getContent()` (the type is
  selected when `Page::wantsMarkdown()`), then makes its own checks (the entity exists, `canRead()`, the static page's
  forward), then `Page::drawMarkdown($object)` when `wantsMarkdown()`. So a private post, a draft and a missing post answer with
  the STATUS the HTML permalink has for that viewer (410 for a post that is missing or that the viewer may not read), as a Markdown document of that error page (its title and text),
  and never with anything of the post: `drawMarkdown()` is the only thing that names the entity to the shell (the template
  variable `markdown_entity`), and it is called only after the checks. A third-party permalink page does the same three calls and
  implements `MarkdownPermalink` (next bullet).
- The `.md` suffix of a routed page is decided in ONE place, `PageHandler::routedFor()`, which `LegacyRoutedPages` asks: for a GET or
  HEAD whose path ends in `.md` (lower case, after a non-empty last segment), when the path AS GIVEN matches no route and the
  path without the suffix is routed to a class that implements the marker interface `Idno\Common\MarkdownPermalink` (the
  permalink's `Idno\Pages\Entity\View`), the action is given the path without the suffix and the request is marked
  (`_idno_markdown_suffix`, read into `PageContext::markdownSuffixRequested()`). Anything else is left exactly as it was, so no address that was served changes
  its meaning: `index.md`, `session/login.md`, `<permalink>.md.md`, `<permalink>.MD`, `<permalink>.md/` and a POST are the 404
  they were. The older permalink routes take anything after the entity's id (`/entry/:id/.*`, `/bookmark/`, `/event/`, `/rsvp/`),
  so a path ending in `.md` matches them AS GIVEN: when the page of the route that matches as given is a `MarkdownPermalink`,
  the request is remembered as a Markdown one too and the path is routed unchanged (`/entry/<id>/title.md` is the post, as
  Markdown; before, it was the same post as HTML). The other address that changes: `<permalink route>/<no such slug>.md` was a
  404 (no route) and is now what the permalink of a missing post is (410, as Markdown). The lookup of `PageHandler` is the
  old router's (Toro's) own lookup, written again: `Tests/Unit/Markdown/RouteLookupTest` serves a table of
  patterns and paths through `Toro::serve()` and fails if the two ever disagree. `REQUEST_URI` keeps the suffix (`Page::currentUrl()`); slug routes still match no dot.
- The headers are `ShellHeaders`'s `markdown` list (`DefaultTemplate::sendMarkdownHeaders()` sends it alone, for a caller of its own; `sendShellHeaders()` sends it, so every `drawPage()` of the
  type; no template sends one): `Content-Type: text/markdown; charset=utf-8`, `X-Content-Type-Options: nosniff`,
  `Access-Control-Allow-Origin: *` (as every web page has), and, only when the status is 200, `Link: <address>; rel="canonical"`: the entity's `getURL()` on its permalink,
  else the page's own address without `_t` (only an http(s) address with no `<`, `>` or white space). `Vary: Accept` is on
  EVERY answer of the two permalink pages (the HTML page, the Markdown, the 403 and 410, a HEAD and a 304) and on no other page,
  whose answer does not depend on the header.
- What the shell writes, always YAML front matter first:
  - a permalink (`markdown_entity`): the field names of an RSS 2.0 item, in this order: `title` (as an RSS item's: the
    entity's title, else five words of its description, else `New <type>`), `author` (the owner's name; left out with no owner),
    `pubDate` (`DATE_RSS` of `created`), `description` (the `short_description`, else a sample of the description with tags
    replaced by spaces; left out when empty or equal to the title), `link` (`getURL()`), `guid` (the post's public id) and `category` (a
    list: `getTags()` without `#`, no duplicates; left out when empty); then the content: an `In reply to` line for each http(s)
    `inreplyto`, and the entity's own HTML, `$object->draw(true)` (the feed view: `entity/<Class>` of the `markdown` type, else the
    `classic` file a feed draws), through `sanitize_html()` and `HtmlToMarkdown`. No `# title` heading: the title is in the
    front matter;
  - a page that lists posts (the template variable `items` holds entities and the status is 200: the home page, a profile, a
    tag, a search, `content/all`): `title` (the page's, else the site's), `description` (the page's; left out when empty or
    the title) and `link` (the page's address without `_t`); then `# title`, and for each item `## [title](permalink)`, a line
    `*author, pubDate*` and its content as above (each item in full, as in the RSS feed; the list is the page's own, so it
    holds what this viewer may read), and last a rule and `Newer` / `Older` links to the neighbouring pages of the list
    (`offset`, `count` and the `items_per_page` setting), which keep `_t`. The page's `body` is not used;
  - a SETTINGS page (`DefaultTemplate::isSettingsPage()`: an address under a root that has a shell of its own, `admin` and
    `account`, or a page class registered for a route under `/account/`): `title`, `description`, `link` and ONE line saying the
    page has no Markdown form. Its `body` is NEVER printed, for anyone: these pages hold stored secrets, and although the
    converter removes forms and their fields, the `classic` templates this type falls back to print some in their TEXT (the
    IndiePub account page printed each access token: found by
    `MarkdownOutputChangedSiteTest::testTheSettingsPagesAsMarkdownHoldNoSecret`, which stores an SMTP user name and password, API keys,
    access tokens, a webhook address and a stylesheet and asks for the email, tools, IndiePub, webhooks,
    styles, settings and admin pages as the administrator, a member and a visitor). The registration and password pages are
    under `/account/` and answer the same line. Keep a page that shows a secret under `/admin/` or `/account/`;
  - any other page (a form, an error page of any status): `title`, `description`, `link` and the page's `body`, converted. The
    converter removes forms and their controls, so no field value and no form token is in the document. The page's own access
    rules apply as for HTML;
  - NOT Markdown: the pages of the installation and of the setup step (`Idno\Install\InstallPage`: self-contained HTML, answered
    before any page class runs), whatever type is asked for. The account forms have no Markdown form
    (`MarkdownOutputTest::testTheAccountFormsHaveNoMarkdownForm`).
  Bundled types with a `markdown` entity template of their own, because the `classic` feed view lacks what matters or draws
  what must not be there: Media (a link to each file, labelled Audio or Video), Like (`Bookmarked:`, `Liked:` or `Reposted:`
  and a link to the target, only if http(s)), Checkin (the place name and the coordinates as the viewer may see them,
  from `locationFor()`: see "Where a post is" (docs/agents/security.md) under Security; linked to OpenStreetMap) and StaticPage (the body alone: the `classic` one draws the
  administrator's controls). Status, Reply, Entry, Photo, Event and RSVP draw their `classic` templates. These templates print
  HTML (escaped with `htmlspecialchars()`, addresses through `UrlValidator::httpUrl()`), never Markdown: the converter is the
  one place Markdown is made, and the shell builds its own headings and links as HTML for it too.
  `templates/markdown/forms/output/tags.tpl.php` draws nothing, so no entity template's row of tag links is in a document.
- Never put a secret in the Markdown shell from a template variable: unlike the JSON shell it prints only the title, the
  description and the converted body, and it must stay so.
- `Idno\Markdown\FrontMatter::render()` (pure) writes every value as a YAML DOUBLE-QUOTED scalar on one line, whatever it holds
  (`\\`, `\"`, `\n`, `\r`, `\t`, `\0`, `\xNN` for the other C0 and C1 characters, `\L`, `\P`, `\uFEFF`; bytes that are not UTF-8
  replaced), so a value is never a comment, a list, a mapping, another key or the end of the block; a key must match
  `[A-Za-z][A-Za-z0-9_]*`; null and an empty list are left out. The shell also reduces each value to one line of text first.
  `Tests/Unit/Markdown/FrontMatterTest` reads the block back with symfony/yaml (a development dependency, for the tests only).
- `Idno\Markdown\HtmlToMarkdown` (pure; built with the site's address) parses the HTML with `Dom\HTMLDocument`, removes
  `script`, `style`, `iframe`, `noscript`, `template`, `object`, `embed`, forms and their controls, `svg`, `canvas`, `map`,
  `head`, `title`, `link` and `meta` with what they hold, turns an `audio` or `video` element into a link to each of its files,
  makes addresses absolute (`/x` against the site's origin, `x` against the site's address, `//host` with the site's scheme),
  keeps a link only if it is http, https or mailto (else its text) and a picture only if it is http or https (else its
  alternative text), and gives the rest to `league/html-to-markdown` (ATX headings, unknown elements stripped to their text,
  tables converted; text is escaped by the library, `<` as `&lt;`, so no HTML element can come out of text), then removes the
  white space the HTML's layout left where it means nothing in Markdown (never inside a fenced code block). No HTML element
  is ever in the output.
- Tests: `Tests/Unit/Markdown/` (the three classes, without the legacy application), `Tests/Templating/MarkdownOutputTest`
  (over HTTP on a seeded private site: the ways into a permalink, the headers, the Accept table, a private post and a draft for
  a visitor, another member and the owner, a missing post, any page by `?_t=`, the lists and their pages, what only a permalink
  answers, each bundled content type, hostile values), `TemplateTypeRequestTest` and the golden pages `non-html/markdown-*.md`
  (each content type's permalink, the home page and its second page, a profile, a tag, a search, the login page, a 404 and a
  private post for a visitor; and for the logged-in administrator a post, a private post, the home page and the admin page: the
  owner's document has none of the owner's controls). `markdown` is one of `FallbackTrace::TYPES`, so `NonHtmlReachTest` holds
  it to the rule of the other non-HTML types (no `default` file is reached but a listed page body) and
  `fixtures/fallback-trace.php` pins the `classic` files its pages draw.

#### Translation

`Idno\Core\Language` (`Idno::site()->language()`) translates from gettext catalogues without the gettext
extension: `ext-gettext` is not required, no gettext function (`gettext`, `dgettext`, `ngettext`,
`bindtextdomain`, `textdomain`, ...) is called anywhere, and `Language` calls neither `putenv()` nor
`setlocale()`, so the process's locale is never changed (`Tests/Unit/Translation/NoGettextTest` finds a gettext
call by tokens (it does not see `call_user_func('gettext')` and the like, which a second check of string literals does, nor a `setlocale()` or `putenv()` call in the translation code, which a third forbids) in `Idno/`, `IdnoPlugins/`, `ConsolePlugins/`, `Themes/` and `templates/`, and reports a bare `_()`, which is
PHP's alias of `gettext()`, as well; `Idno\Core\Language::_()` is a method and is not one). Nothing in the repository
depended on the process locale: the one `strftime()` (IndiePub's account template) formats digits only. Code that
needs a locale sets it itself.

- The More menu and the shared extension points. Every post, every comment and every profile has ONE menu: `shell/moremenu.html.twig` (variables `label`, `copy_url`, `menu_items` as markup; a `<details class="idno-more" data-idno-more-menu>` whose `<summary role="button" aria-haspopup="menu" aria-expanded>` opens a `role="menu"` list that starts with "Copy link"; it opens with no script, and `frontend/src/js/modules/moremenu.js` (no jQuery, no inline script) keeps `aria-expanded` right, closes it on Escape and on a click outside, returns the focus to the button, moves between the items with the arrow keys, and copies the link, saying so in the `role="status"` span). The three wrappers are `content/menu.html.twig` (a post: the owner's Edit and Delete, `object.canEdit()`, then `content/menu/items`; drawn by `content/end` in the entry footer, and `content/edit.html.twig` now draws only the post type's own edit extras, so a post has one menu, never two), `entity/annotations/menu.html.twig` (a comment: the Delete of whoever `canEditAnnotation()`, then `entity/annotations/menu/items`, with `object`, `annotation` and `annotation_permalink`; the comment's anchor is `Entity::annotationAnchor($localUrl)` = `annotation-<key>`, the Twig function `annotation_anchor`, and "Copy link" copies the post's address with `#annotation-<key>`) and `entity/User/menu.html.twig` (a profile: `entity/User/menu/items` with `user`). The menu items are `<a class="idno-more-item" role="menuitem">` (or an `action_link` with that class; `idno-more-item-danger` for a destructive one): a plugin adds one with `extendTemplate('content/menu/items', 'myplugin/menu/post')` in `registerPages()`, in Twig or PHP. Nothing is drawn for a viewer to whom the wrapper has nothing, and a menu with only "Copy link" is still drawn (the link is for everyone). The other shared points, all drawn with `idno_include()` of a name that has no template of its own, so they hold only what plugins registered: `admin/menu/items`, `shell/nav/items` (in the side navigation after Profile; the variable `nav_current` is the current page's key), `shell/toolbar/personal/items` (this branch has no toolbar: the signed-in member's own items, in the side navigation before Settings), `entity/User/profile/actions` (buttons in the profile's header, in `.idno-profile-actions`, with `user`) and `forms/components/usersearch/user/actions` (the member search's row, for another member's row only, with `user`; the search answers JSON, so the live row is the CLASSIC `forms/components/usersearch/user.tpl.php`, which has the point too, and the rows are drawn on a template that shares the site's registrations: `LegacyMembers::search` calls `useSlots()`). `classic` has no copy of the menus (only a feed, JSON or Markdown type reaches `classic`, and none draws a menu; a third-party template type, `[type, classic, default]`, would draw classic's post footer without one: a known limit), except the member search's row. A post's menu takes the owner from `content/end` (`owner`), so a post costs no lookup of its own. Pinned by `Tests/Templating/MoreMenuAndExtensionPointsTest`, which registers an item at each point from a probe plugin.
- Confirmations. A control asks "Are you sure?" the plain way: an `onclick` that calls `confirm('...')` (`forms/link` with `confirm` and `confirm-text`, or a button's own `onclick="return confirm(...)"`). The look's script (`frontend/src/js/modules/confirm.js`) shows the question in the site's own `<dialog class="idno-confirm">` instead of the browser's box, and carries on with what the control does after a yes; without the script it is the browser's box. The words of its two buttons are on the tag that loads the script (`data-confirm-ok`, `data-confirm-cancel`, in `shell/footerjavascript` and the admin and account shells). Do not add another confirmation mechanism to a template.
- Adding visible text (the rules a change follows; `docs/developers/languages/index.md` is the contributor's version, "Adding or changing text in Idno or a bundled plugin"). Every word a person reads goes through translation: `t()`, `t_html()` or `t_plural()` in a Twig template, `Language::_()`, `esc_()` or `plural()` (or `TemplateTranslation`) in PHP, a `Message` where the reader's language is not known yet. A sentence is one string with placeholders, never joined pieces; a count that can be one is a plural; a label's colon is part of its string. Then run `composer console -- build-lang all` (or `core`, or `plugin:<Name>`: it writes the `.pot` templates and adds the new strings, empty, to the nine catalogues, `SiteLanguages::LOCALES`: `sw_KE`, `es_ES`, `fr_FR`, `de_DE`, `nl_NL`, `ja_JP`, `ko_KR`, `ms_MY`, `zh_CN`), fill the new strings in all nine (a sheet: `idno:translations:sheet-export` and `sheet-import`, or the `.po` files), and finish only when `composer console -- idno:translations:check --complete` passes for every language. A word a language keeps in English goes in `languages/checks/same-as-english.txt` or `same-as-english.<locale>.txt`; a recurring term goes in `languages/glossary.csv`; a catalogue keeps its `X-Idno-Review` mark (a new language starts as `machine`; `idno:translations:mark-reviewed` changes it, never an import). Two guards catch text that bypasses translation: `Tests/Templating/UntranslatedTemplateTextTest` (the Twig templates) and `Tests/Unit/Translation/UntranslatedMessagesTest` (messages and form errors a page leaves for a reader). The site's language is the administrator's setting `language` (below and `docs/agents/configuration.md`).
- `Idno\Translation\CatalogueLoader` (built with new; `Idno/Translation/` is NOT in
  `CodeFingerprint::SERVICE_DIRECTORIES` and `config/` references nothing in it: it is a helper of the legacy
  `Language`, so it is not a service; it depends on neither `Idno\Legacy` nor `Idno::site()`) reads
  `<directory>/<locale>/LC_MESSAGES/<domain>.po`, else `.mo`. `load($directory, $domain, $locale)` gives the singular entries (source string => translation),
  `loadPlurals()` the plural ones (`singular . "\0" . plural` => one string for each form) and `locales($directory, $domain)` the sorted locale directories that hold the domain. A `.po` is read by
  `Idno\Translation\PoFile::parse()` (our own parser, so the run-time reader and the translation tools cannot disagree: `PoFile` holds the headers, the header comments and the entries as `PoEntry`, with context, flags, references and comments;
  `msgid`, `msgid_plural`, `msgctxt` and `msgstr[n]` (any number of digits) over continued lines, escapes decoded (`\n \t \r \a \b \f \v \" \\`, octal `\303` and hex `\xC3` bytes as `msgcat --escape` writes them; any other sequence and anything that would make a NUL byte stays as typed), `#~` entries are not entries, a line it does not understand is skipped and it never throws; `render()` writes the file back, one quoted line for each line break, and reading the result gives the same catalogue); a `.mo` by
  `symfony/translation`'s `MoFileLoader`, which gives singular entries only (a plural row of a `.mo` is left out: it cannot be told from a string with a bar in it once Symfony has joined it). What is kept from a `.po`: entries that are not fuzzy, not obsolete, have no `msgctxt` (Idno has no context lookup, so a context entry is never used) and whose translation is not empty;
  a plural entry only when every form is non-empty. Which locale directory: the exact locale
  (`fr_CA`), then the bare language (`fr`), then the FIRST directory of that catalogue named `<language>_*` in sorted order
  that has the domain (`fr_FR`), so a visitor asking for `fr` or `fr_CA` gets `fr_FR` when that is all there is (a deliberate
  improvement over gettext). The one exception is Traditional Chinese (`LocaleNegotiator::isTraditionalChinese()`, the one rule every lookup goes through,
  the site's translations and the installer alike): the script decides first (`Hant` is Traditional, `Hans` is not whatever the region, so `zh_Hans_HK` is Simplified), then with no script `TW`, `HK` and `MO` are; such a locale is found only by its exact directory, never by `zh` or `zh_*`, so the reader sees English rather than `zh_CN`. Those directory names come from the catalogue's own directory, each is checked against
  `LocaleNegotiator::PATTERN` before use, and the listing is made once per (directory, language) for the process;
  `has()` and `load()` use the same lookup. A missing directory or file is `[]`. A file that cannot be read (bad magic, over 16 MiB, ...) never throws: `[]`
  and ONE warning that names the file as `<locale>/LC_MESSAGES/<file>` (never the server's path). The locale and the domain
  (`[A-Za-z0-9_-]{1,64}`) are validated (patterns end in `\z`, which `$` does not: `$` matches before a trailing newline)
  BEFORE a path is built from them. A catalogue is read the first time it is looked
  up and kept while its locale is one of the two most recently read (a static array keyed by the file, its size and its modification time, and the locale it was asked for:
  the locale served and one other, so a mail in another locale and back reads nothing twice; both maps together; `CatalogueLoader::keepOnly()` drops all but one locale, `forget()` everything, for tests and the memory guard, which calls it after each test class); `has()` only looks for the file. There is no disk cache. Measured on the rig (SQLite), with no site language stored and the browser's `Accept-Language` set to `sw` or `en`, so that the only difference is the catalogue (the core template holds about 1,000 strings, all filled in Swahili): over 20 requests each, alternating after a warm-up, the home page took a median of 12.3 ms in English and 13.6 ms in Swahili (1.3 ms more, 13.2 to 14.8 ms against 11.9 to 15.6 ms), and the registration page 12.1 ms and 13.5 ms (1.4 ms more). Do not add a cache without a measurement that shows more than 5 ms.
- Plurals. `Idno\Translation\PluralRules` (pure) is a FIXED table, never the `Plural-Forms` expression of a file (that would be code read from a file): `index($locale, $count)` is the form for a count, using the absolute value (`-1` reads like `1`);
  `count($locale)` the number of forms (`nplurals`); `header($locale)` the `Plural-Forms` header; `formIsOnlyForTheCountOne($locale, $index)` says whether a form serves the count one and no other, which is what lets a translation of it leave the count out. The rules: one form for `ja`, `ko`, `zh`, `ms`;
  `n > 1` for `fr` (0 and 1 take the first form); `n != 1` for `en`, `es`, `de`, `nl`, `sw` and every language not in the table. A PHP caller asks `Idno::site()->language()->plural('%d star', '%d stars', $n, $subs = [])` (the substitutions are `[$count]`
  when empty), new code `TemplateTranslation::plural()` and a template `t_plural()`; `TemplateTranslation::locale()` is the locale whose core catalogue serves the page (`Language::servedLocale()`: the current locale when a `GetTextTranslation` of domain `idno` provides it, else `en_US`).
  Lookup: the first registered translation whose `getPluralForms($singular, $plural)` returns forms and has a non-empty one at the index the rule gives; else the English rule (singular for a count of 1 or -1), which fires `language/translation/missing-string` under `lang_debug`.
  `Idno\Core\Translation::getPluralForms()` (null) and `locales()` (empty) are not abstract, so third-party and `ArrayKeyTranslation` subclasses keep working and read by the English rule; `GetTextTranslation` overrides both and has `domain()`. `Language::knownLocales()` is the union of every registered translation's `locales()`.
  A translation whose placeholders do not fit the values (`vsprintf()` throws `\ValueError` or `\ArgumentCountError`) is replaced by its English source in `_()` and `plural()` alike, with ONE warning for each string for the process that names the first 60 characters of the source with control characters replaced, and never a value.
  Every count that can be one is a `plural()` (PHP) or `t_plural()` (Twig), also where a second value shares the sentence (the values are then given: `plural('...for another %d day.', '...for another %d days.', $days, [$address, $days])`); a sentence with two counts is written as two sentences; a count that cannot be one (a setting, a size, a range) stays in `t()`. `printTimezoneDiff()` builds its hours and minutes with `plural()` and joins them in `%s ahead` / `%s behind`.
  There is no `ngettext` anywhere (`NoGettextTest`).
- `Idno\Translation\LocaleNegotiator` (pure): `fromAcceptLanguage($header, $default = 'en_US')` reads the first twenty
  entries of the header (the header is ignored when over 1000 bytes) in the order of their weight (`q`, 1 when none; equal weights in the order written), skips an entry the
  browser refuses (`q=0`), the wildcard `*` and a value that is no locale, and takes the first that is a locale (`*,pt-BR;q=0.5` is `pt_BR`, `fr;q=0,de` is `de`; none is the default); each entry is
  read by `normalise()`, which removes `;q=`, an encoding (`.UTF-8`) and a modifier (`@latin`), turns `-` into
  `_`, lower-cases the language, upper-cases a two-letter region (`fr-fr` is `fr_FR`), title-cases a four-letter script
  (`zh-hant` is `zh_Hant`) and keeps any other subtag as given (`normalise()` is that rule for one value; an explicit locale
  given to `Language` and the console's environment go through it too); `fromEnvironment($env, $default)` reads
  `LANGUAGE` (its first entry) then `LANG` without `.encoding` or `@modifier`. The result matches
  `/^[a-z]{2,3}(_[A-Za-z0-9]{2,8})*\z/` (at most 35 bytes) or is the default (`*`, `C`, `POSIX`, a header
  with a line break or `../`, a 300-byte value). The locale comes from a request header, so this is what keeps it out of a path.
- `Language::__construct($language = null)`: an explicit locale, else (`LocaleChoice::forRequest()`) the logged-in user's `language` attribute (nothing
  in Idno sets it), then the site's `language` setting (chosen in the site settings, or set by `config.ini` or `IDNO_LANGUAGE`; unset on a site whose administrator has chosen none), then the first language
  of the browser's `Accept-Language`, by weight, that the core catalogue serves (`en` listed before a served language is English; a reader who asked for Traditional Chinese is never given Simplified; when
  none is served, the first asked for, which a plugin's catalogue may serve), else `en_US`; the console's is the environment's (`LocaleChoice::forConsole()`, under `IDNO_CONSOLE`: the site language
  is not the terminal's); always through `LocaleNegotiator::normalise()`. `htmlTag()` is what `<html lang>`, `Content-Language` and an RSS feed's `<language>` say (the template variable `lang`, set by
  `Variables.php`; the old setting `lang` is not read): `en` for an English locale and for one the core catalogue does not serve, else the locale as a BCP 47 tag (`sw_KE` is `sw-KE`). `_()`, `esc_()`, `get()`,
  `getTranslation()`, `register()`, `getLanguage()` and `detectBrowserLanguage()` keep their signatures; lookup is the same: registration order, the first translation
  whose string is non-empty and differs from the key, else the key. `register()` keeps a translation only if `canProvide()` is true for the locale.
- The catalogue tooling (`Idno/Translation/`, pure, nothing of the legacy application): `Idno\Core\PotGenerator` extracts `->_()`, `->esc_()`, `->translate()`, `->plural('one', 'other', ...)` and the Twig calls above, with a `// translators: ...` (PHP) or `{# translators: ... #}` (Twig) comment above a call as the entry's `#.` lines and `php-format` on every string that has a placeholder; strings are written one line for each line break, and a template whose strings did not change keeps its `POT-Creation-Date`.
  `ShippedCatalogues::domains($projectDir)` is what ships: the core (`languages/source/idno.pot`, catalogues in `languages/<locale>/LC_MESSAGES/idno.po`) and each bundled plugin (the `!IdnoPlugins/<Name>` lines of `.gitignore`; `IdnoPlugins/<Name>/languages/<name>.pot` and `<locale>/LC_MESSAGES/<name>.po`). `build-lang` writes the templates and, for those domains only, `CatalogueMerge::merge()`s each into the catalogue of every locale that has one and of every locale of `SiteLanguages::LOCALES` (new strings arrive empty, strings the code lost are dropped, translations, translator comments, flags, the header's own lines and the review mark stay; the header's `Language`, `Content-Type`, `Plural-Forms` and `X-Idno-Review` are set).
  The review state of a language is `X-Idno-Review: machine|reviewed` in each catalogue's header (never the `fuzzy` flag, which the site does not read): `CatalogueLoader::reviewState()` reads the header block only, `SiteLanguages::offered()` lists English and each language of `LOCALES` whose core catalogue exists (registered by hand in `config/services.php`, with the project directory), and `idno:translations:mark-reviewed` changes the mark of every catalogue of a locale.
  `CatalogueCheck` is the mechanical rules, one plain sentence for each problem: (a) no entry twice, none the site reads differently from the tools (a fuzzy or context entry that looks translated), (b) the header (`Language`, UTF-8, `nplurals`, the review state), (c) the template's strings and no others (and with `--complete` all translated, none fuzzy), (d) `printf` placeholders as the source has them (`PrintfFormat`, PHP's grammar: the same conversions in the same order or all numbered, no stray percent sign, `%%` only where the source has one), (e) the same HTML tags with their attributes and no new `<`, `>` or entity, (f) a counted string has the language's number of forms, each filled, none with a bar, each with the count's placeholder (a form that serves only the count one may leave it out), (g) the same line breaks and white space at both ends, (h) not an untouched copy of the English unless the string is in `languages/checks/same-as-english.txt` or `same-as-english.<locale>.txt` (one exact string for each line; `#` starts a comment) or has no letter in it. `checkEntry()` is rules (d) to (h) for one entry. `ShippedCatalogues::problems()` runs it over what ships; `idno:translations:check [locale] [--complete]` prints the problems and exits 1, and `Tests/Unit/Translation/ShippedCataloguesTest` is the guard (rules (a) to (h) without `--complete`, so a string added since and not yet translated shows in English and does not fail, and every template holds exactly the strings the code has).
  `ReviewSheet` (with `SheetCsv`, the file format) is the catalogue as a spreadsheet for people who are not developers (`idno:translations:sheet-export <locale> <file> [--context] [--force]`, `sheet-import <locale> <file>`; both build `new ReviewSheet(new CatalogueCheck())` over `ShippedCatalogues::domains()` and read and write files only). The export is UTF-8 with a byte order mark, CRLF, every field quoted, one row for each string (each form of a counted one; a one-form language has one row, showing the plural English), sorted by the area of its first reference (`ReviewSheet::AREAS`, first prefix wins, a plugin's references qualified with `IdnoPlugins/<Name>/`, a leading `./` dropped), in the columns `Row`, `Where it appears`, `English`, `<language name> now` (the name from `SiteLanguages::LOCALES`, else the locale), `Your correction`, `Comment`, `Form`, `Notes`, `File` and, with `--context`, `Context`. `Row` is `r` and the first ten hex characters of `sha1(domain, msgid, msgid_plural, form)` joined by NULs (the letter keeps a spreadsheet from reading it as a number) (the domain is in it: the same English in two domains is two rows). A cell that starts (after any apostrophes) with `=`, `+`, `-`, `@`, a tab or a carriage return is written with one apostrophe in front so a spreadsheet shows it as text; the import takes off one apostrophe from such a cell and nothing else (`SheetCsv::protect()` and `unprotect()`). The import reads what Excel, LibreOffice and Google Sheets save (a byte order mark or none, UTF-16 "Unicode text", CRLF, LF or CR, a comma, semicolon or tab, any column order, extra columns, rows sorted or deleted, a `Row` cell with an apostrophe or capitals, a trailing space, smart quotes inside a tag, Windows line ends in a correction) and takes a correction only for a row whose `Row` names a string of the template and whose English still equals that string's (compared loosely: quotes, white space). A correction gets the English's white space at its ends, then `CatalogueCheck::checkEntry()` (a counted string is checked once, with every form its rows and the catalogue give, so one filled form of two is refused); one that passes replaces that entry's translation (the fuzzy flag goes), is added if the catalogue lacks the entry, and nothing else in the file changes (a missing catalogue is created with `CatalogueMerge::merge()`). A sheet whose `<name> now` header names another language than the locale is refused whole (`\InvalidArgumentException`, nothing written); a correction with a control character (`\p{Cc}` but the line break, a tab unless the English has one, `\p{Zl}`, `\p{Zp}`, the bidirectional overrides) is refused as a row, and `PoFile` never writes a raw control byte (`\x00-\x1f` are escaped). What the report shows of a sheet's text has control, format and separator characters replaced, and the list is cut after 50 rows. A row that is not taken (no `Row`, unknown or shared `Row`, the same `Row` twice, changed English, a failed check, a correction over 20000 characters) is reported with its spreadsheet row number; the others are written, and the command exits 1. A file that is not UTF-8, has no `Row`/`English`/`Your correction` columns or is over `ReviewSheet::MAX_BYTES` (8 MB) (or is a workbook, or Unicode text with no marker) is refused whole with an `\InvalidArgumentException` the command prints. The import never changes `X-Idno-Review`; only `idno:translations:mark-reviewed` does. How reviewers use the sheet: `docs/developers/languages/reviewing.md`.
  Every word the built-in look and the mail templates show goes through `t()`, `t_html()` or `t_plural()`: `Tests/Templating/UntranslatedTemplateTextTest` reads each Twig file of `default`, `email` and `email-text` in core and the bundled plugins with Twig's lexer, puts a mark where each Twig tag was, drops comments, `<script>`, `<style>`, `<code>`, `<pre>`, `<kbd>`, `<samp>`, entities, web and mail addresses, and reports each run of two or more letters in the text between tags and in the `title`, `alt`, `placeholder` and `aria-label` values (and the `value` of a submit, button or reset input; a Twig tag between a tag's name and its attributes is white space) (in a `.txt.twig` mail, in all the text) that is not in `Tests/Templating/fixtures/untranslated-text-allowlist.php` (file => word => reason: a product, format or protocol name, or the name of a field a program reads, never a label or a sentence; an entry that matches nothing fails the test). A word printed by an expression (`{{ cond ? 'Save' : 'Send' }}`) is not seen: write `t()` in the expression. The `.tpl.php` templates (`classic`, drawn for feeds and ActivityPub, and a third party's) are not read. A sentence around a link that comes from another site is a `t_html()` with the address as a `%s`; when the link's own markup has to keep its white space, the template builds the link with `{% set link %}...{% endset %}` and passes it as a `Markup` sub (`entity/annotations/replies`).
    The check-in map's credit is one string, `© %s contributors`, shown in the form (`t_html`, with the OpenStreetMap link) and carried to the script as the box's `data-credit` (the same string with a literal `%s`, which `checkin-map.js` fills with its own link after escaping the text; a box without it is credited `© OpenStreetMap`).
  The guard reads the text of the Twig templates, not what an expression prints, and not the `.tpl.php` files: a joiner such as `' and '` in a `{{ ... }}` or a tooltip in a `classic` file is found by `UntranslatedTemplateTextTest::testNoTemplateJoinsWordsWithAnEnglishJoiner` (the joiners) and by review (the rest: the classic look holds alt texts, host examples and addresses that would need a list of their own).
  The rich-text editor (`forms/input/richtext`, the script `frontend/src/js/modules/editor.js`) gets its words from the page: the root `.idno-editor` carries the translated `data-link-prompt`, `data-image-prompt` and `data-placeholder` (the script reads them from `this.$root.dataset` and keeps English defaults when one is missing, as a third-party override of the template would leave it), the toolbar's `title`s and the heading `<option>`s are `t()` in the template, the heading select's look is the class `idno-editor-heading-select` of `frontend/src/css/components/editor.css`, and the hidden field is `hidden`. The look has no `style` attribute in this template.
  Tests that need a translated string bring their own in `qaa` (`Tests\Fixtures\TestCatalogue`) or read it from the catalogue at test time (`TranslationTest`), so the shipped catalogues can be corrected without touching a test.
- `Idno\Core\GetTextTranslation($domain = 'idno', $path = '')` keeps its name for third-party plugins: `canProvide($locale)` is
  true when `CatalogueLoader::has()` finds a catalogue for the locale (so an `en_US` request reads no file), and the catalogue is read at the first `getString()` or `getPluralForms()`, once per process. The core registration (`Idno::init()`) is domain `idno`, path
  `<root>/languages/`, matching `build-lang core`, which writes `languages/source/idno.pot` (`build-lang` is described above). Plugins register `new GetTextTranslation('<plugin>', __DIR__ . '/languages/')`. `ArrayKeyTranslation` subclasses work as before.
- `Idno\Storage\QuoteNormaliser::normalise()` (static, pure, in `$excludes`) is what `Language::uncurlQuotes()` used to
  hold, byte for byte (the search text of every record goes through it); the record store factory and the MongoDB
  import call it directly.
- `symfony/translation` is a dependency for its `.mo` loader only (a `.po` is read by `PoFile`). FrameworkBundle would enable its own translator once the
  package is there, so `config/packages/framework.php` switches `translator` off (`Idno\Core\Language` is the site's translator), pinned by `Tests/Kernel/TranslatorDisabledTest`.
- Tests: `Tests/Unit/Translation/` (`LocaleNegotiatorTest`, `LocaleChoiceTest`, `CatalogueLoaderTest` with the fixtures in `fixtures/`, `PluralRulesTest`, `PoFileTest`, `CatalogueMergeTest`, `CatalogueCheckTest`, `ShippedCataloguesTest`, `TranslationsCommandsTest`, `ReviewSheetTest`, `TranslationsSheetCommandsTest`, `LocalDatesTest`, `StandaloneTranslatorTest`, `UntranslatedMessagesTest`, `NoGettextTest`), `Tests/Templating/UntranslatedTemplateTextTest`, `Tests/Core/PotGeneratorTest`,
  `Tests/Unit/Storage/QuoteNormaliserTest`, `Tests/Kernel/LanguageAdapterTest`, `Tests/Kernel/TranslatorDisabledTest`,
  `Tests/Characterisation/SiteLanguageTest` (the site language on a site of its own: pages, `<html lang>` and feeds), `Tests/Characterisation/TranslationTest` (`Accept-Language` `fr-FR`, `fr`, `fr-fr` and `fr-CA` draw IdnoPlugins/Event's French string) and `Tests/Core/LanguageTest` (its fixture catalogues are under `Tests/Core/fixtures/languages/`). A string of core is shown translated in the locale `qaa` (nothing ships it) by `Tests\Fixtures\TestCatalogue` (`IDNO_TEST_TRANSLATIONS`: `AnnotationAndShortlinkPagesTest::testTheListsTitleIsTranslated`).
