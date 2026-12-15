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
 * What the administration pages ask the site, over the legacy application: facts only (what the site holds and what the server says), never a rule about
 * which of them is a problem: those are in the service (`DiagnosticsChecks`).
 */
final class LegacySiteAdministration implements SiteAdministration
{
    public function __construct(private readonly SiteSettings $settings)
    {
    }

    public function firstComposeUrl(): string
    {
        foreach (ContentType::getRegistered() as $type) {
            if ($type instanceof ContentType && !empty($type->createable)) {
                return (string) $type->getEditURL();
            }
        }

        return '';
    }

    public function mailIsSetUp(): bool
    {
        return !empty(Idno::site()->config()->smtp_host);
    }

    public function queueIsAsynchronous(): bool
    {
        return Idno::site()->queue()->isAsynchronous();
    }

    public function statistics(string $report): array
    {
        $statistics = Statistics::gather($report === '' ? null : $report);

        return is_array($statistics) ? $statistics : [];
    }

    public function releaseSession(): void
    {
        Idno::site()->session()->finishEarly();
    }

    public function installedVersion(): string
    {
        return (string) Version::version();
    }

    public function build(): string
    {
        return (string) Version::build();
    }

    public function isPackaged(): bool
    {
        return (bool) Version::get('revision');
    }

    public function isSecure(): bool
    {
        return Page::isSSL();
    }

    public function phpVersion(): string
    {
        return PHP_VERSION;
    }

    public function isExtensionLoaded(string $extension): bool
    {
        return extension_loaded($extension);
    }

    public function configRecordCount(): int
    {
        return count(Idno::site()->db()->getRecords([], [], PHP_INT_MAX, 0, 'config'));
    }

    public function filesystem(): string
    {
        return (string) Idno::site()->config()->filesystem;
    }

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

    public function objectStorageCheck(): ?FilesCheck
    {
        $boot = Idno::container()->get(BootConfig::class)->all();
        if (!FilesystemFactory::isS3($boot)) {
            return null;
        }
        $check = FilesCheck::of($boot);
        if (!$check->ok()) {
            // The service's own words are not kept in the answer (they name the bucket): the log of the server has what the maintainer needs
            Idno::site()->logging()->warning('The check of the files in object storage failed: ' . $check->kind . ($check->step === '' ? '' : ' (' . $check->step . ')') . ($check->detail === '' ? '' : ': ' . substr((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $check->detail), 0, 300)));
        }

        return $check;
    }

    public function filterBasics(array $basics): array
    {
        $filtered = Idno::site()->events()->triggerEvent('diagnostics/basics', [], $basics);

        return is_array($filtered) ? $filtered : $basics;
    }

    public function configurationForDiagnosticsReport(): array
    {
        $config = Idno::site()->config();

        return ['config' => (array) $config->config, 'ini_config' => (array) $config->ini_config];
    }

    public function sessionForDiagnosticsReport(): array
    {
        return (array) ($_SESSION ?? []);
    }

    public function filterDiagnosticsReport(string $report): string
    {
        return (string) Idno::site()->events()->triggerEvent('diagnostics/report', [], $report);
    }

    public function canMakeSitePrivate(): bool
    {
        return (bool) Idno::site()->config()->canMakeSitePrivate();
    }

    public function storedHub(): string
    {
        $hub = Idno::site()->config()->hub;

        return is_string($hub) ? $hub : '';
    }

    public function sessionIdForDiagnosticsReport(): string
    {
        return Idno::container()->get(\Idno\Security\NativeSession::class)->id();
    }

    public function isSitePrivate(): bool
    {
        return (bool) Idno::site()->config()->walled_garden;
    }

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

    public function version(): string
    {
        return Version::version() . '+' . Version::build();
    }
}
