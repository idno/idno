<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\ContentType;
use Idno\Common\Page;
use Idno\Core\Idno;
use Idno\Core\Statistics;
use Idno\Core\Version;
use Idno\Http\Controller\Admin\SiteAdministration;

/**
 * What the administration pages ask the site, over the legacy application: facts only (what the site holds and what the server says), never a rule about
 * which of them is a problem: those are in the service (`DiagnosticsChecks`).
 */
final class LegacySiteAdministration implements SiteAdministration
{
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

        return (bool) $config->save();
    }

    public function contentTypes(): array
    {
        return array_values((array) ContentType::getRegistered());
    }

    public function registeredContentTypeClasses(): array
    {
        return array_values(array_map(static fn (ContentType $type): string => (string) $type->getEntityClass(), array_filter(
            (array) ContentType::getRegistered(),
            static fn ($type): bool => $type instanceof ContentType
        )));
    }

    public function registeredContentTypeNames(): array
    {
        return array_values(array_map('strval', ContentType::getRegisteredCategorySlugs()));
    }

    public function homepageContentTypeClasses(): array
    {
        return array_values(array_map('strval', (array) Idno::site()->config()->getHomepageContentTypes()));
    }

    public function saveHomepageContentTypes(array|false $names): bool
    {
        $config = Idno::site()->config();
        $config->default_feed_content = $names;

        return (bool) $config->save();
    }

    public function version(): string
    {
        return Version::version() . '+' . Version::build();
    }
}
