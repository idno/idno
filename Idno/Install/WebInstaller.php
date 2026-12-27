<?php

declare(strict_types=1);

namespace Idno\Install;

use Idno\Config\BootConfig;
use Idno\Exceptions\ConfigurationException;
use Idno\Translation\Message;
use Idno\Translation\StandaloneTranslator;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The web installation of a site that has no configuration: check the server, name the site and its
 * domain, choose the database. It keeps nothing on the server between steps (what a step accepted
 * travels forward in hidden fields; the database password is asked last and never printed), and
 * writes nothing until the last step's every check has passed. Then it creates the database file
 * (SQLite) or connects (MySQL, MariaDB), writes configuration/config.ini once (never over a file
 * that is there), makes the setup token that lets this browser, and only it, create the site's
 * administrator, and sends the browser to the site, where the upgrade page creates the tables.
 *
 * Anyone who reaches an uninstalled site can run it, so: it takes no path from the request (the
 * SQLite database is always data/idno.sqlite under the project, uploads always Uploads/); a value
 * that is not a string counts as empty; a form is accepted only with the token of the cookie this
 * installer gave the browser.
 *
 * Its pages are drawn in the visitor's language: the boot configuration's `language`, else the browser's
 * `Accept-Language` (`StandaloneTranslator`, which reads the core catalogue from the project's `languages`
 * folder and nothing else). The request's value only ever picks among the catalogues that are there.
 */
final class WebInstaller
{
    public const COOKIE = 'idno_install';

    /**
     * What the page says for every failure to connect to a MySQL or MariaDB database: the installer of
     * an uninstalled site is open to anyone, who must not learn from it whether a host on the server's
     * network answers, whether a user exists or whether a database is there. The reason is logged.
     *
     * @return Message The one message shown to the visitor
     */
    public static function connectionFailed(): Message
    {
        return Message::of('Idno could not connect to that database with these settings. Check the database\'s name, the user, the password and the server name, and try again. If they are right, the reason is in the web server\'s error log.');
    }

    /**
     * @param InstallPaths    $paths    The project's folders and files the installer looks at and writes to
     * @param string          $cacheDir The kernel's cache directory (to say when it is a temporary one)
     * @param LoggerInterface $logger   Where the installer's warnings go (the reason a step failed, which the visitor is not told)
     * @param ?BootConfig     $config   The boot configuration, for the language it names (none: the browser's)
     */
    public function __construct(
        private readonly InstallPaths $paths,
        private readonly string $cacheDir = '',
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?BootConfig $config = null,
    )
    {
    }

