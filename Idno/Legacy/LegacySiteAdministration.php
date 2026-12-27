<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\ContentType;
use Idno\Common\Page;
use Idno\Config\BootConfig;
use Idno\Config\SiteSettings;
use Idno\Core\Idno;
use Idno\Core\Statistics;
use Idno\Core\Version;
use Idno\Http\Controller\Admin\SiteAdministration;
use Idno\Storage\Files\FilesCheck;
use Idno\Storage\Files\FilesystemFactory;

/**
 * Adapts the administration pages to the legacy application: facts only (what the site holds and what the server says), never a rule about
 * which of them is a problem: those are in the service (`DiagnosticsChecks`).
 */
final class LegacySiteAdministration implements SiteAdministration
{
    /**
     * @param SiteSettings $settings the site's stored settings
     */
    public function __construct(private readonly SiteSettings $settings)
    {
    }

    /**
     * The address of the form for the first kind of post a member can create. Empty when there is none.
     */
    public function firstComposeUrl(): string
    {
        foreach (ContentType::getRegistered() as $type) {
            if ($type instanceof ContentType && !empty($type->createable)) {
                return (string) $type->getEditURL();
            }
        }

        return '';
    }

    /**
     * Whether the site has an SMTP host set.
     */
    public function mailIsSetUp(): bool
    {
        return !empty(Idno::site()->config()->smtp_host);
    }

    /**
     * Whether queued events wait for a worker and not run during the request.
     */
    public function queueIsAsynchronous(): bool
    {
        return Idno::site()->queue()->isAsynchronous();
    }

    /**
     * The site's statistics for the named report, or the default one when the name is empty. Empty when none can be gathered.
     */
    public function statistics(string $report): array
    {
        $statistics = Statistics::gather($report === '' ? null : $report);

        return is_array($statistics) ? $statistics : [];
    }

    /**
     * Closes the browser's session for the rest of the request, so a slow report does not hold up the administrator's other requests.
     */
    public function releaseSession(): void
    {
        Idno::site()->session()->finishEarly();
    }

    /**
     * The version of Idno that is installed.
     */
    public function installedVersion(): string
    {
        return (string) Version::version();
    }

    /**
     * The build of the installed version.
     */
    public function build(): string
    {
        return (string) Version::build();
    }

    /**
     * Whether this is a packaged release (it carries a revision) and not a checkout.
     */
    public function isPackaged(): bool
    {
        // (a copy with no revision and no `.git` directory is neither: nothing tells its administrator to prefer a package)
        return (bool) Version::get('revision') || !is_dir(dirname(__DIR__, 2) . '/.git') && !is_file(dirname(__DIR__, 2) . '/.git');
    }

    /**
     * Whether the current request came over HTTPS.
     */
    public function isSecure(): bool
    {
        return Page::isSSL();
    }

    /**
     * The version of PHP this server runs.
     */
    public function phpVersion(): string
    {
        return PHP_VERSION;
    }

    /**
     * Whether a PHP extension is loaded.
     *
     * @param string $extension the extension's name, such as `gd`
     */
    public function isExtensionLoaded(string $extension): bool
    {
        return extension_loaded($extension);
    }

    /**
     * How many records the stored settings are in. There should be one.
     */
    public function configRecordCount(): int
    {
        return count(Idno::site()->db()->getRecords([], [], PHP_INT_MAX, 0, 'config'));
    }

    /**
     * The name of the file store the site is set to use.
     */
    public function filesystem(): string
    {
        return (string) Idno::site()->config()->filesystem;
    }

    /**
     * What the server says about the upload folder: whether one is set, the real path with a trailing slash, and whether it is a directory that can be read and
     * written. An object storage upload path is not a folder of this server and reports none.
     */
    public function uploadFolder(): array
    {
        $configured = Idno::site()->config()->uploadpath;
        $none = ['configured' => false, 'resolved' => null, 'directory' => false, 'readable' => false, 'writable' => false];
        if (empty($configured)) {
            return $none;
        }
        if (FilesystemFactory::isS3(['uploadpath' => $configured])) {
            // Not a folder of this server: objectStorageCheck() says whether it can be used
            return ['configured' => true] + $none;
        }
        $resolved = realpath($configured);
        if (!$resolved) {
            return ['configured' => true] + $none;
        }
        if (!str_ends_with($resolved, '/') && !str_ends_with($resolved, '\\')) {
            $resolved .= '/';
        }

        return [
            'configured' => true,
            'resolved' => $resolved,
            'directory' => file_exists($resolved) && is_dir($resolved),
            'readable' => is_readable($resolved),
            'writable' => is_writable($resolved),
        ];
    }

    /**
     * Checks the object storage (S3) the site keeps files in. Null for a site that does not use it. A failure is logged for the maintainer; its details are not kept in the answer because they name the bucket.
     */
    public function objectStorageCheck(): ?FilesCheck
    {
        $boot = Idno::container()->get(BootConfig::class)->all();
        if (!FilesystemFactory::isS3($boot)) {
            return null;
        }
        $check = FilesCheck::of($boot);
        if (!$check->ok()) {
            // The service's own words are not kept in the answer (they name the bucket): the log of the server has what the maintainer needs
            Idno::site()->logging()->warning('The check of the files in object storage failed: ' . $check->forLog());
        }

        return $check;
    }

    /**
     * Lets listeners of `diagnostics/basics` add to or change the basic facts shown on the information page.
     */
    public function filterBasics(array $basics): array
    {
        $filtered = Idno::site()->events()->triggerEvent('diagnostics/basics', [], $basics);

        return is_array($filtered) ? $filtered : $basics;
    }

    /**
     * The stored settings and the boot configuration, for the diagnostics report. The caller redacts the secrets.
     */
    public function configurationForDiagnosticsReport(): array
    {
        $config = Idno::site()->config();

        return ['config' => (array) $config->config, 'ini_config' => (array) $config->ini_config];
    }

    /**
     * The contents of the administrator's session, for the diagnostics report. The caller redacts the secrets.
     */
    public function sessionForDiagnosticsReport(): array
    {
        return (array) ($_SESSION ?? []);
    }

    /**
     * Lets listeners of `diagnostics/report` add to or change the finished report text.
     */
    public function filterDiagnosticsReport(string $report): string
    {
        return (string) Idno::site()->events()->triggerEvent('diagnostics/report', [], $report);
    }

    /**
     * Whether the administrator may make the site private: the listeners of `site/walledgarden/check` decide, and the answer is yes when none says no.
     */
    public function canMakeSitePrivate(): bool
    {
        return (bool) Idno::site()->config()->canMakeSitePrivate();
    }

    /**
     * The `hub` setting as it is stored, or an empty string. This is not the hub the site advertises.
     */
    public function storedHub(): string
    {
        $hub = Idno::site()->config()->hub;

        return is_string($hub) ? $hub : '';
    }

    /**
     * The id of the current session, for the diagnostics report. The caller redacts it.
     */
    public function sessionIdForDiagnosticsReport(): string
    {
        return Idno::container()->get(\Idno\Security\NativeSession::class)->id();
    }

    /**
     * Whether the site is private: only signed-in members see its pages (the `walled_garden` setting).
     */
    public function isSitePrivate(): bool
    {
        return (bool) Idno::site()->config()->walled_garden;
    }

    /**
     * Sets each of the settings and saves them, after triggering `admin/home/save`. A language that the boot configuration pins is not written to the stored
     * settings, so removing it from the boot configuration gives the choice back to the site. False when the save fails.
     */
    public function saveSiteSettings(array $settings): bool
    {
        $config = Idno::site()->config();
        foreach ($settings as $name => $value) {
            $config->$name = $value;
        }
        Idno::site()->events()->triggerEvent('admin/home/save');

        // the whole configuration in memory is what `save()` stores, and a language that config.ini or the environment sets is in it: the stored
        // settings keep what an administrator chose (or nothing), so that taking the line out of config.ini gives the site back to its readers
        $pinned = $this->settings->isOverridden('language');
        if ($pinned) {
            $inMemory = $config->config['language'] ?? null;
            $stored = Idno::site()->db()->getAnyRecord('config');
            if (is_array($stored) && array_key_exists('language', $stored)) {
                $config->config['language'] = $stored['language'];
            } else {
                unset($config->config['language']);
            }
        }
        try {
            return (bool) $config->save();
        } finally {
            if ($pinned && isset($inMemory)) {
                $config->config['language'] = $inMemory;
            }
        }
    }

    /**
     * The installed version and build as `version+build`.
     */
    public function version(): string
    {
        return Version::version() . '+' . Version::build();
    }
}