    /**
     * Answers one request of the installer: the next page of the steps, or, after the last step, the redirect to the
     * site. Every response is sent with headers that keep it out of caches and search engines.
     *
     * @param Request $request The request to the installer
     *
     * @return Response The page of the step, or the redirect to the site once it is installed
     */
    public function handle(Request $request): Response
    {
        $nonce = base64_encode(random_bytes(18));
        $cookie = $request->cookies->get(self::COOKIE);
        $known = is_string($cookie) && preg_match('/\A[a-f0-9]{64}\z/', $cookie) === 1;
        if (!$known) {
            $cookie = bin2hex(random_bytes(32));
        }
        $token = self::fieldFor($cookie);
        $t = StandaloneTranslator::forBootConfig($request, $this->paths->root(), $this->config);
        $checks = $this->checks($request);
        $form = new InstallForm($request->request->all());
        $databaseValues = $form->databaseValues();
        if ($form->text('database') === '' && !$this->available($checks)['sqlite']) {
            $databaseValues['database'] = 'mysql';
        }

        $response = null;
        $html = null;
        if ($request->getRealMethod() !== 'POST') {
            $html = InstallPage::checks($t, $checks, $token, $nonce);
        } elseif (!$known || !hash_equals($token, $form->text('token'))) {
            $html = InstallPage::checks($t, $checks, $token, $nonce, '', Message::of('That form was opened too long ago, or in another browser. Please start again from here.'));
        } else {
            $rewrite = in_array($form->text('rewrite'), ['ok', 'fail'], true) ? $form->text('rewrite') : '';
            $uploads = in_array($form->text('uploads'), ['refused', 'served'], true) ? $form->text('uploads') : '';
            $step = $form->text('step');
            if (ServerChecks::blocking($checks) || ($step === 'check' && ($rewrite === 'fail' || $uploads === 'served')) || !in_array($step, ['check', 'site', 'database'], true)) {
                $html = InstallPage::checks($t, $checks, $token, $nonce, $rewrite, null, $uploads);
            } elseif ($step === 'check') {
                $html = InstallPage::site($t, ['title' => '', 'domain' => SiteAddress::fromHostHeader((string) $request->headers->get('Host', ''))], [], $token, $nonce);
            } elseif ($step === 'site' || $form->text('back') !== '') {
                $errors = $form->text('back') !== '' ? [] : $form->siteProblems();
                $html = $errors === [] && $form->text('back') === ''
                    ? InstallPage::database($t, $databaseValues, [], $this->available($checks), false, $token, $nonce)
                    : InstallPage::site($t, $form->siteValues(), $errors, $token, $nonce);
            } else {
                $result = $this->save($form, $checks, $request, $cookie);
                if ($result instanceof Response) {
                    $response = $result;
                } else {
                    // A message names a file under the project by its path from there, never the server's own path.
                    $result = array_map(fn (Message $message): Message => $message->withValues(fn (string $value): string => str_replace($this->paths->root() . '/', '', $value)), $result);
                    $html = isset($result['title']) || isset($result['domain'])
                        ? InstallPage::site($t, $form->siteValues(), $result, $token, $nonce)
                        : InstallPage::database($t, $databaseValues, array_diff_key($result, ['existing' => '']) + (isset($result['existing']) ? ['use_existing' => $result['existing']] : []), $this->available($checks), isset($result['existing']), $token, $nonce, isset($result['existing']) || isset($result['earlier']));
                }
            }
        }

        if ($response === null) {
            $response = new Response((string) $html, Response::HTTP_OK, [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Content-Security-Policy' => InstallPage::contentSecurityPolicy($nonce),
            ]);
            if ($request->getRealMethod() === 'HEAD') {
                $response->setContent('');
            }
        }
        if (!$known) {
            $response->headers->setCookie(Cookie::create(self::COOKIE, $cookie, 0, '/', null, self::secure($request), true, false, Cookie::SAMESITE_STRICT));
        }
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    /**
     * What a form of the browser holding this cookie carries, so that another site cannot post the
     * installer's forms for it.
     *
     * @param string $cookie The value of the installer cookie (64 hexadecimal characters)
     *
     * @return string The token the forms of that browser must carry
     */
    public static function fieldFor(string $cookie): string
    {
        return hash('sha256', 'idno-install-form:' . $cookie);
    }

    /**
     * Whether the browser reached the site over HTTPS: the connection itself, or what the server
     * in front of Idno says (X-Forwarded-Proto), as the site itself decides it.
     *
     * @param Request $request The request to check
     *
     * @return bool True when the request came in over HTTPS
     */
    public static function secure(Request $request): bool
    {
        return $request->isSecure() || strtolower(trim(explode(',', (string) $request->headers->get('X-Forwarded-Proto', ''))[0])) === 'https';
    }

    /**
     * @param Request $request The request to the installer, for its host, base path and protocol
     *
     * @return list<CheckResult> the results of the server checks, for this request
     */
    private function checks(Request $request): array
    {
        $temporary = realpath(sys_get_temp_dir());

        return ServerChecks::run($this->paths, [
            'secure' => self::secure($request),
            'host' => (string) $request->headers->get('Host', ''),
            'basePath' => $request->getBasePath(),
            'cacheInTemp' => $this->cacheDir !== '' && $temporary !== false && str_starts_with($this->cacheDir, $temporary . '/') && !str_starts_with($this->cacheDir, $this->paths->root() . '/'),
            'objectStorage' => $this->objectStoragePath() !== null,
        ]);
    }

    /**
     * The `s3://` upload path the environment (or the boot configuration) names, or null: the installer never takes a path from a request, and an
     * upload path that is object storage is only ever the administrator's own setting.
     *
     * @return string|null The path, or null when none is set or it is not object storage
     */
    private function objectStoragePath(): ?string
    {
        return $this->config === null ? null : ObjectStorageChoice::bootPath($this->config->all());
    }

    /**
     * @param list<CheckResult> $checks the results of the server checks
     * @return array{sqlite: bool, mysql: bool} which databases this server can offer
     */
    private function available(array $checks): array
    {
        return [
            'sqlite' => extension_loaded('pdo_sqlite') && ServerChecks::find($checks, 'data')?->state === CheckResult::OK,
            'mysql' => extension_loaded('pdo_mysql'),
        ];
    }

    /**
     * The last step: every check again, then the database, the configuration and the setup token.
     *
     * @param InstallForm       $form    The submitted form
     * @param list<CheckResult> $checks the results of the server checks
     * @param Request           $request The request to the installer
     * @param string            $cookie  The value of the installer cookie, which also becomes the setup token
     * @return Response|array<string, Message> The redirect to the site, or what is wrong by field
     *                                        (`existing`: the database holds a site and the form
     *                                        must confirm using it)
     */
    private function save(InstallForm $form, array $checks, Request $request, string $cookie): Response|array
    {
        $errors = $form->siteProblems();
        if ($errors !== []) {
            return $errors;
        }
        $home = new RedirectResponse($request->getBasePath() . '/', Response::HTTP_SEE_OTHER);
        if ($this->paths->existingConfigFiles() !== []) {
            return $home;
        }
        try {
            $type = DatabaseChoice::type($form->text('database'));
        } catch (ConfigurationException $e) {
            return ['database' => InstallProblem::of($e)];
        }
        $available = $this->available($checks);
        if (!$available[$type]) {
            return ['database' => Message::of('That choice is not available on this server. Choose the other one.')];
        }
        $url = SiteAddress::url($form->text('domain'));
        $objectStorage = $this->objectStoragePath();
        $upload = $objectStorage ?? $this->paths->uploadDir() . '/';
        $input = $type === 'sqlite'
            ? ['path' => '']
            : ['name' => $form->text('mysql_name'), 'user' => $form->text('mysql_user'), 'pass' => $form->raw('mysql_pass'), 'host' => $form->text('mysql_host')];
        if ($type === 'mysql') {
            $missing = [];
            if ($input['name'] === '') {
                $missing['mysql_name'] = Message::of('Enter the name of the database.');
            }
            if ($input['host'] === '') {
                $missing['mysql_host'] = Message::of('Enter the database server. It is almost always localhost.');
            }
            if ($missing !== []) {
                return $missing;
            }
        }

        // What an earlier site left on this server is read from the folders before anything is created, never from the request:
        // where there is any sign of one, setting up a site here (a new one on a database of the visitor's choosing too) needs the
        // code from the server, and nothing but that code is written until it is given.
        $signs = EarlierSite::signs($this->paths);
        $code = new InstallCode($this->paths);
        $proven = $code->matches($form->raw('install_code'));
        if ($signs !== [] && !$proven) {
            return $this->askForCode($code, $form, $request, Message::of('Idno found what an earlier Idno site left on this server (%s), and no configuration file. Until a site is set up, this installer answers whoever reaches this address first; so setting one up here needs proof that you can reach this server\'s files.', Message::joined(...EarlierSite::phrases($signs))), in_array(EarlierSite::DATABASE, $signs, true));
        }

        $config = new ConfigFile($this->paths);
        $choice = new DatabaseChoice($this->paths);
        $fileWasThere = file_exists($this->paths->sqliteFile());
        $cleanUp = function () use ($type, $fileWasThere): void {
            if ($type === 'sqlite' && !$fileWasThere) {
                foreach (['', '-wal', '-shm'] as $suffix) {
                    @unlink($this->paths->sqliteFile() . $suffix);
                }
            }
        };
        try {
            // What will be written is checked before anything is created.
            $config->assertWritable($type === 'sqlite'
                ? ['dbname' => $this->paths->sqliteFile(), 'uploadpath' => $upload, 'url' => $url]
            : ['dbname' => $input['name'], 'dbuser' => $input['user'], 'dbpass' => $input['pass'], 'dbhost' => $input['host'], 'uploadpath' => $upload, 'url' => $url]);
            $params = $choice->params($type, $input);
            $finding = $choice->inspect($params);
            if ($finding->kind === DatabaseFinding::REFUSED) {
                $cleanUp();

                return ['database' => $finding->message ?? Message::of('Idno cannot use this database.')];
            }
            if ($finding->holdsASite() && !($form->text('use_existing') === '1' && $proven)) {
                // Taking over a site's data, and giving it an address, needs the same proof.
                return $this->askForCode($code, $form, $request, Message::of('That database already holds an Idno site. To use it, show that you can reach this server\'s files.'), true);
            }
            // Files in object storage: the store is asked last, once everything that proves this visitor may set the site up has passed (so a request that
            // proves nothing never makes this server reach the store), and before the configuration is written (the site would come up unable to save a file).
            // What the visitor is told names nothing of the store; the reason is logged.
            if ($objectStorage !== null) {
                $store = ObjectStorageChoice::check($objectStorage, $this->config?->all() ?? []);
                if (!$store->ok()) {
                    $cleanUp();
                    $this->logger->warning('The installer could not use the object storage of the upload path: ' . $store->forLog());

                    return ['storage' => ObjectStorageChoice::visitorsMessage()];
                }
            }
            // A new site names the folder of its files after its first address; a site that is taken over keeps the folder it has (its stored settings or its files say which)
            $text = $config->build($params + ['uploadpath' => $upload, 'url' => $url] + ($finding->holdsASite() ? [] : ['file_path_host' => SiteAddress::filesFolder($url)]));
            if (!$config->writeOnce($text)) {
                // Another request wrote the configuration first (a double submit, a second tab): the
                // site is installed, and this request changes nothing.
                return $home;
            }
            if ($signs !== [] || $finding->holdsASite()) {
                $code->clear();
            }
        } catch (DatabaseConnectionFailed $e) {
            // Only connecting to a MySQL server throws this, and that creates no file: nothing to clean up.
            $this->logger->warning('The installer could not connect to the chosen database: ' . $e->getMessage() . ($e->getPrevious() !== null ? ' (' . $e->getPrevious()::class . ' ' . $e->getPrevious()->getCode() . ')' : ''));

            return ['database' => self::connectionFailed()];
        } catch (ConfigurationException $e) {
            $cleanUp();

            return [self::fieldOf($e->getMessage(), $type) => InstallProblem::of($e)];
        } catch (\Throwable $e) {
            $cleanUp();
            $this->logger->warning('The installer could not read the chosen database: ' . $e::class . ': ' . substr((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $e->getMessage()), 0, 500));

            return ['database' => Message::of('Idno could not read that database. Check its settings and try again.')];
        }

        // The upload folder refuses everything itself on Apache, beside the rules of every shipped configuration.
        if ($objectStorage === null && !UploadFolder::protect($this->paths->uploadDir())) {
            $this->logger->warning('The installer could not write Uploads/.htaccess: the web server\'s own configuration must refuse the folder Uploads.');
        }

        // The setup token is the random value this browser already holds (its installer cookie): if
        // this response never reaches the browser (a double click on the button), the browser can
        // still create the administrator, because the setup step accepts that cookie too.
        try {
            (new SetupToken($this->paths))->issue($form->title(), $cookie);
            $home->headers->setCookie(Cookie::create(SetupToken::COOKIE, $cookie, time() + SetupToken::LIFETIME, '/', null, self::secure($request), true, false, Cookie::SAMESITE_LAX));
        } catch (\Throwable $e) {
            // The site is installed; `php bin/console idno:setup:link` opens the administrator step.
            $this->logger->warning('The installer wrote the configuration but not the setup marker: ' . $e::class . '. Run php bin/console idno:setup:link');
        }

        return $home;
    }

    /**
     * What the database step says when the code from the server is needed: why, where the code is and how to read it. The code is
     * written (or kept, while it is valid); nothing else is. `existing` asks for the box that adopts the database's site as well,
     * `earlier` for the code alone.
     *
     * @param InstallCode $code    The code that is written to a file on the server
     * @param InstallForm $form    The submitted form
     * @param Request    $request The request to the installer
     * @param Message    $why     Why the code is needed
     * @param bool       $adopts  True when the database already holds a site (asks for the box that adopts it), false for the code alone
     *
     * @return array<string, Message> field => message: under `existing` or `earlier`, why the code is needed and where to read it (or that it
     *                                could not be written); also under `install_code` when a wrong code was typed
     */
    private function askForCode(InstallCode $code, InstallForm $form, Request $request, Message $why, bool $adopts): array
    {
        $key = $adopts ? 'existing' : 'earlier';
        if (!$code->ensure()) {
            return [$key => Message::of('%s Idno cannot write that code: the folder configuration cannot be written to. Restore the site\'s configuration file, or install from the command line: php bin/console idno:install', $why)];
        }
        $file = InstallCode::relativePath();
        $problems = [$key => $adopts
            ? Message::of('%s Idno has written a code to the file %s in Idno\'s folder. Read it on the server (for example, from Idno\'s folder: sudo cat %s), type it below and check the site\'s address; to keep the site that is in the database, also tick the box. The code lasts an hour. Nothing in a database is replaced. If the earlier site is yours, putting back its configuration/config.ini is simpler.', $why, $file, $file)
            : Message::of('%s Idno has written a code to the file %s in Idno\'s folder. Read it on the server (for example, from Idno\'s folder: sudo cat %s), type it below and check the site\'s address. The code lasts an hour. Nothing in a database is replaced. If the earlier site is yours, putting back its configuration/config.ini is simpler.', $why, $file, $file)];
        if ($form->text('install_code') !== '' || is_array($request->request->all()['install_code'] ?? null)) {
            $problems['install_code'] = Message::of('That is not the code in %s, or it has expired (then a new one has been written there). Read the file again.', $file);
        }

        return $problems;
    }

    /**
     * The field a refusal belongs to: the one a "setting ..." message names, else the database choice.
     *
     * @param string $message The text of the configuration problem
     * @param string $type    The chosen database, `sqlite` or `mysql`
     *
     * @return string The name of the form field: one of the MySQL fields, else `database`
     */
    private static function fieldOf(string $message, string $type): string
    {
        if ($type === 'mysql' && preg_match('/the setting (dbname|dbuser|dbpass|dbhost) /', $message, $match) === 1) {
            return ['dbname' => 'mysql_name', 'dbuser' => 'mysql_user', 'dbpass' => 'mysql_pass', 'dbhost' => 'mysql_host'][$match[1]];
        }

        return 'database';
    }
}
